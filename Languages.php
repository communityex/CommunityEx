<?php
declare(strict_types=1);

/** Interface labels only. No file path, markup or translation ever comes from the browser. */
final class UiLanguage {
    public const NAMES=['en'=>'English','de'=>'Deutsch','es'=>'Español','fr'=>'Français',
        'it'=>'Italiano','nl'=>'Nederlands','pt'=>'Português','pl'=>'Polski',
        'tr'=>'Türkçe','ja'=>'日本語','pt-BR'=>'Português (Brasil)'];
    private const DEFAULTS=['default'=>'en','enabled'=>['en','de','es','fr','it','nl','pt','pl','tr','ja','pt-BR'],'browser'=>false];
    private static array $config=self::DEFAULTS;
    private static string $current='en', $choice='', $path='/';
    private static bool $secure=false;

    public static function configuration(): array {
        $config=json_decode(setting('interface_languages',''),true,4);
        if (!is_array($config) || !is_string($config['default']??null) || !is_array($config['enabled']??null)
            || !is_bool($config['browser']??null)) return self::DEFAULTS;
        $enabled=self::allowed($config['enabled']);
        if (!$enabled || !in_array($config['default'],$enabled,true)) return self::DEFAULTS;
        return ['default'=>$config['default'],'enabled'=>$enabled,'browser'=>$config['browser']];
    }
    private static function allowed(array $codes): array {
        return array_values(array_filter(array_keys(self::NAMES),static fn($code)=>in_array($code,$codes,true)));
    }

    // Accept regional variants of a supported language. Never use this header
    // for access, prices or tax decisions, and do not retain it in the database.
    public static function negotiate(string $header,array $enabled,string $default): string {
        $best=0.0;
        $language=$default;
        foreach (explode(',',substr($header,0,1024)) as $part) {
            if (!preg_match('~^([a-z]{2})((?:-[a-z0-9]{1,8})*)(?:\s*;\s*q=(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?$~iD',trim($part),$m)) continue;
            $code=strtolower($m[1]);
            // Match the Brazilian regional tag first. An existing site may
            // deliberately offer only the original Portuguese translation.
            if ($code==='pt' && in_array('pt-BR',$enabled,true) &&
                (preg_match('/^-(?:Latn-)?BR(?:-|$)/i',$m[2]) || ($m[2]==='' && !in_array('pt',$enabled,true)))) {
                $code='pt-BR';
            }
            $q=(float)($m[3]??1);
            if ($q>$best && in_array($code,$enabled,true)) {
                $language=$code;
                $best=$q;
            }
        }
        return $language;
    }

    public static function start(bool $secure,string $path): void {
        self::$secure=$secure;
        self::$path=$path;
        $config=self::$config=self::configuration();
        $cookie=$_COOKIE[self::cookieName()]??'';
        self::$choice=in_array($cookie,$config['enabled'],true)?$cookie:'';
        self::$current=self::$choice?:($config['browser']
            ?self::negotiate($_SERVER['HTTP_ACCEPT_LANGUAGE']??'',$config['enabled'],$config['default'])
            :$config['default']);
    }
    private static function cookieName(): string {
        return (self::$secure?'__Secure-':'').'cx_lang_'.substr(hash('sha256',self::$path),0,12);
    }
    public static function current(): string {return self::$current;}
    public static function selectable(): bool {return count(self::$config['enabled'])>1;}

    // Only format visible labels. ISO timestamps, route keys and storage dates
    // keep PHP's exact format and the caller's timezone.
    public static function date(DateTimeImmutable $date,string $format): string {
        $lang=self::$current;
        if ($lang==='en' || !preg_match('/\A(D, )?(M j, Y|F j, Y|j M Y|M Y|F Y|M)(?=$|[ ,])/D',$format,$m)) {
            return $date->format($format);
        }
        // Abbreviations cannot reliably be made by cutting a full name to three letters.
        static $short=[
            'de'=>['Jan.','Feb.','März','Apr.','Mai','Juni','Juli','Aug.','Sept.','Okt.','Nov.','Dez.'],
            'es'=>['ene','feb','mar','abr','may','jun','jul','ago','sept','oct','nov','dic'],
            'fr'=>['janv.','févr.','mars','avr.','mai','juin','juil.','août','sept.','oct.','nov.','déc.'],
            'it'=>['gen','feb','mar','apr','mag','giu','lug','ago','set','ott','nov','dic'],
            'nl'=>['jan','feb','mrt','apr','mei','jun','jul','aug','sep','okt','nov','dec'],
            'pt'=>['jan.','fev.','mar.','abr.','mai.','jun.','jul.','ago.','set.','out.','nov.','dez.'],
            'pl'=>['sty','lut','mar','kwi','maj','cze','lip','sie','wrz','paź','lis','gru'],
            'tr'=>['Oca','Şub','Mar','Nis','May','Haz','Tem','Ağu','Eyl','Eki','Kas','Ara'],
        ];
        $month=(int)$date->format('n')-1;
        $hasDay=str_contains($m[2],'j');
        $full=str_contains($m[2],'F');
        $year=$date->format('Y');
        $day=$date->format('j');
        $weekday=$m[1]!==''?self::text($date->format('D')):'';
        if ($lang==='ja') {
            $label=($m[2]==='M'?'':$year.'年').$date->format('n').'月'.($hasDay?$day.'日':'');
            if ($weekday!=='') $label.='（'.$weekday.'）';
        } else {
            $name=$full?self::text($date->format('F')):$short[$lang==='pt-BR'?'pt':$lang][$month];
            if ($full && $hasDay && $lang==='pl') {
                $name=['stycznia','lutego','marca','kwietnia','maja','czerwca','lipca','sierpnia','września','października','listopada','grudnia'][$month];
            }
            $separator=$full && in_array($lang,['es','pt','pt-BR'],true)?' de ':' ';
            $label=($weekday!==''?$weekday.', ':'').($hasDay?$day.($lang==='de'?'.':'').$separator:'').
                $name.($m[2]==='M'?'':$separator.$year);
        }
        return $label.$date->format(substr($format,strlen($m[0])));
    }

