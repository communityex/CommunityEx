<?php
declare(strict_types=1);

/**
 * A streaming reader for ordinary mysqldump / mariadb-dump files.
 * Input SQL is data, never a statement to prepare or execute. Only recognized
 * table/column pairs can reach the local staging database.
 */
final class DumpReader {
    private $file;
    private HashContext $digest;
    private string $chunk='';
    private int $pos=0;
    private int $line=1;
    private int $bytesRead=0;
    private array $columns=[];

    private function char(): ?string {
        if (!isset($this->chunk[$this->pos])) {
            $this->chunk=gzread($this->file,131072);
            $this->pos=0;
            ensure($this->chunk!==false,'Cannot read backup.');
            hash_update($this->digest,$this->chunk);
            $this->bytesRead+=strlen($this->chunk);
            if (class_exists('ImportJobs',false)) ImportJobs::progress('Reading SQL',$this->bytesRead);
            if ($this->chunk==='') {
                ensure(gzeof($this->file),'Short read in backup.');
                return null;
            }
        }
        $v=$this->chunk[$this->pos++];
        if ($v==="\n") $this->line++;
        return $v;
    }
    private function significant(): ?string {
        do {$c=$this->char();} while ($c!==null && str_contains(" \r\n\t",$c));
        return $c;
    }
    private function quoted(string $quote): string {
        $text='';
        while (true) {
            // Most bytes in a large backup are plain text. Copy runs up to the
            // next escape or closing quote instead of calling char() per byte.
            $len=strcspn($this->chunk,$quote."\\\n",$this->pos);
            if ($len) {
                $text.=substr($this->chunk,$this->pos,$len);
                $this->pos+=$len;
            }
            $c=$this->char();
            ensure($c!==null,"Unterminated quoted value at line {$this->line}.");
            if ($c===$quote) {
                $next=$this->char();
                if ($next===$quote) {$text.=$quote;continue;}
                if ($next!==null) {
                    $this->pos--;
                    if ($next==="\n") $this->line--;
                }
                return $text;
            }
            if ($c==='\\') {
                $escaped=$this->char();
                ensure($escaped!==null,'Truncated escape sequence.');
                $text.=match($escaped) {
                    'n'=>"\n",'r'=>"\r",'0'=>"\0",'t'=>"\t",'b'=>"\x08",'Z'=>"\x1a",
                    default=>$escaped
                };
            } else $text.=$c;
        }
    }
    private function skipStatement(): void {
        while (($c=$this->char())!==null) {
            if ($c===';') return;
            if ($c==="'" || $c==='"' || $c===chr(96)) $this->quoted($c);
        }
        throw new Problem("Truncated SQL statement near line {$this->line}.");
    }
    private function create(string $table): void {
        $level=1;$cols=[];$start=true;
        while ($level>0) {
            $c=$this->significant();
            ensure($c!==null,'Truncated CREATE TABLE.');
            if ($c===chr(96) || $c==="'" || $c==='"') {
                $name=$this->quoted($c);
                if ($start && $level===1 && $c===chr(96)) $cols[]=$name;
            } elseif ($c==='(') $level++;
            elseif ($c===')') $level--;
            $start=($level===1 && $c===',');
        }
        $this->columns[$table]=$cols;
        $this->skipStatement();
    }
    private function tuples(array $names,callable $write): void {
        do {
            ensure($this->significant()==='(',"Expected row on line {$this->line}.");
            $values=[];
            do {
                $c=$this->significant();
                ensure($c!==null,'Truncated INSERT.');
                // MySQL can prefix quoted BLOB values with a character-set introducer.
                if ($c==='_') {
                    $charset='';
                    while (($c=$this->char())!==null && ctype_alnum($c) && strlen($charset)<32) $charset.=$c;
                    if ($c!==null && ctype_space($c)) $c=$this->significant();
                    ensure(in_array(strtolower($charset),['binary','utf8','utf8mb4','utf8mb3','ascii'],true) && ($c==="'" || $c==='"'),'Unsupported character-set introducer.');
                }
                if ($c==="'" || $c==='"') {
                    $values[]=$this->quoted($c);
                    $c=$this->significant();
                } else {
                    $raw='';
                    while ($c!==',' && $c!==')') {
                        ensure($c!==null && $c!==';' && strlen($raw)<16777216,'Bad INSERT literal.');
                        $raw.=$c;
                        $c=$this->char();
                    }
                    $raw=trim($raw);
                    if (strcasecmp($raw,'NULL')===0) $values[]=null;
                    elseif (is_numeric($raw)) $values[]=$raw;
                    elseif (preg_match('/^0x([a-fA-F0-9]*)$/D',$raw,$m) && strlen($m[1])%2===0) $values[]=hex2bin($m[1]);
                    elseif (preg_match("/^b'([01]+)'$/iD",$raw,$m)) $values[]=(string)bindec($m[1]);
                    else throw new Problem("Unsupported literal on line {$this->line}. Export using --hex-blob.");
                }
            } while ($c===',');
            ensure($c===')' && count($names)===count($values),"Unexpected field count on line {$this->line}. Use --complete-insert.");
            $write(array_combine($names,$values));
            $next=$this->significant();
        } while ($next===',');
        ensure($next===';',"Incomplete INSERT on line {$this->line}.");
    }
    public function read(string $path,callable $prepare): string {
        // Fingerprint the SQL bytes actually read, regardless of compression.
        $this->digest=hash_init('sha256');
        ensure(is_file($path),'Backup not found.');
        $this->file=gzopen($path,'rb');
        ensure($this->file!==false,'Cannot open SQL backup.');
        $q=chr(96);
        try {
            while (($c=$this->significant())!==null) {
                if ($c==='-' || $c==='#') {
                    while (($c=$this->char())!==null && $c!=="\n") {}
                    continue;
                }
                if ($c==='/') {
                    ensure($this->char()==='*','Unexpected directive.');
                    $last='';
                    while (true) {
                        $v=$this->char();
                        ensure($v!==null,'Truncated SQL comment.');
                        if ($last==='*' && $v==='/') break;
                        $last=$v;
                    }
                    continue;
                }
                if ($c===';') continue;
                $prefix=$c;
                while (($c=$this->char())!==null && $c!==';' && $c!=='(' && $c!=="\n" && strlen($prefix)<65536) $prefix.=$c;
                if ($c===';') continue;
                if (preg_match('/^(?:DELIMITER|CALL|SOURCE|LOAD\s+DATA|REPLACE|UPDATE|DELETE)\b/i',$prefix))
                    throw new Problem("Unsupported dump command on line {$this->line}. Use a data backup without routines or triggers.");
                if (preg_match("/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?$q?([A-Za-z0-9_]+)$q?\s*$/iD",$prefix,$m)) {
                    if ($c==="\n") $c=$this->significant();
                    ensure($c==='(','Malformed CREATE TABLE.');
                    $this->create($m[1]);
                    $prepare($m[1],$this->columns[$m[1]]);
                    continue;
                }
                if (preg_match('/^INSERT\b/i',$prefix)) {
                    ensure(preg_match("/^INSERT\s+(?:IGNORE\s+)?INTO\s+$q?([A-Za-z0-9_]+)$q?\s*(VALUES)?\s*$/iD",$prefix,$m),"Unsupported INSERT on line {$this->line}.");
                    $table=$m[1];
                    $names=$this->columns[$table]??[];
                    if ($c==="\n") $c=$this->significant();
                    if (empty($m[2]) && $c==='(') {
                        $names=[];
                        do {
                            $v=$this->significant();
                            if ($v===$q) {
                                $names[]=$this->quoted($q);
                                $sep=$this->significant();
                            } else {
                                $name='';
                                while ($v!==',' && $v!==')') {
                                    ensure($v!==null && strlen($name)<128,'Invalid column list.');
                                    $name.=$v;$v=$this->char();
                                }
                                $names[]=trim($name);$sep=$v;
                            }
                        } while ($sep===',');
                        ensure($sep===')','Bad column delimiter.');
                        $c=$this->significant();
                    }
                    if (empty($m[2])) {
                        $word=$c;
                        for ($i=1;$i<6;$i++) $word.=$this->char();
                        ensure(strtoupper($word)==='VALUES','Expected VALUES after columns.');
                    } else {
                        ensure($c==='(','Missing first row.');
                        $this->pos--;
                    }
                    $write=$prepare($table,$names);
                    if (!$write) {$this->skipStatement();continue;}
                    ensure($names && count(array_unique($names))===count($names),"Cannot identify fields for $table. Include CREATE TABLE or use --complete-insert.");
                    $this->tuples($names,$write);
                } else {
                    if ($c===null) throw new Problem('Truncated dump.');
                    $this->skipStatement();
                }
            }
        } finally {gzclose($this->file);}
        return hash_final($this->digest);
    }
}
