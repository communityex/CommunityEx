<?php
declare(strict_types=1);
require_once __DIR__.'/Seo.php';

// Most topics need no historical layout repair. Only load the importer for
// visible posts with a legacy indentation marker or a trailing article link.
function importedLayouts(array $posts,array $boards): array {
    $candidate=[];
    foreach ($posts as $p) {
        $body=$p['body'];
        // Check just the last three line breaks before a tab. Matching a run
        // of arbitrary length from every newline made long blank runs costly.
        if ((str_contains($body,"\t") && preg_match('~\n\n\t|(?:\r?\n){3}\t~',$body)) ||
            (str_contains($body,'View the full article') && preg_match('~(?:^|\n)View the full article\s*$~',$body))) {
            $candidate[$p['id']]=$body;
        }
    }
    if (!$candidate) return [];
    require_once __DIR__.'/Import.php';
    return resolveImportedLayouts($candidate,$boards);
}

/** Resolve only standalone URLs handed to us by the block parser. No posted
 * URL is requested by PHP. Topic cards use the current reader's board access. */
final class PostEmbeds {
    private const MAX_CARDS=4;
    private static int $batches=0;
    private array $cards=[];
    private ?bool $youtube=null;
    private ?bool $forum=null;
    private ?string $base=null;

    public static function video(string $url): string {
        // Discard share and start-time parameters. Never forward the original
        // query, playlist, tracking values or a host from the supplied link.
        if (strlen($url)>2048) return '';
        if (preg_match('~^https://(?:youtu\.be/|(?:(?:www|m)\.)?youtube\.com/(?:shorts/|embed/|live/|v/)|(?:www\.)?youtube-nocookie\.com/embed/)([A-Za-z0-9_-]{11})/?(?:\?([A-Za-z0-9_=&.%:-]+))?$~D',$url,$m)) {
            return preg_match('/(?:^|&)v=/',$m[2]??'')?'':$m[1];
        }
        if (!preg_match('~^https://(?:(?:www|m)\.)?youtube\.com/watch\?([A-Za-z0-9_=&.%:-]+)$~D',$url,$m)) return '';
        $ids=[];
        foreach (explode('&',$m[1]) as $part) if (str_starts_with($part,'v=')) $ids[]=substr($part,2);
        return count($ids)===1 && preg_match('/^[A-Za-z0-9_-]{11}$/D',$ids[0])?$ids[0]:'';
    }
    private function topic(string $url): ?array {
        if (str_starts_with($url,'https://') || str_starts_with($url,'/')) {
            $base=$this->base??=seoSiteUrl();
            if (str_starts_with($url,'https://')) {
                if (!$base || !str_starts_with($url,$base)) return null;
                $url=substr($url,strlen($base));
            } else {
                $mount=$base?parse_url($base,PHP_URL_PATH):'';
                if (!$mount && preg_match('~^((?:/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)*/)index\.php$~D',$_SERVER['SCRIPT_NAME']??'',$m))
                    $mount=$m[1];
                if (!$mount || !str_starts_with($url,$mount)) return null;
                $url=substr($url,strlen($mount));
            }
        }
        if (str_starts_with($url,'./')) $url=substr($url,2);
        if (!preg_match('~^(?:index\.php)?\?p=topic&id=([1-9][0-9]{0,18})(?:&page=([1-9][0-9]{0,6}))?$~D',$url,$m) &&
            !preg_match('~^topic/([1-9][0-9]{0,18})(?:-[a-z0-9-]{1,76})?(?:/page/([1-9][0-9]{0,6}))?/?$~D',$url,$m)) return null;
        $id=(int)$m[1];
        $page=(int)($m[2]??1);
        if ((string)$id!==$m[1] || $page>1000000) return null;
        return [$id,$page];
    }

    public function consider(int $index,string $line,bool $videosOnly=false): void {
        if (count($this->cards)>=self::MAX_CARDS || strlen($line)>2048) return;
        $url=trim($line," \t");
        if ($url==='' || !preg_match('~^(?:https://|/|\./|\?p=topic|index\.php\?|topic/)~D',$url)) return;
        $video=self::video($url);
        if ($video!=='') {
            if ($this->youtube??=!Assurance::restricted() && setting('embed_youtube','0')==='1')
                $this->cards[$index]=['url'=>$url,'video'=>$video];
            return;
        }
        if ($videosOnly || self::$batches>=16 || (!str_contains($url,'topic/') && !str_contains($url,'?p=topic&'))) return;
        if (!($this->forum??=setting('embed_forum','1')==='1')) return;
        $topic=$this->topic($url);
        if ($topic) $this->cards[$index]=['url'=>$url,'id'=>$topic[0],'page'=>$topic[1]];
    }

    public function render(array &$blocks): void {
        global $boards;
        $ids=array_unique(array_column($this->cards,'id'));
        $topics=[];
        // One bounded lookup per post, up to sixteen per page. Do not cache
        // resolved titles or excerpts across readers or insert them in quotes.
        if ($ids && $boards) {
            self::$batches++;
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $topics=array_column(rows("SELECT t.id,t.board,t.title FROM topics t WHERE t.id IN ($marks) AND t.hidden=0
                AND EXISTS(SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0)",array_values($ids)),null,'id');
        }
        foreach ($this->cards as $idx=>$card) {
            $source=' data-embed-source="'.esc($card['url']).'"';
            if (isset($card['video'])) {
                $id=$card['video'];
                $blocks[$idx]='<div class="post-video"'.$source.'><button type="button" data-load-video="'.$id.
                    '" aria-expanded="false">Load YouTube video</button><small>YouTube will receive your IP address and this site’s origin when you load the player.</small>'.
                    '<span class="video-source">youtu.be/'.$id.'</span></div>';
                continue;
            }
            $topic=$topics[$card['id']]??null;
            $board=$topic?($boards[$topic['board']]??null):null;
            if (!$board || $board['kind']==='redirect') continue;
            $query='?p=topic&id='.$topic['id'].($card['page']>1?'&page='.$card['page']:'');
            $href=class_exists(FriendlyUrls::class)?FriendlyUrls::location($query):$query;
            $blocks[$idx]='<a class="post-topic"'.$source.' href="'.esc($href).'"><small>Forum topic · '.
                esc($board['name']).'</small><strong>'.esc($topic['title']).'</strong></a>';
        }
    }
}
