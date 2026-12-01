<?php
declare(strict_types=1);
// LAB ONLY. No production boot, no mock fallback, no exception details in HTTP.
ini_set('display_errors','0');
require_once __DIR__.'/../src/Bootstrap.php';
try { \SoknaEvents\Bootstrap::run((string)getenv('SOKNA_HTTP_PDO_CONFIG'),__DIR__); }
catch(Throwable) { http_response_code(503);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');echo '{"error":"unavailable"}'; }
