<?php
declare(strict_types=1);
// Fresh, disposable, dedicated GitHub CI only; never run on an installed system.
$dsn=getenv('SOKNA_PDO_DSN');if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci$/D',$dsn))throw new RuntimeException('disposable stage CI only');
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);if($p->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_ci')throw new RuntimeException('wrong database');
$p->beginTransaction();$p->exec('SET LOCAL ROLE events_owner; SET LOCAL search_path=events_core,pg_catalog');$p->exec((string)file_get_contents(__DIR__.'/../../candidate/031_visual_snapshots.sql'));$p->exec('SET LOCAL search_path=events_core,pg_catalog');
// Add only report permission and event scope to the synthetic viewer used by earlier brand QA.
$p->exec("INSERT INTO user_roles SELECT '77777777-7777-4777-8777-777777777777',id FROM roles WHERE name='stage-report-reader'");
$p->exec("INSERT INTO event_access SELECT '77777777-7777-4777-8777-777777777777',event_id FROM event_public_content WHERE slug='qa-private-stage'");$p->commit();
