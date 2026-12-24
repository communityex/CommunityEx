<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

/** Synthetic SQL only, including canaries in fields the importer must ignore. */
function commerceImportTests(string $dir): void {
    global $db;
    require_once __DIR__.'/CommerceImport.php';
    require_once __DIR__.'/ImportJobs.php';
    require_once __DIR__.'/InvisionMigration.php';
    $prior=$db??null;
    $site=$dir.'/history-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot create history fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null] as $key=>$v) {
        $env[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        foreach ([4,5] as $version) {
            $p=$version===4?'':'demo_';
            $sql=sqlFixture($version,$p).<<<SQL
                INSERT INTO {$p}core_applications(app_directory,app_version) VALUES ('nexus','$version.1');
                INSERT INTO {$p}core_members(member_id,name,email,member_group_id,joined)
                    VALUES (22,'Duplicate','LEE@example.test',7,1440000000);
                INSERT INTO {$p}nexus_packages(p_id,p_name,p_stock,p_renew_options,p_base_price)
                    VALUES (18,'Book',2,'[]','{"GBP":"6.1700","USD":9.25,"EUR":8.456,"other":"canary"}'),
                        (19,'Omit canary plan',3,NULL,NULL),(20,'Omit canary recurring',0,'[1]',NULL);
                INSERT INTO {$p}nexus_packages_products(p_id,p_subscription) VALUES (18,0),(19,1),(20,0);
                INSERT INTO {$p}nexus_customers(member_id,cm_first_name,cm_last_name,cm_phone,cm_profiles)
                    VALUES (12,'canary','canary','canary','canary'),(15,NULL,NULL,NULL,NULL),
                        (22,NULL,NULL,NULL,NULL),(1,NULL,NULL,NULL,NULL),(0,NULL,NULL,NULL,NULL);
                INSERT INTO {$p}nexus_customer_spend(spend_member_id,spend_amount,spend_currency)
                    VALUES (12,'12.3400','GBP'),(12,'-0.25000001','usd'),(15,'1e2','USD'),(15,'1','?');
                INSERT INTO {$p}nexus_invoices(i_id,i_member,i_status,i_currency,i_total,i_date,i_paid,i_items,
                    i_discount,i_guest_data,i_billaddress,i_renewal_ids,i_title)
                    VALUES (55,12,'paid','GBP','12.3400',1510000000,1510000010,
                        '[{"app":"nexus","type":"package","id":18,"price":{"amount":"6.1700","currency":"GBP"},"quantity":2,"extra":"canary"},
                          {"app":"nexus","type":"subscription","id":18},{"app":"nexus","type":"package","id":19},
                          {"app":"nexus","type":"package","id":18,"renewal":true},
                          {"app":"nexus","type":"product","itemID":18,"cost":6.1700,"quantity":1,"renew_units":"m","renew_cost":"0.00","renew_term":0,"subscription":false},
                          {"app":"nexus","type":"package","itemID":18,"cost":4,"quantity":1,"renew_cost":1.00,"renew_term":1},
                          {"app":"nexus","type":"package","itemID":18,"cost":2,"quantity":1,"subscription":true}]',
                        '0.0000','canary','canary',NULL,'canary'),
                        (56,12,'paid','USD','999999999999999.12345678',1510001000,1510001001,'a:1:canary',NULL,NULL,NULL,'[]',NULL),
                        (57,12,'paid','EUR','2',1510002000,1510002001,'[{"type":"renewal","id":42}]',NULL,NULL,NULL,'[42]',NULL),
                        (58,15,'pend','GBP','5',1510000000,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
                        (59,15,'canc','GBP','5',1510000000,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
                        (60,15,'expd','GBP','5',1510000000,NULL,NULL,NULL,NULL,NULL,NULL,NULL);
                INSERT INTO {$p}nexus_transactions(t_id,t_member,t_invoice,t_status,t_amount,t_currency,t_date,
                    t_partial_refund,t_credit,t_gw_id,t_extra,t_auth,t_ip,t_billing_agreement)
                    VALUES (90,12,55,'okay','12.3400','GBP',1510000010,NULL,'0','canary','canary','canary','canary',13),
                        (91,12,56,'rfnd','10','USD',1510000040,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
                        (92,15,55,'prfd','11','GBP',1510000050,'1.1250',NULL,NULL,NULL,NULL,NULL,NULL),
                        (93,12,55,'hold','1','GBP',0,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
                        (94,12,55,'fail','1','GBP',0,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
                        (95,12,55,'revw','1','GBP',0,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
                        (96,12,55,'pend','1','GBP',0,NULL,NULL,NULL,NULL,NULL,NULL,NULL),
                        (97,12,55,'canary','1','GBP',0,NULL,NULL,NULL,NULL,NULL,NULL,NULL);
                INSERT INTO {$p}nexus_purchases(ps_id,ps_item_id,ps_type,ps_app,ps_member,ps_original_invoice,ps_start,
                    ps_expire,ps_active,ps_renewals,ps_renewal_price,ps_billing_agreement,ps_extra)
                    VALUES (31,18,'package','nexus',12,55,1510000010,1610000010,1,0,'0.0000',NULL,'canary'),
                        (32,18,'package','nexus',12,55,1,0,1,1,'1',9,'canary'),
                        (33,19,'package','nexus',12,55,1,0,1,0,NULL,NULL,'canary'),
                        (34,18,'subscription','nexus',12,55,1,0,1,0,NULL,NULL,'canary'),
                        (35,18,'package','nexus',12,55,1,0,1,0,NULL,9,'canary');
                INSERT INTO {$p}nexus_donate_goals(d_id,d_goal,d_currency,d_name) VALUES (3,'1000','GBP','canary');
                INSERT INTO {$p}nexus_donate_logs(dl_id,dl_member,dl_invoice,dl_goal,dl_anon,dl_date,dl_amount)
                    VALUES (2,12,55,3,0,1510000010,'10'),(3,12,55,3,1,1510000010,'2.34');
                INSERT INTO {$p}nexus_subscriptions(s_id,s_member,s_gateway_key) VALUES (4,12,'canary');
                INSERT INTO {$p}nexus_billing_agreements(ba_id,ba_member,ba_gw_id) VALUES (9,12,'canary');
                INSERT INTO {$p}nexus_member_subscription_packages(sp_id,sp_renew_options) VALUES (2,'canary');
                INSERT INTO {$p}nexus_member_subscriptions(sub_id,sub_member_id,sub_package_id) VALUES (3,12,2);
                INSERT INTO {$p}nexus_paymethods(m_id,m_gateway,m_settings) VALUES (1,'Stripe','canary');
                INSERT INTO {$p}nexus_customer_cards(card_id,card_data) VALUES (9,'canary');
                INSERT INTO {$p}nexus_licensekeys(lkey_key,lkey_member) VALUES ('canary',12);
                SQL;
            $file="$site/source$version.sql".($p?'.gz':'');
            file_put_contents($file,$p?gzencode($sql):$sql);
            $target="$site/snapshot$version";
            (new Backup())->convert((string)$version,$file,$target,$p);
            $db=connect(true,"$site/$version.sqlite");
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1,'email'=>'owner@example.test']);
            (new Migrator())->run($target,false);
            check(setting('mysql_import_digest')===hash('sha256',$sql) && setting('mysql_import_prefix')===$p,
                'core conversion binds logical backup bytes and table prefix');
            $args=[(string)$version,$file,$p];
            $history=[...$args,'--history'];
            $apply=[...$history,'--apply'];
            $before=value('SELECT count(*) FROM audit');
            $preview=commerceImportCommand($history);
            check($preview['status']==='preview only' && $preview['products']===1 &&
                $preview['excludedSubscriptionProducts']===2 && $preview['excludedSensitiveTables']===7,
                'subscription products and sensitive tables skipped');
            check($preview['history']===['customer'=>4,'spend'=>2,'invoice'=>3,'transaction'=>3,'purchase'=>1,
                'goal'=>1,'donation'=>2,'item'=>2],'only supported historical records retained');
            check($preview['excludedUnsettled']===8 && $preview['excludedRecurringPurchases']===3 &&
                $preview['excludedProductLinks']===2 && $preview['unreadableItemLists']===1 &&
                $preview['excludedRenewalDetails']===1 && $preview['invalidAmounts']===1 &&
                $preview['incompleteTotals']===2 && $preview['unlinkedInvoices']===1,'exclusion counts are explicit');
            check($preview['donationGoals']===1 && !value('SELECT COUNT(*) FROM donation_goals') &&
                !value('SELECT COUNT(*) FROM commerce_history') && !value('SELECT COUNT(*) FROM shop_products') &&
                value('SELECT count(*) FROM audit')===$before && !setting('commerce_history_digest'),'preview leaves no trace');
            $other="$site/changed.sql";
            file_put_contents($other,$sql."\n-- Different export\n");
            rejects(fn()=>commerceImportCommand([(string)$version,$other,$p,'--history','--apply']),'exact original');
            file_put_contents($other,$sql."INSERT INTO {$p}nexus_customers(member_id) VALUES(12);");
            rejects(fn()=>commerceImportCommand([(string)$version,$other,$p,'--history','--apply']),'Duplicate commerce history');
            putenv('CX_AUDIT_KEY=invalid');
            rejects(fn()=>commerceImportCommand($apply),'Audit key unavailable');
            putenv('CX_AUDIT_KEY');
            check(!value('SELECT COUNT(*) FROM donation_goals') && !value('SELECT COUNT(*) FROM commerce_history') && !value('SELECT COUNT(*) FROM shop_products'),
                'history, catalog and audit roll back together');
            if ($version===4) {
                commerceImportCommand([...$args,'--apply']);
                check(!value('SELECT COUNT(*) FROM commerce_history'),'catalog-only apply requires separate history opt in');
                query("UPDATE shop_products SET name='Local change' WHERE source_id=18");
                query("DELETE FROM settings WHERE name IN ('mysql_import_digest','mysql_import_prefix')");
            }
            $report=commerceImportCommand($apply);
            check($report['historyRecords']===18 && !str_contains(json_encode($report),'canary') &&
                !str_contains(json_encode($report),'@example.test'),'report discloses totals only');
            check(value('SELECT count(*) FROM shop_products')===1 &&
                value('SELECT name FROM shop_products')===($version===4?'Local change':'Book'),
                'archive add-on cannot overwrite a previous catalog');
            check(json_decode(value('SELECT source_prices FROM shop_products'),true)===['USD'=>925,'GBP'=>617] &&
                value("SELECT amount FROM commerce_history WHERE kind='item' AND part=5")==='6.1700',
                'inline JSON reference prices and itemID preserve decimals and skip unknown currencies and precision');
            rejects(fn()=>commerceImportCommand($apply),'already imported');
            $get=static fn(string $kind,int $source):?array=>one('SELECT * FROM commerce_history WHERE kind=? AND source_id=?',
                [$kind,$source]);
            check($get('customer',12)['member']===2 && $get('customer',15)['member']===null &&
                $get('customer',22)['member']===null && $get('customer',1)['member']===null,
                'source ID plus unique original and current email, no owner or duplicate match');
            check($get('invoice',56)['amount']==='999999999999999.12345678' &&
                $get('transaction',90)['invoice_id']===55 && $get('transaction',92)['refunded']==='1.1250' &&
                $get('transaction',92)['invoice_id']===null,'exact decimals, refunds and conflicting invoice owner');
            check($report['fullRefunds']===1 && $report['partialRefunds']===1 && $report['refundsNeedingReview']===0 &&
                $get('transaction',91)['refunded']==='10' && $report['invoiceMemberConflicts']===1 &&
                $report['recurringProductLinks']===2,'refund totals and categories for detached links');
            check($get('item',55)['quantity']===2 && $get('item',55)['amount']==='6.1700' &&
                $get('purchase',31)['product']===1 && $get('purchase',31)['member']===2 &&
                $get('purchase',31)['expires']===1610000010,'non-recurring item and purchase mappings');
            check($get('donation',2)['currency']==='GBP' && $get('donation',2)['member']===2 &&
                $get('donation',3)['member']===null && $get('donation',3)['invoice_id']===null &&
                $get('donation',3)['source_member']===null,'anonymous gift excludes both identity and invoice link');
            check((int)value("SELECT opening FROM donation_goals WHERE source_id=3 AND enabled=0")===1234 &&
                !value('SELECT COUNT(*) FROM donation_gifts'),'recorded and anonymous donations open a disabled goal without live transactions');
            $stored=json_encode([rows('SELECT * FROM commerce_history'),rows('SELECT * FROM audit'),rows('SELECT * FROM shop_products')]);
            check(!str_contains($stored,'canary') && !str_contains($stored,'@example.test'),
                'no raw invoice, personal, processor or subscription payload');
            foreach (['shop_orders','shop_items','shop_memberships','shop_payments','billing_plans','billing_customers',
                'billing_subscriptions','billing_invoices','billing_events'] as $table) {
                check(!value("SELECT COUNT(*) FROM $table"),'no live records in '.$table);
            }
            verifyDatabase();

            // This source has no products, invoices or purchases. Use the same
            // inventory and post-import callback as an automated full migration.
            $only="$site/goals$version.sql";
            $snapshot="$site/goals$version";
            file_put_contents($only,sqlFixture($version,$p).<<<SQL
                INSERT INTO {$p}nexus_donate_goals(d_id,d_goal,d_currency,d_name,d_goal_reached) VALUES
                    (11,'200.1200','GBP','nexus_donate_goal_11',0),(15,'50','USD','Community fund',1),
                    (17,'100','JPY','Unsupported',0),(18,'8.1234','EUR','Precision',0);
                INSERT INTO {$p}nexus_donate_logs(dl_id,dl_member,dl_invoice,dl_goal,dl_anon,dl_date,dl_amount,dl_currency) VALUES
                    (1,12,0,11,0,1510000010,'5.25',NULL),(2,12,432,11,1,1510000011,'1.50','GBP'),
                    (3,12,433,11,NULL,1510000012,'0.25','GBP'),(4,12,0,11,0,1510000013,'8.00','USD'),
                    (5,12,0,15,0,1510000014,'2.222','USD'),(6,12,0,15,0,1510000015,'-1.25','USD');
                INSERT INTO {$p}nexus_donate_logs(dl_id,dl_member,dl_invoice,dl_goal,dl_anon,dl_anonymous,dl_amount,dl_currency)
                    VALUES (7,12,431,11,0,1,'12.25','?');
                INSERT INTO {$p}core_sys_lang_words(lang_id,word_key,word_default,word_custom)
                    VALUES (1,'nexus_donate_goal_11','Default name','<b>Studio</b> fund');
                SQL);
            $inventory=(new Backup())->convert((string)$version,$only,$snapshot,$p);
            $db=connect(true,"$site/goals$version.sqlite");
            add('users',['name'=>'Owner','role'=>'admin','joined'=>1]);
            $extra=static fn()=>InvisionMigration::run($version,$only,$p,$inventory,[],null);
            $dry=(new Migrator())->run($snapshot,true,null,$extra);
            check(($dry['extras']['Commerce']['counts']['donationGoals']??0)===2 &&
                !value('SELECT COUNT(*) FROM donation_goals') && !value('SELECT COUNT(*) FROM commerce_history'),
                'automated donations-only rehearsal rolls back');
            $live=(new Migrator())->run($snapshot,false,null,$extra);
            check(($live['extras']['Commerce']['counts']['donationRecords']??0)===7 &&
                value('SELECT COUNT(*) FROM donation_goals')===2 && !value('SELECT COUNT(*) FROM shop_products') &&
                !value('SELECT COUNT(*) FROM donation_gifts'),'donations-only migration does not create catalog or payment records');
            $goal=one('SELECT * FROM donation_goals WHERE source_id=11');
            check($goal['title']==='Studio fund' && $goal['target']===20012 && $goal['opening']===700 &&
                $goal['currency']==='GBP' && !$goal['enabled'],'translated goal and matching same-currency gifts retained');
            check(value("SELECT title FROM donation_goals WHERE source_id=15 AND opening=0 AND enabled=0")==='Community fund',
                'plain goal title survives, negative and overprecise contributions stay private');
            check($get('donation',1)['member']===2 && $get('donation',3)['status']==='anonymous' &&
                $get('donation',3)['source_member']===null && $get('donation',3)['invoice_id']===null,
                'missing anonymity flag cannot disclose a contributor or its invoice');
            check($get('donation',7)['source_member']===null && $get('donation',7)['invoice_id']===null &&
                $get('donation',7)['currency']==='','conflicting anonymity and invalid currency fail closed');
        }
        // Also exercise the command through the actual CLI, with an unrelated
        // local account whose identifier and email both happen to match.
        $db=connect(true);
        add('users',['id'=>12,'name'=>'Local account','joined'=>1,'email'=>'reader@example.test']);
        child(['commerce-import','5',$file,'demo_','--history']);
        check(!value('SELECT count(*) FROM commerce_history'),'CLI preview leaves history empty');
        child(['commerce-import','5',$file,'demo_','--history','--apply']);
        check(value('SELECT count(*) FROM commerce_history')===18 && !value('SELECT count(member) FROM commerce_history'),
            'no account linking without an imported forum member mapping');
        $db=connect(true,"$site/prices.sqlite");
        $prices="$site/prices.sql";
        file_put_contents($prices,<<<'SQL'
            INSERT INTO nexus_packages(p_id,p_name,p_base_price) VALUES
                (1,'Nested','{"GBP":{"amount":"30","currency":"GBP"},"USD":{"amount":"40","currency":"USD"},"EUR":{"amount":"35","currency":"EUR"}}'),
                (2,'Mixed','{"GBP":{"amount":"30","currency":"USD"},"USD":{"amount":"40"},"EUR":{"amount":35.75,"currency":"EUR"}}'),
                (3,'Invalid','{"GBP":{"currency":"GBP"},"USD":{"amount":["40"],"currency":"USD"},"EUR":{"amount":"35.111","currency":"EUR"}}');
            SQL);
        $report=commerceImportCommand(['5',$prices,'--apply']);
        $pricesFor=static fn(int $id):array=>json_decode(value('SELECT source_prices FROM shop_products WHERE source_id=?',[$id]),true);
        check($report['withPriceReferences']===2 && $pricesFor(1)===['USD'=>4000,'GBP'=>3000,'EUR'=>3500],
            'nested currency amounts project exactly to minor units');
        check($pricesFor(2)===['EUR'=>3575] && !$pricesFor(3) && !value('SELECT COUNT(price) FROM shop_products'),
            'mislabeled, missing, malformed and over-precise nested amounts cannot supply prices');
        $db=connect(true,"$site/refunds.sqlite");
        $refunds="$site/refunds.sql";
        file_put_contents($refunds,<<<'SQL'
            INSERT INTO nexus_invoices(i_id,i_member,i_currency,i_total,i_status) VALUES
                (1,12,'GBP','30','paid'),(2,12,'GBP','30','pend'),(3,12,'GBP',NULL,'paid'),(4,12,'EUR','30','paid');
            INSERT INTO nexus_transactions(t_id,t_member,t_invoice,t_amount,t_currency,t_status,t_partial_refund) VALUES
                (1,12,1,'30.00','GBP','rfnd','5'),
                (2,12,2,'30','GBP','prfd','{"currency":"GBP","amount":"2.25"}'),
                (3,12,3,'30','GBP','prfd','{"currency":"EUR","amount":"1"}'),
                (4,12,99,'30','GBP','prfd','30.0000'),
                (5,12,4,'30','GBP','prfd','0.10'),
                (6,13,1,'999999999999999.12345678','GBP','prfd','999999999999999.12345677');
            SQL);
        $report=commerceImportCommand(['5',$refunds,'--history','--apply']);
        check($report['fullRefunds']===1 && $report['partialRefunds']===5 && $report['refundsNeedingReview']===2 &&
            $get('transaction',1)['refunded']==='30.00' && $get('transaction',2)['refunded']==='2.25' &&
            $get('transaction',3)['refunded']===null && $get('transaction',4)['refunded']===null &&
            $get('transaction',6)['refunded']==='999999999999999.12345677','refund status, currency and exact amount validation');
        check($report['unlinkedInvoices']===5 && $report['unsettledInvoiceLinks']===1 && $report['incompleteInvoiceLinks']===1 &&
            $report['missingInvoiceLinks']===1 && $report['invoiceMemberConflicts']===1 && $report['invoiceCurrencyConflicts']===1 &&
            value("SELECT COUNT(invoice_id) FROM commerce_history WHERE kind='transaction'")===1,
            'every lost invoice link has a diagnostic category');
        echo "Private commerce migration, identity binding, exclusions and settlement history passed.\n";
    } finally {
        $db=$prior;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    commerceImportTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
