<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store');
try{sokna_route();$root=sokna_root();if(defined('SOKNA_CONTROL_V2'))$lock=sokna_runtime_lock($root,false);$i=sokna_load($root);header('Location: '.($i->installed()?sokna_ui_path('events.html',$root):'install.php'),true,303);}
catch(Throwable){http_response_code(503);header('Content-Type: text/plain; charset=utf-8');echo 'Installation configuration is unavailable.';}
