<?php
declare(strict_types=1);

/** Inspect table names only. Never execute SQL, unpack an archive path or use a shell. */
final class ImportArchive {
    private const INVALID='The tar backup is incomplete or unsupported. Use a tar.gz of SQL files or upload one .sql or .sql.gz file.';
    private const AMBIGUOUS='More than one forum matches. Choose a specific platform and table prefix or upload only the intended SQL dump.';
    private const TABLES=[
        'invision'=>['core_members','forums_forums','forums_topics','forums_posts'],
        'phpbb'=>['users','forums','topics','posts'],
        'mybb'=>['users','forums','threads','posts'],
        'xenforo'=>['user','node','thread','post'],
        'smf'=>['members','boards','topics','messages']
    ];

    private static function tableNames(string $text,array &$seen): void {
        // An overlap catches CREATE and INSERT headers across buffer boundaries.
        preg_match_all('~(?:^|\n)[ \t]*(?:CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?|INSERT\s+(?:IGNORE\s+)?INTO\s+)[\x60"]?([A-Za-z0-9_]{1,128})[\x60" \t\r\n(]~i',$text,$m);
        foreach ($m[1] as $table) {
            $seen[$table]=true;
            ensure(count($seen)<=100000,self::INVALID);
        }
    }

    // All signature tables must belong to one SQL stream and share a prefix.
    // Invision 4 and 5 share a family here. The converter checks the version.
    private static function identify(array $seen,string $platform,?string $wanted): ?array {
        $filter=str_starts_with($platform,'invision')?'invision':$platform;
        $match=null;
        foreach (self::TABLES as $family=>$tables) {
            if ($filter!=='auto' && $filter!==$family) continue;
            foreach ($seen as $name=>$_) {
                if (!str_ends_with((string)$name,$tables[0])) continue;
                $prefix=substr((string)$name,0,-strlen($tables[0]));
                if (strlen($prefix)>64 || ($wanted!==null && $prefix!==$wanted)) continue;
                foreach ($tables as $part) if (!isset($seen[$prefix.$part])) continue 2;
                ensure($match===null,self::AMBIGUOUS);
                $match=[$prefix,$family];
            }
        }
        return $match;
    }

    private static function take($handle,int $size): string {
        $text='';
        while (strlen($text)<$size) {
            $more=@gzread($handle,$size-strlen($text));
            ensure(is_string($more) && $more!=='',self::INVALID);
            $text.=$more;
        }
        return $text;
    }

    private static function scan($handle,?int $size,?string $output=null): array {
        $seen=[];$tail='';$read=0;
        $file=$output===null?null:@fopen($output,'xb');
        ensure($file!==false,'Cannot stage this SQL file. Check disk space.');
        try {
            while ($size===null || $read<$size) {
                $block=@gzread($handle,$size===null?262144:min(262144,$size-$read));
                ensure(is_string($block) && !str_contains($block,"\0"),self::INVALID);
                if ($block==='') {
                    ensure($size===null && gzeof($handle),self::INVALID);
                    break;
                }
                $read+=strlen($block);
                if ($file) ensure(fwrite($file,$block)===strlen($block),'Insufficient space for the selected database.');
                else {
                    self::tableNames($tail.$block,$seen);
                    $tail=substr($block,-384);
                }
                ImportJobs::progress($file?'Staging forum database':'Identifying forum tables',$read,$size??0);
            }
            if ($file) ensure(fflush($file),'Cannot save the selected SQL file.');
        } finally {if ($file) fclose($file);}
        return $seen;
    }

    /** Returns [prefix, SQL file count] plus the detected family in auto mode. */
    public static function inspect(string $path,string $platform,?string $wanted,string $fallback,?string $destination): array {
        $f=@gzopen($path,'rb');
        ensure($f,self::INVALID);
        try {
            $auto=$platform==='auto';
            if ($destination===null) {
                if (!$auto && $wanted!==null) return [$wanted,1];
                $match=self::identify(self::scan($f,null),$platform,$wanted);
                if (!$auto) return [$match[0]??$fallback,1];
                ensure($match!==null,'No matching forum was found. Check the backup or choose a platform and table prefix.');
                return [$match[0],1,$match[1]];
            }
            $found=null;$files=0;$offset=0;$expanded=0;
            for ($entry=0;$entry<4096;$entry++) {
                $header=self::take($f,512);
                if ($header===str_repeat("\0",512)) {
                    ensure(self::take($f,512)===$header,self::INVALID);
                    while (!gzeof($f)) {
                        $pad=@gzread($f,65536);
                        ensure(is_string($pad) && trim($pad,"\0")==='' && ($pad!=='' || gzeof($f)),self::INVALID);
                    }
                    ensure($found!==null,'No matching forum was found in the archive. Check the platform and table prefix.');
                    ensure(gzrewind($f),self::INVALID);
                    while ($offset>0) {
                        $n=min(262144,$offset);
                        self::take($f,$n);
                        $offset-=$n;
                    }
                    self::scan($f,$found[1],$destination);
                    return $auto?[$found[0],$files,$found[2]]:[$found[0],$files];
                }
                $sizeText=trim(substr($header,124,12)," \0");
                $checksum=trim(substr($header,148,8)," \0");
                ensure(preg_match('/^[0-7]+$/D',$sizeText) && preg_match('/^[0-7]+$/D',$checksum)
                    && array_sum(unpack('C*',substr_replace($header,'        ',148,8)))===octdec($checksum),self::INVALID);
                $size=(int)octdec($sizeText);
                $type=$header[156];
                $name=rtrim(substr($header,0,100),"\0");
                $prefix=rtrim(substr($header,345,155),"\0");
                if ($prefix!=='') $name=$prefix.'/'.$name;
                ensure($name!=='' && !preg_match('~(?:^/|(?:^|/)\.\.(?:/|$)|[\x00-\x1f:\\\\])~',$name),self::INVALID);
                if ($type==='5' && $size===0) continue;
                ensure(($type==='0'||$type==="\0") && preg_match('/\.sql$/iD',$name) && $size>0,self::INVALID);
                $start=gztell($f);
                $expanded+=$size;
                ensure($start>0 && $expanded<=34359738368 && ++$files<=256,self::INVALID);
                $match=self::identify(self::scan($f,$size),$platform,$wanted);
                if ($match!==null) {
                    ensure($found===null,self::AMBIGUOUS);
                    $found=[$match[0],$size,$match[1]];$offset=$start;
                }
                if ($size%512) ensure(trim(self::take($f,512-$size%512),"\0")==='',self::INVALID);
            }
            throw new Problem(self::INVALID);
        } finally {gzclose($f);}
    }
}
