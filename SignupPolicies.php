<?php
declare(strict_types=1);

/** Registration notices are separate from account activation and marketing preferences. */
final class SignupPolicies {
    private const DISPLAY=['hidden'=>'Hidden','link'=>'Link only','collapsed'=>'Collapsed','expanded'=>'Expanded'];
    private const DEFAULTS=[
        'policy_revision'=>'0','privacy_display'=>'collapsed','terms_display'=>'hidden',
        'privacy_required'=>'0','terms_required'=>'0','privacy_intro'=>'','terms_body'=>''
    ];

    private static function settings(): array {
        $values=self::DEFAULTS;
        foreach (rows("SELECT name,value FROM settings WHERE name IN ('policy_revision','privacy_display','terms_display',
            'privacy_required','terms_required','privacy_intro','terms_body')") as $row) $values[$row['name']]=$row['value'];
        return $values;
    }

    private static function route(): string {
        return defined('HOSTED_GAME') && HOSTED_GAME?'?p=preview-access':'?p=guard';
    }

    public static function adminLink(): string {
        return '<a class="btn soft" href="'.self::route().'#signup-notices">'.cxHtml('Signup notices').'</a>';
    }

    public static function admin(): string {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $v=self::settings();
        $html='<section class="card pad stack" id="signup-notices"><h2>'.cxHtml('Signup notices').'</h2>'.
            '<p>Choose what applicants see before they submit. Required boxes start unchecked. Account approval is a separate setting under New accounts.</p>'.
            form('privacy-signup').'<input type="hidden" name="policy_revision" value="'.esc($v['policy_revision']).'">';
        $choices=array_map('cxText',self::DISPLAY);
        foreach (['privacy'=>'Privacy notice','terms'=>'Terms of use'] as $key=>$label) {
            $privacy=$key==='privacy';
            $html.='<fieldset class="stack"><legend>'.cxHtml($label).'</legend>'.
                '<label>'.cxHtml('How to display').'<select name="'.$key.'_display">'.options($choices,$v[$key.'_display']).'</select></label>';
            if ($privacy) {
                $html.='<small><a href="?p=privacy-admin#public-notice">Edit the full privacy notice</a>. Hiding it here leaves the public privacy page available.</small>'.
                    privacyTextArea('privacy_intro','Optional introduction for new applicants',$v['privacy_intro'],2000);
            } else {
                $html.=privacyTextArea('terms_body','Terms of use for this community',$v['terms_body'],30000).
                    '<small>Use plain text and line breaks. Hidden terms stay saved as a private draft.</small>';
            }
            $html.='<label class="check"><input type="checkbox" name="'.$key.'_required" value="1"'.
                ($v[$key.'_required']==='1'?' checked':'').'>'.cxHtml($privacy?'Require acknowledgement':'Require acceptance').'</label></fieldset>';
        }
        return $html.'<small>Review the published text before opening registration. Save your own dated copy of each version. Changes apply to new submissions.</small>'.
            '<div class="tools"><button class="primary">'.cxHtml('Save signup notices').'</button>'.
            '<a href="?p=privacy" target="_blank" rel="noopener">'.cxHtml('Privacy and terms').'</a></div></form></section>';
    }

    public static function save(int $uid): string {
        global $admin;
        ensure($admin && $uid===member(),'Administrator access required.',403);
        $revision=setting('policy_revision','0');
        ensure(field('policy_revision',16)===$revision,'Signup notices changed. Reload before saving.',409);
        $v=['privacy_intro'=>field('privacy_intro',2000,false),'terms_body'=>field('terms_body',30000,false)];
        foreach (['privacy','terms'] as $key) {
            $mode=field($key.'_display',16);
            ensure(isset(self::DISPLAY[$mode]),'Choose a valid display style.');
            $required=$_POST[$key.'_required']??'0';
            ensure(in_array($required,['0','1'],true),'Invalid signup requirement.');
            ensure($mode!=='hidden' || $required==='0','Show each notice that requires a response.');
            $v[$key.'_display']=$mode;
            $v[$key.'_required']=$required;
        }
        ensure($v['terms_display']==='hidden' || preg_match('/[^\s\p{Z}\p{C}]/u',$v['terms_body']),'Enter the terms of use before showing them.');
        $next=(string)((int)$revision+1);
        foreach ($v as $key=>$value) configure($key,$value);
        configure('policy_revision',$next);
        audit($uid,'Published signup notice settings #'.$next);
        $_SESSION['notice']='Signup notices saved.';
        return self::route().'#signup-notices';
    }

    private static function intro(array $v): string {
        return $v['privacy_intro']===''?'':'<p>'.nl2br(esc($v['privacy_intro'])).'</p>';
    }

    public static function published(): string {
        $v=self::settings();
        $html=$v['privacy_display']==='hidden'?'':self::intro($v);
        if (in_array($v['terms_display'],['link','collapsed','expanded'],true)) {
            $html.='<section class="card pad stack" id="terms"><h2>'.cxHtml('Terms of use').'</h2><p>'.
                nl2br(esc($v['terms_body'])).'</p></section>';
        }
        return $html;
    }

    // Bind the form to the actual published content, including fallback privacy text.
    // This is a freshness check. The ordinary form token still enforces CSRF protection.
    private static function stamp(array $v): string {
        if ($v['terms_display']==='hidden') unset($v['terms_body']);
        if ($v['privacy_display']==='hidden') unset($v['privacy_intro']);
        else $v['notice']=[setting('privacy_revision','0'),privacyNoticeBody()];
        return hash('sha256',json_encode($v,JSON_THROW_ON_ERROR));
    }

    public static function form(): string {
        $v=self::settings();
        $html='<input type="hidden" name="policy_stamp" value="'.self::stamp($v).'">';
        foreach (['privacy','terms'] as $key) {
            $style=$v[$key.'_display'];
            if ($style==='hidden') continue;
            $privacy=$key==='privacy';
            $href=$privacy?'?p=privacy#notice':'?p=privacy#terms';
            $link='<a target="_blank" rel="noopener" href="'.$href.'">'.cxHtml($privacy?'Read the privacy notice':'Read the terms of use').'</a>';
            if ($privacy) $html.=self::intro($v);
            if ($style==='link') $html.=$link;
            elseif ($privacy) {
                $notice=privacyCollectionNotice();
                $html.=$style==='expanded'?str_replace('<details>','<details open>',$notice):$notice;
            } else {
                $html.='<details'.($style==='expanded'?' open':'').'><summary>'.cxHtml('Terms of use').'</summary><p>'.
                    nl2br(esc($v['terms_body'])).'</p>'.$link.'</details>';
            }
            if ($v[$key.'_required']==='1') {
                $html.='<label class="check"><input type="checkbox" name="accept_'.$key.'" value="1" required>'.
                    cxHtml($privacy?'I acknowledge the privacy notice.':'I agree to the terms of use.').'</label>';
            }
        }
        $method=activationMode();
        if ($method==='review') $html.='<small>'.cxHtml('An administrator must approve your account before you can sign in.').'</small>';
        if ($method==='email') $html.='<small>'.cxHtml('Confirm your email address before signing in.').'</small>';
        return $html;
    }

    /** Called under the same write lock as account or application creation. */
    public static function validate(): string {
        $v=self::settings();
        $flags='';
        foreach (['privacy'=>'Please acknowledge the privacy notice.','terms'=>'Please agree to the terms of use.'] as $key=>$message) {
            if ($v[$key.'_required']!=='1') continue;
            ensure(in_array($v[$key.'_display'],['link','collapsed','expanded'],true),'Registration is unavailable.',503);
            ensure(($_POST['accept_'.$key]??null)==='1',cxText($message));
            $flags.=$key[0];
        }
        // Older integrations without a stamp remain usable until a response is required.
        if ($flags==='' && !array_key_exists('policy_stamp',$_POST)) return '';
        $stamp=self::stamp($v);
        ensure(is_string($_POST['policy_stamp']??null) && hash_equals($stamp,$_POST['policy_stamp']),
            cxText('The signup notices changed. Reload and review them again.'),409);
        return $flags===''?'':implode('/',[$flags,$v['policy_revision'],setting('privacy_revision','0'),time(),$stamp]);
    }

    // Keep the acceptance receipt with the pending application until activation.
    // The original confirmation-code hash is passed unchanged to password_verify.
    public static function wrap(string $digest,string $receipt): string {
        return $receipt===''?$digest:'policy1|'.$receipt.'|'.$digest;
    }

    public static function unwrap(?string $stored): array {
        if (!str_starts_with($stored??'','policy1|')) return [$stored,''];
        $parts=explode('|',$stored,3);
        ensure(count($parts)===3 && $parts[2]!=='' && self::validReceipt($parts[1]),'Invalid application. Apply again.',409);
        return [$parts[2],$parts[1]];
    }

    private static function validReceipt(string $receipt): bool {
        return preg_match('~\A(?:p|t|pt)/[0-9]{1,16}/[0-9]{1,16}/[0-9]{1,12}/[0-9a-f]{64}\z~',$receipt)===1;
    }

    public static function record(int $uid,string $receipt): void {
        if ($receipt==='') return;
        ensure(self::validReceipt($receipt),'Invalid application. Apply again.',409);
        [$flags,$policy,$privacy,$at,$stamp]=explode('/',$receipt);
        $what=($flags==='pt'?'privacy and terms':($flags==='p'?'privacy':'terms'));
        audit($uid,"Signup policies · $what · revision $policy · privacy $privacy · ".gmdate('Y-m-d H:i:s',(int)$at)." UTC · $stamp");
    }
}
