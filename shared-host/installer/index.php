<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store');
try{sokna_route();$i=sokna_load(sokna_root());header('Location: '.($i->installed()?'events.html':'install.php'),true,303);}
catch(Throwable){http_response_code(503);header('Content-Type: text/plain; charset=utf-8');echo 'Installation configuration is unavailable.';}