    public static function text(string $key,array $values=[]): string {
        $text=$key;
        if (self::$current!=='en') {
            static $catalog=null;
            if ($catalog===null) {
                $catalog=(require __DIR__.'/LanguageForum.php') + (require __DIR__.'/LanguageAdmin.php')
                    + (require __DIR__.'/LanguageAccount.php') + (require __DIR__.'/LanguageContent.php');
            }
            $column=['de'=>0,'es'=>1,'fr'=>2,'it'=>3,'nl'=>4,'pt'=>5,'pl'=>6,'tr'=>7,'ja'=>8,'pt-BR'=>9][self::$current];
            $text=$catalog[$key][$column]??$key;
        }
        if (!$values) return $text;
        $map=[];
        foreach ($values as $name=>$value) $map['{'.$name.'}']=(string)$value;
        return strtr($text,$map);
    }

    // Only rebuild known navigation parameters. Do not carry tokens or
    // arbitrary return URLs from a form, an activation link or a Referer.
    public static function route(array $source): array {
        $dest=[];
        foreach (['p','id','slug','page','category','q','filter','from','area','forum','days','sort','started_by','topic_field','field_value','per_page','period'] as $key) {
            $v=$source[$key]??null;
            if (!is_string($v) || strlen($v)>600 || !mb_check_encoding($v,'UTF-8') || preg_match('/[\x00-\x1f\x7f]/',$v)) continue;
            if ($key==='p' && (!preg_match('/^[a-z][a-z-]{0,42}$/D',$v)
                || in_array($v,['file','package','preview','profile-cover','art','theme-css','gallery-file','activate-confirm','confirm','setup','stripe-webhook'],true))) continue;
            $dest[$key]=$v;
        }
        return isset($dest['p'])?$dest:[];
    }
    public static function pick(): string {
        $code=$_POST['language']??null;
        ensure(self::selectable() && is_string($code) && ($code==='' || in_array($code,self::$config['enabled'],true)),
            'Language unavailable.',422);
        $return=$_POST['back']??[];
        ensure(is_array($return),'Invalid destination.',400);
        $dest=self::route($return);
        // A language is a browser preference. Keep the cookie independent of
        // accounts, credentials and other installations on the same host.
        $until=defined('HOSTED_PATH')?strtotime('tomorrow UTC'):time()+180*86400;
        setcookie(self::cookieName(),$code,['expires'=>$code===''?1:$until,'path'=>self::$path,
            'secure'=>self::$secure,'httponly'=>true,'samesite'=>'Lax']);
        return $dest?'?'.http_build_query($dest,'','&',PHP_QUERY_RFC3986):'';
    }
    public static function picker(): void {
        if (!self::selectable()) return;
        echo form('language-pick',0,'row theme-picker language-picker').'<label id="language-picker">'.icon('globe',16).' '.cxHtml('Language').
            '<select name="language" dir="ltr"><option value="">'.cxHtml('Automatic').(self::$choice===''?' · '.esc(self::NAMES[self::$current]):'').'</option>';
        foreach (self::$config['enabled'] as $code) {
            echo '<option lang="'.$code.'" value="'.$code.'"'.(self::$choice===$code?' selected':'').'>'.self::NAMES[$code].'</option>';
        }
        echo '</select></label>';
        foreach (self::route($_GET) as $key=>$value) echo '<input type="hidden" name="back['.$key.']" value="'.esc($value).'">';
        echo '<button class="soft">'.cxHtml('Apply').'</button></form>';
    }
    public static function save(): string {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $selected=$_POST['enabled']??[];
        $default=$_POST['default_language']??'';
        $enabled=is_array($selected)?self::allowed($selected):[];
        ensure($enabled && is_array($selected) && count($selected)===count($enabled) && in_array($default,$enabled,true),
            'Enable the default language and select only supported languages.');
        configure('interface_languages',json_encode(['default'=>$default,'enabled'=>$enabled,
            'browser'=>isset($_POST['browser_language'])],JSON_THROW_ON_ERROR));
        $_SESSION['notice']='Language settings saved.';
        return '?p=languages';
    }
    public static function settings(): void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $config=self::$config;
        titleBar(cxText('Languages'));
        echo form('languages',0,'card pad stack').'<label>'.cxHtml('Default language').
            '<select name="default_language">'.options(self::NAMES,$config['default']).'</select></label>'.
            '<fieldset class="stack"><legend>'.cxHtml('Available languages').'</legend>';
        foreach (self::NAMES as $code=>$name) {
            echo '<label class="check"><input type="checkbox" name="enabled[]" value="'.$code.'"'.
                (in_array($code,$config['enabled'],true)?' checked':'').'><span lang="'.$code.'">'.$name.'</span></label>';
        }
        echo '</fieldset><p class="muted">'.cxHtml('Choose one language to hide the picker. Posts and custom content keep their original language.').'</p>'.
            box('browser_language','Use the browser language when available',$config['browser']).
            '<p class="muted">'.cxHtml('A visitor’s explicit choice takes priority on that device.').'</p>'.
            '<button class="btn primary">'.cxHtml('Save changes').'</button></form>';
    }
}

function cxLocale(): string {return UiLanguage::current();}
function cxText(string $english,array $values=[]): string {return UiLanguage::text($english,$values);}
function cxHtml(string $english,array $values=[]): string {
    return htmlspecialchars(cxText($english,$values),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
