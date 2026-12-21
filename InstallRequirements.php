<?php
declare(strict_types=1);

// This diagnostic runs even when PHP cannot load the application or PDO.
// It never reads site credentials, connects to a server or creates site files.
final class InstallRequirements {
    public const DRIVERS=['sqlite'=>'SQLite','mysql'=>'MySQL','mariadb'=>'MariaDB','pgsql'=>'PostgreSQL'];

    public static function required(): array {
        $checks=['64-bit PHP 8.3 or later'=>PHP_INT_SIZE===8 && PHP_VERSION_ID>=80300,
            'Argon2id'=>defined('PASSWORD_ARGON2ID') && in_array('argon2id',password_algos(),true)];
        foreach (['PDO','mbstring','dom','fileinfo','filter','session','zlib'] as $module) {
            $checks[$module]=extension_loaded($module);
        }
        return $checks;
    }

    private static function optional(): array {
        return [
            'cURL · online imports and CAPTCHA'=>function_exists('curl_init'),
            'GD · gallery and image processing'=>function_exists('imagecreatefromstring') && function_exists('imagejpeg') && function_exists('imagepng'),
            'ZIP · release, theme and add-on packages'=>class_exists('ZipArchive',false),
            'OpenSSL · TLS for outgoing mail'=>extension_loaded('openssl'),
            'Sodium · protected legacy sign-ins'=>function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt'),
            'File uploads · attachments and browser imports'=>(bool)ini_get('file_uploads') && (int)ini_get('max_file_uploads')>0
        ];
    }

    private static function database(string $driver): array {
        $pdo=['sqlite'=>'sqlite','mysql'=>'mysql','mariadb'=>'mysql','pgsql'=>'pgsql'][$driver];
        $available=class_exists('PDO',false) && in_array($pdo,PDO::getAvailableDrivers(),true);
        $result=['pdo_'.$pdo=>$available];
        if ($driver==='sqlite' && $available) {
            static $checked=null;
            if ($checked!==null) return $checked;
            // Check actual SQLite capabilities, including builds without JSON.
            $ready=false;
            try {
                $memory=new PDO('sqlite::memory:');
                $memory->exec('CREATE TABLE probe (v INTEGER)');
                $ready=(int)$memory->query("INSERT INTO probe VALUES(json_valid('[]')) RETURNING v")->fetchColumn()===1;
            } catch (Throwable $e) {
                // The visitor does not need driver error details or paths.
            }
            $result['SQLite with JSON and RETURNING']=$ready;
            $checked=$result;
        }
        return $result;
    }

    public static function problem(string $driver): string {
        if (!isset(self::DRIVERS[$driver])) return 'Choose sqlite, mysql, mariadb or pgsql.';
        $missing=array_keys(self::required()+self::database($driver),false,true);
        return $missing?'Required for '.self::DRIVERS[$driver].' · '.implode(', ',$missing).'. Enable missing modules or upgrade PHP and its libraries, then retry.':'';
    }

    public static function report(?string $selected): bool {
        if ($selected!==null && !isset(self::DRIVERS[$selected])) {
            echo "Usage: php console.php requirements [sqlite|mysql|mariadb|pgsql]\n";
            return false;
        }
        echo 'CommunityEx requirements · PHP ',PHP_VERSION,' · ',PHP_INT_SIZE*8,"-bit\n";
        $required=self::required();
        $ready=!in_array(false,$required,true);
        foreach ($required as $name=>$ok) echo $ok?'[OK] ':'[Missing] ',$name,"\n";
        $any=false;
        foreach (self::DRIVERS as $key=>$name) {
            $checks=self::database($key);
            $ok=!in_array(false,$checks,true);
            $any=$any || $ok;
            if ($key===$selected && !$ok) $ready=false;
            echo $ok?'[OK] ':'[Unavailable] ',$name,$key===$selected?' (selected)':'',' · ',implode(', ',array_keys($checks)),"\n";
            if (!$ok && $key===$selected) echo self::problem($key),"\n";
        }
        foreach (self::optional() as $name=>$ok) echo $ok?'[OK] ':'[Optional] ',$name,"\n";
        echo "Only the selected database driver is required. Server credentials and permissions are checked during installation.\n";
        if (!$ready || !$any) {
            echo "Enable missing modules for this PHP build or upgrade PHP and its libraries. Check php --ini and retry.\n";
            return false;
        }
        return true;
    }

    // The caller verifies the single-use setup key before disclosing capabilities.
    public static function panel(string $selected): void {
        ?><section class="stack" aria-label="Installation requirements">
<h3>Installation requirements</h3>
<div aria-live="polite">
<?php foreach (self::DRIVERS as $key=>$name):
    $problem=self::problem($key);?>
<p data-for="<?=$key?>"<?=$key!==$selected?' hidden':''?><?=$problem?' class="notice"':''?>><?=esc($problem?:$name.' · Required PHP modules available.')?></p>
<?php endforeach;?></div>
<details<?=self::problem($selected)?' open':''?>><summary>PHP modules and optional features</summary>
<p>Web PHP <?=esc(PHP_VERSION)?> · <?=PHP_INT_SIZE*8?>-bit</p>
<ul><?php foreach (self::required() as $name=>$ok):?><li><?=esc($name)?> · <strong><?=$ok?'Ready':'Required'?></strong></li><?php endforeach;?></ul>
<p>Only the driver for your chosen database is required. Server access is checked during installation.</p>
<ul><?php foreach (self::DRIVERS as $key=>$name): $checks=self::database($key);?>
<li><?=esc($name)?> · <?=esc(implode(', ',array_keys($checks)))?> · <?=in_array(false,$checks,true)?'Unavailable':'Ready'?></li>
<?php endforeach;?></ul>
<h4>Optional features</h4>
<ul><?php foreach (self::optional() as $name=>$ok):?><li><?=esc($name)?> · <?=$ok?'Ready':'Unavailable'?></li><?php endforeach;?></ul>
<p>Per-file limit <?=esc((string)ini_get('upload_max_filesize'))?> · POST limit <?=esc((string)ini_get('post_max_size'))?></p>
<p>Enable missing extensions in the web host’s PHP settings and reload PHP if necessary. Console PHP can use different settings.</p>
</details><a href="?p=setup">Recheck before entering details</a></section>
<?php
    }
}
