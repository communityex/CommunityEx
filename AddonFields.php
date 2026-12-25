<?php
declare(strict_types=1);

// Optional topic metadata belongs to the host. Listing, rendering and saving
// fields do not invoke add-on PHP or expose add-on settings to visitors.
final class AddonFields {
    private static function label(mixed $s): bool {
        return is_string($s) && trim($s)!=='' && mb_strlen($s)<=100 && !preg_match('/[\p{Cc}\x{2028}-\x{202e}\x{2066}-\x{2069}]/u',$s);
    }

    public static function validate(mixed $fields): void {
        ensure(is_array($fields) && count($fields)<=8,'Invalid topic fields.');
        foreach ($fields as $key=>$spec) {
            ensure(AddonCatalog::slug($key) && is_array($spec) && self::label($spec['label']??null),
                'Invalid topic field.');
            if (($spec['type']??null)==='text') {
                ensure(!array_diff(array_keys($spec),['type','label','max']) && is_int($spec['max']??null) &&
                    $spec['max']>0 && $spec['max']<=200,'Invalid topic field length.');
            } else {
                ensure(($spec['type']??null)==='choice' && !array_diff(array_keys($spec),['type','label','items']) &&
                    is_array($spec['items']??null) && count($spec['items'])>=1 && count($spec['items'])<=24,
                    'Invalid topic field choices.');
                foreach ($spec['items'] as $slug=>$label)
                    ensure(AddonCatalog::slug($slug) && self::label($label),'Invalid topic field choice.');
            }
        }
    }

    private static function packages(): array {
        try {
            return array_filter(AddonCatalog::forFields(),static fn($m)=>!empty($m['topicFields']));
        } catch (Problem) {
            // A broken registry should hide fields and reject stale forms,
            // while leaving the underlying forum available for recovery.
            return [];
        }
    }

    public static function definitions(): array {
        return array_map(static fn($m)=>$m['topicFields'],self::packages());
    }

    private static function valid(array $spec,mixed $value): bool {
        if (!is_string($value) || strlen($value)>800 || !mb_check_encoding($value,'UTF-8')) return false;
        if ($value==='') return true;
        if ($spec['type']==='choice') return isset($spec['items'][$value]);
        return mb_strlen($value)<=$spec['max'] && !preg_match('/[\p{Cc}\x{2028}-\x{202e}\x{2066}-\x{2069}]/u',$value);
    }

    // Read exact keys only. Disabling a package or losing its audience must
    // leave no value, label or hidden form field for that package in the page.
    private static function values(array $packages,int $topic): array {
        if (!$topic) return [];
        $keys=[];
        foreach ($packages as $id=>$m) foreach ($m['topicFields'] as $field=>$spec)
            $keys["at:$id:$field:$topic"]=[$id,$field];
        $out=[];
        foreach (array_chunk(array_keys($keys),200) as $batch) {
            $marks=implode(',',array_fill(0,count($batch),'?'));
            foreach (rows("SELECT name,value FROM settings WHERE name IN ($marks)",$batch) as $row) {
                if (!isset($keys[$row['name']])) continue;
                [$id,$field]=$keys[$row['name']];
                if (self::valid($packages[$id]['topicFields'][$field],$row['value'])) $out[$id][$field]=$row['value'];
            }
        }
        return $out;
    }

    private static function revision(array $packages,int $topic,array $values): string {
        global $me;
        $state=[];
        foreach ($packages as $id=>$m) {
            $state[$id]=[addonRevision($m['state'],$m)];
            // Manifest order, independent of the storage engine's row order.
            foreach ($m['topicFields'] as $key=>$spec) $state[$id][]=$values[$id][$key]??'';
        }
        return hash('sha256',json_encode([$me['id']??0,$topic,$state],JSON_THROW_ON_ERROR));
    }

    // The host checks the requested edit route and approval policy. Also guard
    // direct calls to the prefilled form so private values never become hints.
    private static function author(int $topic,?array $opening): bool {
        global $me,$staff;
        $row=one('SELECT author,board,hidden,locked,archived,lock_at,updated FROM topics WHERE id=?',[$topic]);
        if (!$row || !$me || !empty($me['blocked'])) return false;
        $board=accessible($me)[$row['board']]??null;
        if (!$board || in_array($board['kind'],['category','redirect'],true) || ($board['readonly'] && !$staff)) return false;
        if (!$opening) return (int)$row['author']===(int)$me['id'];
        return !$row['archived'] && !$opening['hidden'] && ($staff ||
            (!$row['hidden'] && !TopicLocks::locked($row,time()) && (int)$opening['author']===(int)$me['id']));
    }

