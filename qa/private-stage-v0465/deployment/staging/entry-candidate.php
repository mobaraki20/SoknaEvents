<?php
declare(strict_types=1);
// UNQUALIFIED CANDIDATE. Kept outside public; never copy over public/index.php.
// A separately reviewed private virtual host must route ALL requests here and authenticate first.
ini_set('display_errors','0');
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow, noarchive');header('Strict-Transport-Security: max-age=86400');header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'");
require_once __DIR__.'/PrivateStage.php';
try{\SoknaEvents\PrivateStage::run((string)getenv('SOKNA_STAGING_CONFIG'),__DIR__.'/../../public');}
catch(Throwable){http_response_code(503);header('Content-Type: application/json; charset=utf-8');echo '{"error":"unavailable"}';}
