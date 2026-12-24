<?php
declare(strict_types=1);

/** Run optional Invision readers against the same private copy in the original
 * import transaction. Their CLI commands remain standalone transactions. */
final class InvisionMigration {
    private static bool $joining=false;

    public static function joining(): bool {
        return self::$joining;
    }
    public static function restorePolicy(string $text): int {
        global $db;
        ensure(PHP_SAPI==='cli' && $db->inTransaction(),'A private migration is required.',409);
        if (trim($text)==='' || mb_strlen($text)>100000 || setting('privacy_revision','0')!=='0'
            || setting('privacy_policy_body')!=='') return 0;
        configure('privacy_policy_body',$text);
        configure('privacy_revision','1');
        return 1;
    }

    // A module that encounters an unsupported export can roll back its own
    // work. Database errors and unexpected exceptions abort the entire import.
    private static function stage(string $label,callable $fn): array {
        global $db;
        ImportJobs::progress('Importing '.$label);
        $db->exec('SAVEPOINT cx_module');
        self::$joining=true;
        try {
            $result=$fn();
            unset($result['status'],$result['version']);
            $totals=array_filter($result,'is_int');
            $db->exec('RELEASE SAVEPOINT cx_module');
            return ['status'=>'included','counts'=>$totals];
        } catch (Problem $e) {
            if ($e->getCode()!==422) throw $e;
            $db->exec('ROLLBACK TO SAVEPOINT cx_module');
            $db->exec('RELEASE SAVEPOINT cx_module');
            return ['status'=>'review','counts'=>[]];
        } finally {self::$joining=false;}
    }

    public static function run(int $version,string $path,string $prefix,array $inventory,array $options,?array $owner): array {
        global $db;
        ensure(PHP_SAPI==='cli' && !Assurance::restricted() && $db->inTransaction() && !self::$joining,
            'Use the private import worker for a full migration.',409);
        $seen=array_fill_keys(array_merge(array_keys($inventory['tables']),$inventory['unmappedTables']),true);
        $included=static fn(string ...$names)=>(bool)array_intersect_key($seen,array_flip($names));
        if (file_get_contents($path,false,null,0,2)==="\x1f\x8b") {
            ensure(rename($path,$path.'.gz'),'Cannot prepare the compressed backup.');
            $path.='.gz';
        }
        $report=[];
        $policy=value("SELECT metadata FROM history WHERE dataset='community_privacy' LIMIT 1");
        if ($policy) {
            $restored=self::restorePolicy(json_decode($policy,true,8,JSON_THROW_ON_ERROR)['text']??'');
            $report['Privacy policy']=['status'=>$restored?'included':'review','counts'=>['notices'=>$restored]];
        }
        if ($included('core_members_warn_logs','core_rc_index','core_rc_reports')) {
            require_once __DIR__.'/Moderation.php';
            $report['Moderation']=self::stage('moderation',fn()=>importModeration(true));
        }
        if ($included('core_member_status_updates')) {
            require_once __DIR__.'/StatusImport.php';
            $report['Status updates']=self::stage('status updates',fn()=>importStatuses($version,$path,$prefix,true));
        }
        if ($included('core_member_ranks','core_badges','core_member_badges') || !empty($inventory['memberPoints'])) {
            require_once __DIR__.'/AchievementImport.php';
            $report['Achievements']=self::stage('achievements',fn()=>importAchievements($version,$path,$prefix,true));
        }
        if ($included('cms_databases') && array_filter(array_keys($seen),static fn($n)=>str_starts_with($n,'cms_custom_database_'))) {
            require_once __DIR__.'/CmsImport.php';
            $report['CMS records']=self::stage('CMS records',fn()=>(new CmsImporter())->run((string)$version,$path,$prefix,true));
        }
        if ($included('blog_entries')) {
            require_once __DIR__.'/BlogImport.php';
            $report['Blogs']=self::stage('blogs',fn()=>(new BlogImporter())->run((string)$version,$path,$prefix,true));
        }
        if ($included('downloads_downloads')) {
            require_once __DIR__.'/DownloadHistory.php';
            $report['Download totals']=self::stage('download totals',fn()=>importDownloadHistory($version,$path,$prefix,true,!empty($options['readers'])));
        }
        $donations=$included('nexus_donate_goals','nexus_donate_logs');
        if ($included('nexus_packages') || $donations) {
            require_once __DIR__.'/CommerceImport.php';
            $history=$donations || $included('nexus_purchases','nexus_invoices','nexus_transactions','nexus_customer_spend');
            $catalog=fn(bool $withHistory)=>(new CommerceImporter())->run((string)$version,$path,$prefix,true,$withHistory);
            $report['Commerce']=self::stage('commerce',fn()=>$catalog($history));
            if ($history && $included('nexus_packages') && $report['Commerce']['status']==='review') {
                $report['Catalog']=self::stage('catalog',fn()=>$catalog(false));
            }
        }
        if ($included('gallery_images')) $report['Gallery files']=['status'=>'review','counts'=>[]];
        if (!empty($options['logins']) && (!$owner || !empty($options['owner']))) {
            require_once __DIR__.'/InvisionAccounts.php';
            ImportJobs::progress('Matching sign-ins');
            $report['Sign-ins']=['status'=>'included','counts'=>InvisionAccounts::migrate($path,$prefix,$options)];
        }
        if (!empty($options['rights'])) {
            $clubs=query("UPDATE clubs SET archived=0,mode='approval' WHERE source_type='open' AND source_id IS NOT NULL")->rowCount();
            $report['Open clubs']=['status'=>'included','counts'=>['listings'=>$clubs]];
        }
        if (!empty($options['navigation'])) {
            configure('navigation','custom');
            configure('custom_more','1');
        }
        configure('invision_report',json_encode($report,JSON_THROW_ON_ERROR));
        return $report;
    }
}
