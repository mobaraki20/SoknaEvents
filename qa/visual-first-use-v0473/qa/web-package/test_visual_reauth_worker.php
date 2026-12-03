<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_visual_install_ci$/D',(string)getenv('SOKNA_PDO_DSN'))||$argc!==3)exit(2);
require_once __DIR__.'/../../deployment/staging/PrivateStage.php';require_once __DIR__.'/../../src/StaffAdminHttp.php';
try{$c=\SoknaEvents\PrivateStage::config($argv[1],realpath(__DIR__.'/../../public'));if($c['dsn']!==getenv('SOKNA_PDO_DSN'))exit(2);$p=\SoknaEvents\Bootstrap::connect($c);echo "READY\n";flush();if(trim((string)fgets(STDIN))!=='GO')exit(2);echo (new \SoknaEvents\PgStaffAdminReauthSlots($p))->take($argv[2])?"YES\n":"NO\n";}catch(Throwable){exit(1);}
