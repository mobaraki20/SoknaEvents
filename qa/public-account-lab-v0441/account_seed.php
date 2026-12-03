<?php
declare(strict_types=1);
// Disposable cumulative fixture, never a production installer.
require __DIR__.'/test_registration_pdo.php';
foreach(glob(__DIR__.'/0[012][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
$admin->exec('RESET ROLE');
$admin->exec("CREATE ROLE events_account_qa LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD 'disposable-account-only'");
$admin->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
$admin->exec('GRANT USAGE ON SCHEMA events_core TO events_account_qa; GRANT EXECUTE ON FUNCTION otp_lab_issue(uuid,text,text,text,text),account_lab_login(uuid,text,text,text,text),account_lab_session(text,text),account_lab_logout(text,text) TO events_account_qa');
