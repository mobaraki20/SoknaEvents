<?php
declare(strict_types=1);
// Read-only CLI capability assessment. Not a web endpoint, installer or deployment authorization.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
function directory(string $path):?string {
 if($path===''||$path[0]!=='/'||str_contains($path,"\0"))return null;
 $resolved=realpath($path);
 if($resolved===false||$resolved!==rtrim($path,'/')||!is_dir($resolved)||is_link($path))return null;
 return $resolved;
}
function overlaps(string $a,string $b):bool{return $a===$b||str_starts_with($a,$b.'/')||str_starts_with($b,$a.'/');}
function assess(string $public,string $persistent):array {
 $checks=[];$add=function(string $id,bool $ok,string $scope)use(&$checks){$checks[]=['id'=>$id,'passed'=>$ok,'scope'=>$scope];};
 $add('php_version',PHP_VERSION_ID>=80300&&PHP_VERSION_ID<90000,'candidate PHP 8.3+; supported host version still to be confirmed');
 $add('php_64bit',PHP_INT_SIZE===8,'integer range');
 foreach(['pdo','pdo_pgsql','sodium','session','fileinfo','gd','mbstring','intl','openssl','curl','zip'] as $ext)$add('extension_'.$ext,extension_loaded($ext),'local PHP CLI extension');
 $add('pgsql_driver',class_exists(PDO::class)&&in_array('pgsql',PDO::getAvailableDrivers(),true),'PDO driver only; no connection attempted');
 $add('argon2id',in_array('argon2id',password_algos(),true),'password hashing capability');
 $doc=directory($public);$private=directory($persistent);
 $add('document_root',$doc!==null&&basename($doc)==='public','canonical public-only root directory');
 $add('private_root',$private!==null&&$private!=='/'&&is_readable($private)&&((fileperms($private)&0077)===0),'canonical private storage directory inaccessible to group/other');
 $add('root_separation',$doc!==null&&$private!==null&&!overlaps($doc,$private),'public and persistent roots must be disjoint');
 $add('public_not_writable',$doc!==null&&!is_writable($doc),'evaluate using intended PHP service account, not privileged shell');
 $add('private_writable',$private!==null&&is_writable($private),'intended PHP service account');
 return ['scope'=>'read-only CLI capability assessment; no database, network, PHP-FPM, TLS or deployment test','php_version'=>PHP_VERSION,'checks'=>$checks,'cli_checks_pass'=>!in_array(false,array_column($checks,'passed'),true),'deployment_ready'=>false,'unverified'=>['actual web SAPI and virtual host isolation','HTTPS and private access boundary','independent PostgreSQL database and grants','persistent session/media permissions in web process','backup/restore, updater, operational security, production acceptance']];
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
 if($argc!==3){fwrite(STDERR,"Usage: php host_preflight.php /absolute/release/public /absolute/private-storage\n");exit(2);}
 $out=assess($argv[1],$argv[2]);echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";exit($out['cli_checks_pass']?0:1);
}
