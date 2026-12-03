<?php
declare(strict_types=1);
// Fresh GitHub service database only. Never run this fixture against a host installation.
$dsn=getenv('SOKNA_PDO_DSN');
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci$/D',$dsn))throw new RuntimeException('disposable stage CI only');
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($p->query("SELECT current_database()")->fetchColumn()!=='sokna_events_stage_ci')throw new RuntimeException('wrong database');
$p->exec("CREATE ROLE events_owner NOLOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS; CREATE ROLE events_runtime LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD 'disposable-runtime-only'; CREATE SCHEMA events_core AUTHORIZATION events_owner");
$p->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
$files=glob(__DIR__.'/../../migrations/*.sql');
if(count($files)!==19)throw new RuntimeException('baseline only');
foreach($files as $i=>$f){if(!str_starts_with(basename($f),sprintf('%03d_',$i+1)))throw new RuntimeException('unexpected migration');$p->exec(file_get_contents($f));}
function q($p,$sql,$args=[]){$s=$p->prepare($sql);$s->execute($args);}
$a='11111111-1111-4111-8111-111111111111';$r='44444444-4444-4444-8444-444444444444';$b='55555555-5555-4555-8555-555555555555';
$p->exec("INSERT INTO organizations(id,name,timezone) VALUES('installation','QA','Asia/Tehran')");
q($p,"INSERT INTO users VALUES(?,'installation','qa-staff',?,1,now())",[$a,password_hash('disposable-staff-only',PASSWORD_ARGON2ID)]);
q($p,"INSERT INTO roles VALUES(?,'qa-role')",[$r]);
foreach(['reservations.write','reservations.confirm','payments.manual','admission.confirm:event','events.manage','tickets.distribute','reports.read','reports.finance'] as $perm)q($p,'INSERT INTO role_permissions VALUES(?,?)',[$r,$perm]);
q($p,'INSERT INTO user_roles VALUES(?,?)',[$a,$r]);
q($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',1,'QA','QA','{}',now())",[$b]);
q($p,"UPDATE organizations SET active_brand_profile_id=? WHERE id='installation'",[$b]);
// Explicit grant solely in this isolated synthetic acceptance fixture.
$p->exec((string)file_get_contents(__DIR__.'/../../candidate/026_staff_admin.sql'));
$p->exec((string)file_get_contents(__DIR__.'/../../candidate/027_staff_admin_reauth.sql'));
q($p,'INSERT INTO role_permissions VALUES(?,?)',[$r,'iam.manage']);
$p->exec((string)file_get_contents(__DIR__.'/../../candidate/028_event_tariffs.sql'));