    private static function opening(int $topic): ?array {
        return one('SELECT author,hidden FROM posts WHERE topic=? ORDER BY created,id LIMIT 1',[$topic]);
    }

    public static function form(int $topic=0): void {
        global $me;
        if (!$me || !($packages=self::packages())) return;
        if ($topic && !self::author($topic,self::opening($topic))) return;
        $values=self::values($packages,$topic);
        echo '<input type="hidden" name="addon_fields_revision" value="'.self::revision($packages,$topic,$values).'">';
        foreach ($packages as $id=>$m) {
            echo '<fieldset class="stack"><legend>'.esc($m['name']).' · optional</legend><div class="ax-fields">';
            foreach ($m['topicFields'] as $field=>$spec) {
                $name="addon_fields[$id][$field]";
                $value=$values[$id][$field]??'';
                echo '<label>'.esc($spec['label']);
                if ($spec['type']==='choice') {
                    echo '<select name="'.$name.'">'.options([''=>'Choose…']+$spec['items'],$value).'</select>';
                } else echo '<input name="'.$name.'" type="text" maxlength="'.$spec['max'].'" value="'.esc($value).'">';
                echo '</label>';
            }
            echo '</div><small>These details are searchable by readers who can see this topic and these fields. Leave private information out.</small></fieldset>';
        }
    }

    public static function save(int $topic): void {
        global $db,$me;
        ensure($db->inTransaction() && $topic>0 && $me,'Use the topic transaction.',403);
        $packages=self::packages();
        $stale='Topic fields changed. Reload the form and check the current values.';
        if (!$packages) {
            ensure(!array_key_exists('addon_fields',$_POST) && !array_key_exists('addon_fields_revision',$_POST),$stale,409);
            return;
        }
        // On creation the topic row exists but its opening post has not been
        // inserted yet. Edits bind to the topic and its current field values.
        $opening=self::opening($topic);
        ensure(self::author($topic,$opening),'Topic fields are unavailable.',403);
        $editing=(bool)$opening;
        $formTopic=$editing?$topic:0;
        $values=self::values($packages,$formTopic);
        $submitted=$_POST['addon_fields']??null;
        $revision=$_POST['addon_fields_revision']??null;
        ensure(is_string($revision) && hash_equals(self::revision($packages,$formTopic,$values),$revision) &&
            is_array($submitted) && !array_diff_key($submitted,$packages) && !array_diff_key($packages,$submitted),$stale,409);
        $updates=[];
        foreach ($packages as $id=>$m) {
            $fields=$submitted[$id];
            ensure(is_array($fields) && !array_diff_key($fields,$m['topicFields']) &&
                !array_diff_key($m['topicFields'],$fields),$stale,409);
            foreach ($m['topicFields'] as $field=>$spec) {
                $raw=$fields[$field];
                ensure(self::valid($spec,$raw),'Check the value for '.$spec['label'].'.');
                $updates["at:$id:$field:$topic"]=trim($raw);
            }
        }
        foreach ($updates as $key=>$value) {
            if ($value==='') query('DELETE FROM settings WHERE name=?',[$key]);
            else configure($key,$value);
        }
    }

    public static function display(int $topic): void {
        global $me;
        if (!($packages=self::packages())) return;
        $board=value('SELECT board FROM topics WHERE id=? AND hidden=0',[$topic]);
        if (!$board || !isset(accessible($me)[$board])) return;
        $values=self::values($packages,$topic);
        foreach ($packages as $id=>$m) {
            $html='';
            foreach ($m['topicFields'] as $field=>$spec) {
                $v=$values[$id][$field]??'';
                if ($v==='') continue;
                $html.='<span><strong>'.esc($spec['label']).'</strong> · '.esc($spec['items'][$v]??$v).'</span>';
            }
            if ($html!=='') echo '<section class="card pad row"><strong>'.esc($m['name']).'</strong>'.$html.'</section>';
        }
    }

    public static function removeTopic(int $topic): void {
        global $db;
        ensure($db->inTransaction() && $topic>0,'Use the topic transaction.',403);
        query('DELETE FROM settings WHERE name LIKE ?',["at:%:%:$topic"]);
    }

    public static function removePackage(string $id): void {
        global $db;
        ensure($db->inTransaction() && AddonCatalog::slug($id),'Use the add-on transaction.',403);
        query('DELETE FROM settings WHERE name LIKE ?',["at:$id:%"]);
    }
}
