<?php
declare(strict_types=1);
// Pure configuration classifier checks. Real Apache/TLS and package lifecycle are separate QA.
function su_fail(string $code):never{throw new RuntimeException($code);}
// host-policy.php is a factory fragment without a PHP opening tag.
$source=file_get_contents(__DIR__.'/zip/host-policy.php');if(!is_string($source))throw new RuntimeException('missing policy');
$path=tempnam(sys_get_temp_dir(),'sokna-policy-');try{file_put_contents($path,"<?php\n".$source);require $path;}finally{unlink($path);}
$fixtures=[
 'cpanel-ea'=>[true,"<IfModule mime_module>\n AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n<IfModule php_module>\nphp_flag display_errors Off\nphp_value max_execution_time 60\nphp_value memory_limit 128M\nphp_flag allow_url_fopen On\nphp_value session.save_path \"/var/cpanel/php/sessions/ea-php83\"\n</IfModule>\n"],
 'cloudlinux-lsapi'=>[true,"<IfModule lsapi_module>\nphp_value post_max_size 64M\nphp_value upload_max_filesize 32M\nphp_value max_file_uploads 20\n</IfModule>\n<IfModule mime_module>\nAddHandler application/x-httpd-alt-php83___lsphp .php .phtml\n</IfModule>"],
 'directadmin-fpm'=>[true,"<IfModule proxy_fcgi_module>\n<FilesMatch \"\\.php$\">\nSetHandler \"proxy:unix:/usr/local/php83/sockets/fixture.sock|fcgi://localhost\"\n</FilesMatch>\n</IfModule>"],
 'directadmin-lsapi'=>[true,"<IfModule mime_module>\n <FilesMatch \"\\.php$\">\n AddHandler application/x-httpd-php83 .php\n </FilesMatch>\n</IfModule>"],
 'ssl'=>[true,"RewriteEngine On\nRewriteCond %{HTTPS} off\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n"],
 'ssl-acme-before'=>[true,"RewriteEngine On\nRewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/[0-9a-zA-Z_-]+$\nRewriteCond %{HTTPS} !=on\nRewriteRule ^(.*)$ https://%{HTTP_HOST}/\$1 [R=301,L]\n"],
 'ssl-acme-after'=>[true,"RewriteEngine On\nRewriteCond %{HTTPS} ^off$ [NC]\nRewriteCond %{REQUEST_URI} !^/\\.well-known/pki-validation/\nRewriteCond %{REQUEST_URI} !^/\\.well-known/cpanel-dcv/\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,END]\n"],
 'acme-noop'=>[true,"RewriteEngine On\nRewriteRule ^\\.well-known/acme-challenge/ - [L]\n"],
 'quoted-and-continuation'=>[true,"<IfModule mod_mime.c>\r\nAddHandler \"application/x-httpd-ea-php83\" .php \\\r\n .phtml\r\n</IfModule>\r\n"],
 'index-options'=>[true,"DirectoryIndex index.html index.php\nOptions -Indexes -MultiViews +SymLinksIfOwnerMatch\nRewriteBase /Events/\n"],
 'charset-headers'=>[true,"AddDefaultCharset ISO-8859-1\nAddCharset UTF-8 .txt .html\nHeader always set X-Content-Type-Options nosniff\nHeader set X-Frame-Options SAMEORIGIN\nHeader always set Strict-Transport-Security \"max-age=31536000; includeSubDomains\"\n"],
 'protect-files'=>[true,"<FilesMatch \"^\\.\">\n Require all denied\n</FilesMatch>\n<Files \"php.ini\">\n Require all denied\n</Files>\n"],
 'automatic-empty'=>[true,"php_value auto_prepend_file none\nphp_value auto_append_file \"\"\n"],
 'benign-wrapper-unknown-module'=>[true,"<IfModule hosting_example_module>\nphp_value memory_limit 128M\n</IfModule>"],
 'existing-site-router'=>[false,"RewriteEngine On\nRewriteRule ^(.*)$ /other.php [L]\n"],
 'unconditional-redirect'=>[false,"RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n"],
 'or-ssl'=>[false,"RewriteCond %{HTTPS} off [OR]\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n"],
 'remote-redirect'=>[false,"RewriteCond %{HTTPS} off\nRewriteRule ^ https://unrelated.invalid/ [R=301,L]\n"],
 'remote-proxy'=>[false,"<FilesMatch \"\\.php$\">\nSetHandler proxy:fcgi://unrelated.invalid:9000\n</FilesMatch>"],
 'wide-handler'=>[false,"SetHandler application/x-httpd-php83\n"],
 'wrong-extension'=>[false,"AddHandler application/x-httpd-php83 .jpg\n"],
 'auto-execution'=>[false,"php_value auto_prepend_file /tmp/app.php\n"],
 'php-cookie-override'=>[false,"php_flag session.cookie_secure Off\n"],
 'unsafe-file-grant'=>[false,"<FilesMatch \"^\\.\">\nRequire all granted\n</FilesMatch>"],
 'unknown-module-with-conflict'=>[false,"<IfModule hosting_example_module>\nRewriteRule ^.*$ /other.php [L]\n</IfModule>"],
 'unknown-directive'=>[false,"CustomHostingDirective /secret/path\n"],
 'incomplete-condition'=>[false,"RewriteCond %{HTTPS} off\nphp_value memory_limit 128M\n"],
 'wrong-base'=>[false,"RewriteBase /Other/\n"],
 'unbalanced-section'=>[false,"<IfModule mod_mime.c>\nAddHandler application/x-httpd-ea-php83 .php\n</FilesMatch>"],
 'unclosed-quote'=>[false,"php_value session.save_path \"/tmp\n"],
 'header-session'=>[false,"Header set Set-Cookie \"test=1\"\n"],
 'directory-listing'=>[false,"Options +Indexes\n"],
 'php-scope-rewrite'=>[false,"<FilesMatch \"\\.php$\">\nRewriteEngine On\n</FilesMatch>"],
 'bad-challenge-scope'=>[false,"RewriteRule ^.*$ - [L]\n"],
 'invalid-capture'=>[false,"RewriteCond %{HTTPS} off\nRewriteRule ^ https://%{HTTP_HOST}/\$1 [R=301,L]\n"],
 'ssl-with-pending-block'=>[false,"RewriteCond %{HTTPS} off\n<IfModule rewrite_module>\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]\n</IfModule>"],
];
$passed=0;foreach($fixtures as $name=>[$expected,$raw]){
 unset($GLOBALS['sz_blocker']);$actual=true;
 try{sz_ht_safe($raw,'/Events');}catch(RuntimeException $e){if(!in_array($e->getMessage(),['host_settings_conflict','host_settings_unverified'],true))throw $e;$actual=false;}
 if($actual!==$expected)throw new RuntimeException('unexpected result '.$name.' '.json_encode($GLOBALS['sz_blocker']??[],JSON_UNESCAPED_UNICODE));
 if(!$actual&&str_contains($GLOBALS['sz_blocker']['reason']??'','/secret/path'))throw new RuntimeException('secret configuration value leaked');
 echo 'PASS '.$name."\n";++$passed;
}
foreach([[true,"max_execution_time=60\nauto_prepend_file = none ; disabled\nauto_append_file = \"\"\n"],[false,"auto_prepend_file = \"/private/code.php\"\n"],[false,"auto_append_file = '/private/code.php'\n"],[false,"auto_append_file = \"none; /private/code.php\"\n"]] as [$expected,$raw]){
 $actual=true;try{sz_ini_safe('.user.ini',$raw);}catch(RuntimeException $e){if(!in_array($e->getMessage(),['host_settings_conflict','host_settings_unverified'],true))throw $e;$actual=false;}if($actual!==$expected)throw new RuntimeException('unexpected INI result');++$passed;
}
$raw="<IfModule !rewrite_module>\nCustomDirective /private/opaque\n<IfModule other_module>\nRewriteRule ^.*$ /other.php [L]\n</IfModule>\n</IfModule>\n";
sz_ht_safe($raw,'/Events',['mod_rewrite']);++$passed;
try{sz_ht_safe($raw,'/Events',[]);throw new LogicException('unknown module state must not pass');}catch(RuntimeException $e){if($e->getMessage()!=='host_settings_unverified')throw $e;}++$passed;
try{sz_ht_safe("CustomHostingDirective /secret/path\n",'/Events',[]);throw new LogicException('unknown active directive must not pass');}catch(RuntimeException $e){if($e->getMessage()!=='host_settings_unverified'||str_contains($GLOBALS['sz_blocker']['reason'],'/secret/path'))throw $e;}++$passed;
try{sz_ht_safe("# BEGIN SOKNA EVENTS MANAGED ROUTING\n",'/Events',[]);throw new LogicException('existing managed block must not pass');}catch(RuntimeException $e){if($e->getMessage()!=='host_settings_conflict')throw $e;}++$passed;
echo "HOST_POLICY $passed/$passed PASS\n";
