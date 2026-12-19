<?php
declare(strict_types=1);

/** Only affects publication. It never grants permission to post, upload or view a file. */
final class ApprovalPolicy {
    private const KINDS=['topics'=>'New topics','replies'=>'Replies','edits'=>'Post edits','downloads'=>'Download submissions'];
    private const CHOICES=['0'=>'Publish immediately','1'=>'Require approval'];

    private static function key(string $scope,int $id,string $kind): string {
        return $scope==='site'?'review_'.$kind:"review_{$kind}_{$scope}_$id";
    }

    public static function required(string $kind,int $uid): bool {
        ensure($uid>0 && isset(self::KINDS[$kind]),'Invalid approval check.',500);
        $member=setting(self::key('member',$uid,$kind));
        if ($member!=='') return $member!=='0';
        // A restrictive group wins a conflict. Never use the order of memberships.
        $teams=array_map('intval',array_column(rows('SELECT team FROM membership WHERE user=?',[$uid]),'team'));
        $direct=false;
        foreach (array_chunk($teams,200) as $chunk) {
            $keys=array_map(static fn($id)=>self::key('group',$id,$kind),$chunk);
            $placeholders=implode(',',array_fill(0,count($keys),'?'));
            foreach (rows("SELECT value FROM settings WHERE name IN ($placeholders)",$keys) as $row) {
                if ($row['value']!=='0') return true;
                $direct=true;
            }
        }
        return !$direct && setting('review_'.$kind,'0')!=='0';
    }

    private static function target(string $scope,int $id): void {
        $uid=memberAdminActor();
        if ($scope==='site' && $id===0) return;
        if ($scope==='group' && $id>0) {
            ensure(value('SELECT 1 FROM teams WHERE id=?',[$id]),'Group not found.',404);
            return;
        }
        ensure($scope==='member' && $id>0,'Invalid moderation target.');
        $u=one('SELECT id,name,email,role,password IS NOT NULL AS has_password FROM users WHERE id=?',[$id]);
        ensure($u && !memberAdminProtected($u,$uid),'This account is protected.',403);
    }

    private static function current(string $scope,int $id): array {
        $values=[];
        foreach (self::KINDS as $kind=>$label)
            $values[$kind]=setting(self::key($scope,$id,$kind),$scope==='site'?'0':'inherit');
        if ($scope==='site' && !defined('HOSTED_GAME')) $values['member_packages']=setting('member_packages','0');
        return $values;
    }

    private static function version(string $scope,int $id,array $values): string {
        return hash('sha256',json_encode([$scope,$id,$values],JSON_THROW_ON_ERROR));
    }

    public static function controls(string $scope,int $id): string {
        self::target($scope,$id);
        $current=self::current($scope,$id);
        $choices=self::CHOICES;
        if ($scope!=='site') $choices=['inherit'=>$scope==='member'?'Use group and site defaults':'Use site default']+$choices;
        $html='<section id="publishing-approval" class="card pad stack"><h2>'.cxHtml('Publishing approval').'</h2>'.
            '<p>Only an administrator can approve held items. A member override takes priority over groups. If groups disagree, approval is required. Unset choices follow the site default.</p>'.
            form('approval-settings',$id).'<input type="hidden" name="approval_scope" value="'.$scope.'">'.
            '<input type="hidden" name="approval_revision" value="'.self::version($scope,$id,$current).'">';
        foreach (self::KINDS as $kind=>$label) {
            $html.='<label>'.cxHtml($label).'<select name="review_'.$kind.'">'.options(array_map('cxText',$choices),$current[$kind]).'</select></label>';
            if ($scope==='member') $html.='<small>'.cxHtml('Current rule').' · '.cxHtml(self::CHOICES[(int)self::required($kind,$id)]).'</small>';
        }
        if ($scope==='site') {
            $html.='<small>Unlocked administrators can publish forum posts directly. The download setting also covers publishing a listing in administration. A held edit temporarily hides the edited content.</small>';
            if (isset($current['member_packages'])) {
                $html.=box('member_packages','Allow members to submit download files',$current['member_packages']==='1').
                    '<small>When enabled, members can submit permitted file types in visible categories. Choose Require approval for downloads before enabling submissions if every new package needs review.</small>';
            }
            $html.='<p>Set exceptions in <a href="?p=group-limits">Group limits</a> or <a href="?p=admin-members">Members</a>. Existing decisions and items awaiting review stay unchanged.</p>';
        }
        return $html.'<div><button class="primary">'.cxHtml('Save approval rules').'</button></div></form></section>';
    }

    public static function save(int $id): string {
        global $db;
        $scope=field('approval_scope',12);
        self::target($scope,$id);
        ensure($db->inTransaction(),'Save approval rules in a write transaction.',500);
        $prior=self::current($scope,$id);
        ensure(hash_equals(self::version($scope,$id,$prior),field('approval_revision',64)),'Approval settings changed. Reload before saving.',409);
        $next=[];
        foreach (self::KINDS as $kind=>$label) {
            $choice=field('review_'.$kind,12);
            ensure(isset(self::CHOICES[$choice]) || ($choice==='inherit' && $scope!=='site'),'Choose an approval rule for each item.');
            $next[$kind]=$choice;
        }
        if ($scope==='site') {
            if (defined('HOSTED_GAME')) ensure(!isset($_POST['member_packages']),'Uploads are unavailable on this preview.',403);
            else {
                ensure(!isset($_POST['member_packages']) || $_POST['member_packages']==='on','Invalid submission setting.');
                configure('member_packages',isset($_POST['member_packages'])?'1':'0');
            }
        }
        foreach ($next as $kind=>$choice) {
            $name=self::key($scope,$id,$kind);
            if ($choice==='inherit') query('DELETE FROM settings WHERE name=?',[$name]);
            else configure($name,$choice);
        }
        $changes=[];
        foreach (self::current($scope,$id) as $k=>$v) if ($prior[$k]!==$v) $changes[]="$k=$v";
        if ($changes) audit(memberAdminActor(),"Changed $scope publishing rules #$id · ".implode(', ',$changes));
        $_SESSION['notice']='Approval rules saved.';
        return match ($scope) {
            'member'=>"?p=admin-members&id=$id",'group'=>"?p=group-limits&id=$id",default=>'?p=approvals'
        }.'#publishing-approval';
    }

    public static function render(): void {
        memberAdminActor();
        titleBar('Publishing approvals','<a class="btn soft" href="#publishing-approval">'.cxHtml('Approval settings').'</a>');
        echo '<div class="stack">';
        PostApprovals::render();
        require_once __DIR__.'/DownloadApprovals.php';
        DownloadApprovals::render();
        echo self::controls('site',0).'</div>';
    }
}
