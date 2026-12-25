<?php
declare(strict_types=1);

// An account role makes a user eligible to sign in to administration. Until
// reauthentication succeeds, privileged actions see a normal member.
// Profile email and file history use the account role for read-only access.
final class AdminSession {
    public const LIFETIME=1200;
    private static bool $eligible=false;

    public static function resolve(?array &$user): bool {
        self::$eligible=($user['role']??'')==='admin';
        $grant=$_SESSION['admin_grant']??null;
        $now=time();
        if (self::$eligible && is_array($grant) && ($grant['id']??null)===$user['id']
            && ($grant['version']??null)===$user['version'] && is_int($grant['at']??null)
            && $grant['at']<=$now && $grant['at']>$now-self::LIFETIME) return true;
        unset($_SESSION['admin_grant']);
        if (self::$eligible) $user['role']='member';
        return false;
    }

    public static function eligible(): bool {
        return self::$eligible;
    }

    // Shared destinations such as the events list remain ordinary public pages.
    public static function promptFor(string $route): bool {
        if (!self::$eligible || isset($_SESSION['admin_grant'])) return false;
        if (maintenanceActive() || $route==='admin-login') return true;
        if ($route==='topic' && ($_GET['schedule']??'')==='1') return true;
        return adminSection($route) && !in_array($route,['events','gallery','clubs','courses','polls','blog-editor','club-edit','club-members'],true);
    }

    public static function prompt(string $route): never {
        global $me;
        header('X-Robots-Tag: noindex, nofollow');
        header('Content-Language: '.cxLocale());
        $title=cxHtml('Administrator sign-in');
        $next=['layouts'=>'Page layouts','imports'=>'Import forums','migration'=>'Migration review','tasks'=>'Scheduled tasks','setup-guides'=>'Setup guides','updates'=>'Software updates'];
        if ($route==='admin-forums' && ($_GET['edit']??'')==='add') {
            $route='new-forum';
            $next[$route]='Add forum';
        }
        $layout='';
        if ($route==='layouts' && is_string($_GET['type']??null) && strlen($_GET['type'])<=24) {
            // No page lookup or title disclosure until the admin session is open.
            $layout='<input type="hidden" name="layout_type" value="'.esc($_GET['type']).'">'.
                (($_GET['content']??'')==='1'?'<input type="hidden" name="layout_content" value="1">':'');
        }
        $listing=$route==='admin-login'?filter_var($_GET['listing']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):0;
        $topic=$route==='topic' && ($_GET['schedule']??'')==='1'
            ?filter_var($_GET['id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):0;
        // This prompt exits before the normal response rewrite. Its submit
        // target and stylesheet must still resolve at the installation root.
        echo FriendlyUrls::html('<!doctype html><html lang="'.cxLocale().'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'.
            '<title>'.$title.'</title><link rel="stylesheet" href="theme.css"></head><body><main class="wrap narrow"><section class="card pad stack">'.
            '<h1>'.$title.'</h1><p><strong>'.esc($me['name']).'</strong></p><p>'.cxHtml('Confirm your password to open administration for 20 minutes.').'</p>'.
            form('admin-unlock').(isset($next[$route])?'<input type="hidden" name="destination" value="'.$route.'"><strong>'.cxHtml($next[$route]).'</strong>':'').
            $layout.($listing?'<input type="hidden" name="listing" value="'.$listing.'">':'').
            ($topic?'<input type="hidden" name="lock_topic" value="'.$topic.'"><strong>'.cxHtml('Schedule lock').'</strong>':'').
            '<label>'.cxHtml('Password').'<input type="password" name="password" maxlength="512" required autocomplete="current-password" autofocus></label>'.
            '<button class="primary">'.cxHtml('Open administration').'</button></form><a href="./">'.cxHtml('Back to forums').'</a>'.
            actionBtn('logout',0,'Sign out').'</section></main></body></html>');
        exit;
    }

    public static function change(string $action,string $address): never {
        global $me;
        $uid=member();
        ensure(self::$eligible,'Administrator access required.',403);
        if ($action==='admin-lock') {
            unset($_SESSION['admin_grant']);
            self::rotate();
            Assurance::event('admin-lock',$uid);
            redirectTo('');
        }
        ensure($action==='admin-unlock','Invalid action.',403);
        throttle('admin-reauth-ip:'.$address,24,300);
        throttle('admin-reauth-user:'.$uid,8,300);
        $password=secretField('password');
        $hash=$me['password']??null;
        ensure(is_string($hash) && $hash!=='' && $password!=='' && !str_contains($password,"\0")
            && password_verify($password,$hash),'Sign-in details were not accepted.',403);
        // Avoid elevating a session that was reset, blocked or demoted while
        // the password verifier was running. Each later request reloads it too.
        ensure(value("SELECT 1 FROM users WHERE id=? AND version=? AND blocked=0 AND role='admin' AND password=?",
            [$uid,$me['version'],$hash]),'Sign in again.',403);
        self::rotate();
        Assurance::event('admin-unlock',$uid);
        $_SESSION['admin_grant']=['id'=>$uid,'version'=>$me['version'],'at'=>time()];
        // Only the known internal destination can change the post-unlock landing page.
        $listing=filter_var($_POST['listing']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($listing) redirectTo('?p=downloads&id='.$listing.'&readers=1#readers');
        $topic=filter_var($_POST['lock_topic']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($topic) redirectTo('?p=topic&id='.$topic.'&schedule=1#topic-lock');
        // Reconstruct the editor from an allowed page type, never a posted URL.
        $type=$_POST['layout_type']??'';
        if (($_POST['destination']??'')==='layouts' && is_string($type) && $type!=='' && strlen($type)<=24
            && isset(pageLayoutTypes($type)[$type])) {
            $content=str_starts_with($type,'page-') && ($_POST['layout_content']??'')==='1';
            redirectTo('?p=layouts&type='.rawurlencode($type).($content?'&content=1':''));
        }
        redirectTo(match($_POST['destination']??'') {
            'layouts'=>'?p=layouts','imports'=>'?p=imports','migration'=>'?p=migration','tasks'=>'?p=tasks','setup-guides'=>'?p=setup-guides',
            'new-forum'=>'?p=admin-forums&edit=add','updates'=>'?p=updates',default=>'?p=admin'
        });
    }

    private static function rotate(): void {
        ensure(session_regenerate_id(true),'Unable to renew your session. Sign in again.',503);
        $_SESSION['csrf']=bin2hex(random_bytes(32));
    }
}
