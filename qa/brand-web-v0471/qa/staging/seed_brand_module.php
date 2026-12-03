<?php
declare(strict_types=1);
// Apply independent brand candidates only after unchanged combined regression in disposable CI.
$dsn=getenv('SOKNA_PDO_DSN');if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci$/D',$dsn))throw new RuntimeException('disposable stage CI only');
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($p->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_ci')throw new RuntimeException('wrong database');
$p->beginTransaction();$p->exec('SET LOCAL ROLE events_owner; SET LOCAL search_path=events_core,pg_catalog');
foreach(['029_brand_text.sql','030_brand_appearance.sql'] as $name)$p->exec((string)file_get_contents(__DIR__.'/../../candidate/'.$name));
$p->exec('SET LOCAL search_path=events_core,pg_catalog');
$p->exec("INSERT INTO role_permissions(role_id,permission) VALUES('44444444-4444-4444-8444-444444444444','brand.manage')");
// Add a distinct viewer only AFTER the unchanged IAM directory count test.
$role='66666666-6666-4666-8666-666666666666';$viewer='77777777-7777-4777-8777-777777777777';
$s=$p->prepare('INSERT INTO roles VALUES(?,?)');$s->execute([$role,'qa-brand-viewer']);
$s=$p->prepare("INSERT INTO users VALUES(?,'installation','qa-brand-viewer',?,1,now())");$s->execute([$viewer,password_hash('disposable-viewer-only',PASSWORD_ARGON2ID)]);
$s=$p->prepare('INSERT INTO user_roles VALUES(?,?)');$s->execute([$viewer,$role]);$p->commit();
