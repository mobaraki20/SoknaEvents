<?php
declare(strict_types=1);
// Disposable test database only. Never apply on a target host.
$dsn=getenv('SOKNA_PDO_DSN');if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci$/D',$dsn))throw new RuntimeException('disposable stage CI only');
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);if($p->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_ci')throw new RuntimeException('wrong database');
$p->beginTransaction();$p->exec('SET LOCAL ROLE events_owner; SET LOCAL search_path=events_core,pg_catalog');$p->exec((string)file_get_contents(__DIR__.'/../../candidate/032_staff_lifecycle.sql'));$p->exec('SET LOCAL search_path=events_core,pg_catalog');
// Advance only the synthetic manager's already-tested reauth window; no runtime reset mechanism.
$p->exec("UPDATE iam_reauth_window SET opened_at=clock_timestamp()-interval '6 minutes' WHERE actor=(SELECT id FROM users WHERE username='qa-staff')");$p->commit();
