<?php
declare(strict_types=1);
require_once __DIR__.'/MysqlWrites.php';

/** Native prepared statements. SQL passed here comes from application code,
 * never from an uploaded dump. Quoted user data stays in bound parameters. */
final class MysqlConnection extends PDO {
    private bool $maria;
    public function __construct(#[SensitiveParameter] array $cfg) {
        $attr=static fn(string $name)=>constant((PHP_VERSION_ID>=80400?'Pdo\\Mysql::ATTR_':'PDO::MYSQL_ATTR_').$name);
        $options=[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>false,PDO::ATTR_TIMEOUT=>8,
            PDO::ATTR_STATEMENT_CLASS=>[MysqlWriteStatement::class],
            $attr('MULTI_STATEMENTS')=>false,$attr('LOCAL_INFILE')=>false,
            $attr('FOUND_ROWS')=>true
        ];
        if ($cfg['ca']!=='') {
            $options[$attr('SSL_CA')]=$cfg['ca'];
            $options[$attr('SSL_VERIFY_SERVER_CERT')]=true;
        }
        $endpoint="host={$cfg['host']};port={$cfg['port']}";
        parent::__construct("mysql:$endpoint;dbname={$cfg['name']};charset=utf8mb4",$cfg['user'],$cfg['password'],$options);
        $v=$this->getAttribute(PDO::ATTR_SERVER_VERSION);
        $this->maria=stripos($v,'mariadb')!==false;
        ensure($this->maria===($cfg['driver']==='mariadb'),'Select the database engine running on this server.',503);
        ensure(version_compare(preg_replace('~^5\.5\.5-~','',$v),$this->maria?'11.4.0':'8.0.30','>='),'Database server version is too old.',503);
        if ($cfg['ca']!=='') ensure((string)parent::query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1)!=='','Database TLS required.',503);
        parent::exec("SET SESSION sql_mode='STRICT_ALL_TABLES,PIPES_AS_CONCAT,ANSI_QUOTES,NO_BACKSLASH_ESCAPES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        parent::exec("SET SESSION time_zone='+00:00'");
        parent::exec('SET NAMES utf8mb4 COLLATE utf8mb4_bin');
        parent::exec('SET SESSION foreign_key_checks=1');
    }

    public function prepare(string $query,array $options=[]): PDOStatement|false {
        return parent::prepare($this->sql($query),$options);
    }

    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs): PDOStatement|false {
        return parent::query($this->sql($query),$fetchMode,...$fetchModeArgs);
    }

    private function sql(string $query): string {
        $sql=MysqlWrites::translate($query,$this->maria);
        // Restrict the dialect mappings to the forms used in the application.
        $sql=str_ireplace([
            "bucket GLOB 'online:*'","currency GLOB '[A-Z][A-Z][A-Z]'","slug NOT GLOB '*[^a-z0-9-]*'",
            "date('now')",' AS INTEGER)','max(updated,?)','MAX(last_event,CAST(','ORDER BY expires,rowid',
            'ORDER BY expires, rowid','MAX(rowid) FROM billing_events'
        ],[
            "bucket LIKE 'online:%'","currency REGEXP '^[A-Z]{3}$'","slug NOT REGEXP '[^a-z0-9-]'",
            'UTC_DATE()',' AS SIGNED)','GREATEST(updated,?)','GREATEST(last_event,CAST(','ORDER BY expires,ticket',
            'ORDER BY expires, ticket','MAX(cx_sequence) FROM billing_events'
        ],$sql);
        $sql=preg_replace("~lower\\(f\\.name\\) GLOB '\\*\\.([a-z0-9]+)'~i","lower(f.name) LIKE '%.$1'",$sql);
        $sql=preg_replace('~\bCOLLATE NOCASE\b~i','COLLATE utf8mb4_general_ci',$sql);
        $sql=preg_replace('~(?<![a-z0-9_\x60\x27])reads(?![a-z0-9_\x60\x27])~i','`reads`',$sql);
        if (stripos($sql,'json_extract(')!==false) {
            $sql=preg_replace("~json_extract\\((?:[a-z]+\\.)?original,'\\$\\.[a-z_]+'\\)~i",'JSON_UNQUOTE($0)',$sql);
            $sql=preg_replace("~trim\\((JSON_UNQUOTE\\(json_extract\\(original,'\\$\\.email'\\)\\)),char\\(9,10,11,13,32\\)\\)~i",
                "REGEXP_REPLACE($1,'^[[:space:]]+|[[:space:]]+$','')",$sql);
        }
        return $sql;
    }
}
