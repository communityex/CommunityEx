<?php
declare(strict_types=1);

/**
 * The database may describe the OLD host, not the disk we are reading.
 * Keep only local path hints in memory. No dump value becomes an I/O target.
 */
final class ImportMediaHints {
    private const AREAS=[
        'filestorage__core_Attachment'=>'uploads',
        'filestorage__downloads_Files'=>'downloads',
        'filestorage__downloads_Screenshots'=>'screenshots'
    ];
    private array $stores=[];
    private array $areas=[];
    private array $paths=[];

    public function invision(string $table,array $columns): ?Closure {
        if ($table==='core_file_storage' && !array_diff(['id','method','configuration'],$columns)) {
            return function(array $row): void {
                if (strcasecmp((string)$row['method'],'FileSystem')!==0 || count($this->stores)>=128) return;
                $id=(string)$row['id'];
                if (!ctype_digit($id) || !is_string($row['configuration']) || strlen($row['configuration'])>32768) return;
                $settings=json_decode($row['configuration'],true,8);
                if (is_string($settings['dir']??null)) $this->stores[$id]=self::clean($settings['dir']);
            };
        }
        if ($table==='core_sys_conf_settings' && !array_diff(['conf_key','conf_value'],$columns)) {
            return function(array $row): void {
                $key=$row['conf_key']??'';
                $value=$row['conf_value']??null;
                if (!is_string($value) || strlen($value)>65536) return;
                if ($key==='upload_settings') {
                    $settings=json_decode($value,true,8);
                    foreach (self::AREAS as $name=>$kind) {
                        $id=$settings[$name]??null;
                        if ((is_string($id) || is_int($id)) && ctype_digit((string)$id)) $this->areas[$kind]=(string)$id;
                    }
                } elseif ($key==='upload_dir' || $key==='upload_path') $this->add('uploads',$value);
            };
        }
        return null;
    }

    // Some SMF backups use an indexed JSON map. Never unserialize PHP data.
    public function setting(string $family,string $key,mixed $value): void {
        if (!is_string($value) || strlen($value)>16384) return;
        switch ($family.'.'.$key) {
            case 'smf.attachmentUploadDir':
                $paths=json_decode($value,true,3);
                if (!is_array($paths)) $paths=[$value];
                foreach (array_slice($paths,0,32) as $path) if (is_string($path)) $this->add('uploads',$path);
                break;
            case 'mybb.uploadspath':
            case 'phpbb.upload_path':
            case 'xenforo.attachmentPath':
                $this->add('uploads',$value);
                break;
            case 'xenforo.internalDataPath':
                $this->add('uploads',rtrim($value,'/\\').'/attachments');
        }
    }

    private static function clean(string $value): ?string {
        $path=rtrim(str_replace('\\','/',trim($value)),'/');
        // Only use local directory names for comparison. Discard network
        // schemes, stream wrappers, URL queries, config expressions and ADS.
        if ($path==='' || strlen($path)>1024 || !mb_check_encoding($path,'UTF-8') ||
            preg_match('~[\x00-\x1f\x7f*?"<>|@#$%=;]|(?<!^[A-Za-z]):|//~',$path)) return null;
        $path=preg_replace('~^(?:\{root\}/|\./)~i','',$path);
        if (str_contains($path,'{') || str_contains($path,'}')) return null;
        return $path!==''?$path:null;
    }

    private function add(string $kind,string $path): void {
        $clean=self::clean($path);
        if ($clean!==null && count($this->paths[$kind]??[])<32) $this->paths[$kind][$clean]=$clean;
    }

    public function paths(): array {
        $result=$this->paths;
        foreach ($this->areas as $kind=>$id) {
            $path=$this->stores[$id]??null;
            if (is_string($path)) $result[$kind]=[$path];
        }
        return array_map('array_values',$result);
    }
}
