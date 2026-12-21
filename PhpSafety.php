<?php
declare(strict_types=1);

/** Report only known PHP entry points in the serving process. Never execute
 * a command, load a module or call a foreign function to test availability. */
final class PhpSafety {
    private const PROCESS=['exec','system','shell_exec','passthru','popen','proc_open','pcntl_exec','pcntl_fork','expect_popen'];

    // PHP 8 allows application code to reuse a disabled function's name.
    // Distinguish a user-defined replacement from the original native API.
    private static function native(string $name): ?bool {
        if (!function_exists($name)) return false;
        try {
            return (new ReflectionFunction($name))->isInternal();
        } catch (Throwable) {
            return null;
        }
    }

    private static function enabled(string $directive): ?bool {
        if (self::native('ini_get')!==true) return null;
        $value=ini_get($directive);
        if ($value===false) return null;
        $value=strtolower(trim($value));
        if ($directive==='ffi.enable' && $value==='preload') return PHP_SAPI==='cli';
        return filter_var($value,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
    }

    // Configuration and what the running worker actually exposes can differ.
    // Only show the fixed checklist, never the site's full disabled list.
    private static function inventory(): array {
        static $cached;
        if (isset($cached)) return $cached;
        $list=self::native('ini_get')===true?ini_get('disable_functions'):false;
        $disabled=$list===false?[]:preg_split('/[\s,]+/',strtolower($list),-1,PREG_SPLIT_NO_EMPTY);
        $result=[];
        foreach ([...self::PROCESS,'dl'] as $name) {
            $builtin=self::native($name);
            $listed=in_array($name,$disabled,true);
            $result[$name]=match(true) {
                $builtin===null=>'Unknown',
                !$builtin && $listed=>'Disabled by PHP',
                !$builtin && function_exists($name)=>'User-defined replacement',
                !$builtin=>$list===false?'Unavailable · policy unknown':'Not available',
                $listed=>'Configuration mismatch',
                $name==='dl'=>match(self::enabled('enable_dl')) {
                    true=>'Available', false=>'Disabled by PHP', null=>'Unknown'
                },
                default=>'Available'
            };
        }
        $result['FFI']=match(true) {
            !extension_loaded('ffi') || !class_exists('FFI',false)=>'Not available',
            self::native('ini_get')===true && strtolower(trim((string)ini_get('ffi.enable')))==='preload' && PHP_SAPI!=='cli'=>'Preload only',
            default=>match(self::enabled('ffi.enable')) {
                true=>'Available', false=>'Disabled by PHP', null=>'Unknown'
            }
        };
        return $cached=$result;
    }

    private static function findings(): array {
        $process=$native=$unknown=[];
        foreach (self::inventory() as $name=>$status) {
            if (in_array($status,['Unknown','Configuration mismatch','Unavailable · policy unknown'],true)) $unknown[]=$name;
            elseif ($status==='Available' && in_array($name,self::PROCESS,true)) $process[]=$name;
            elseif ($status==='Available') $native[]=$name;
        }
        return [$process,$native,$unknown];
    }

    public static function badge(): string {
        global $admin;
        if (!$admin || self::findings()===[[],[],[]]) return '';
        $label=cxHtml('Review PHP capabilities');
        return '<a class="badge" href="?p=admin#php-safety" aria-label="'.$label.'" title="'.$label.'">PHP</a>';
    }

    public static function panel(): void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        [$process,$native,$unknown]=self::findings();
        echo '<section id="php-safety" class="card pad" tabindex="-1"><h2>'.cxHtml('PHP capabilities').'</h2>';
        echo '<p><strong>PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'</strong> · '.esc(PHP_SAPI).
            ' · '.cxHtml('Current web request').'</p>';
        if ($process || $native) {
            echo '<p class="notice">'.cxHtml('Review these enabled PHP capabilities. They can increase the impact of a compromised web application.').'</p>';
            if ($process) echo '<p><strong>'.cxHtml('Process control').'</strong><br><code>'.implode('</code>, <code>',$process).'</code></p>';
            if ($native) echo '<p><strong>'.cxHtml('Native code access').'</strong><br><code>'.implode('</code>, <code>',$native).'</code></p>';
        }
        if ($unknown) echo '<p>'.cxHtml('PHP could not confirm availability for these checks.').' <code>'.
            implode('</code>, <code>',$unknown).'</code></p>';
        if (!$process && !$native && !$unknown) {
            echo '<p>'.cxHtml('None of the checked capabilities were detected in this web request.').'</p>';
        }
        $rows=self::inventory();
        echo '<details><summary>'.cxHtml('All capability checks').' ('.count($rows).')</summary><dl>';
        foreach ($rows as $name=>$status) {
            echo '<div class="row"><dt class="grow">'.esc($name).'</dt><dd>'.cxHtml($status).'</dd></div>';
        }
        echo '</dl><p>'.cxHtml('Available means PHP exposes the native feature. Server policies can still restrict it. No commands were run.').'</p></details>';
        echo '<p class="muted">'.cxHtml('This check reports availability. It does not establish compromise, security or compliance.').'</p>';
        echo '<details><summary>'.cxHtml('How to review the server').'</summary>'.
            '<p>'.cxHtml('Ask your host which features this site needs. Back up the web PHP configuration and test changes on a separate copy.').'</p>'.
            '<p>'.cxHtml('Review disable_functions for process functions, enable_dl for dynamic loading and ffi.enable for native calls. Check other sites sharing PHP before changing anything.').'</p>'.
            '<p>'.cxHtml('Verify sign-in, uploads and scheduled jobs. The command line can use different settings. See PHP-SAFETY.md in the distribution for testing and rollback.').'</p></details></section>';
    }
}
