#!/usr/bin/env python3
"""Factory's alternate transport: split an already verified signed universal wrapper.
Inner payload bytes and accepted database/install/update/recovery engines do not change.
The owner key stays offline. Public CI may use only its own disposable key.
"""
import base64, hashlib, json, os, re, subprocess, sys, zipfile
from pathlib import Path
wrapper,keys,source,out,inventory=map(Path,sys.argv[1:]);ins=source/'shared-host/installer';assets=source/'shared-host/product-ui';zdir=ins/'zip'
sha=lambda b:hashlib.sha256(b).hexdigest();b64=lambda b:base64.b64encode(b).decode()
standalone=os.environ.get('SOKNA_INSTALLER_FORMAT')=='standalone-v3'
INSTALLER_VERSION='3.3.0' if standalone else '2.1.0'
format_name='sokna-setup-zip-v3' if standalone else 'sokna-setup-zip-v2'
if standalone:
 template=(ins/'universal.php').read_text();raw=template;inner=wrapper.read_bytes()
 with zipfile.ZipFile(keys) as key:
  secret=key.read('OFFLINE-ONLY/ed25519-secret.key');recovery=key.read('update-recovery-key.txt')
 assert len(secret)==64 and re.fullmatch(rb'[a-f0-9]{64}',recovery)
 values={'PUBLIC_KEY':b64(secret[32:]),'ARCHIVE_SHA':sha(inner)}
 token=None;payload=inner
else:
 raw=wrapper.read_text();template=(ins/'universal.php').read_text();values={k:re.search(r"const SU_"+k+r"='([^']+)';",raw)[1] for k in ('PUBLIC_KEY','ARCHIVE_SHA','TOKEN_HASH','NONCE','SIGNATURE','CIPHERTEXT')}
 reconstructed=template
 for k,v in values.items():
  assert reconstructed.count('@'+k+'@')==1;reconstructed=reconstructed.replace('@'+k+'@',v)
 # The sole historical variant is the previously accepted 8.2 wrapper, byte-exact.
 legacy=reconstructed.replace('PHP_VERSION_ID>=80300','PHP_VERSION_ID>=80200').replace('PHP 8.3+ (64-bit)','PHP 8.2+ (64-bit)').replace('حداقل رسمی PHP 8.3 است؛ PHP 8.4 یا نسخه جدیدترِ تحت پشتیبانی توصیه می\u200cشود.','برای بهره\u200cبرداری PHP 8.4 یا نسخه جدیدترِ تحت پشتیبانی توصیه می\u200cشود؛ پشتیبانی رسمی PHP 8.2 در ۳۱ دسامبر ۲۰۲۶ پایان می\u200cیابد.')
 assert raw in (reconstructed,legacy),'accepted wrapper does not match exact transport template'
 with zipfile.ZipFile(keys) as key:
  secret=key.read('OFFLINE-ONLY/ed25519-secret.key');token=key.read('install-token.txt');recovery=key.read('update-recovery-key.txt')
 assert sha(token)==values['TOKEN_HASH']
 # Verify inner signature and authenticated archive before generating anything. No credential in argv/logs.
 payload=base64.b64decode(values['CIPHERTEXT'],validate=True)
 php=r'''$v=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);$s=base64_decode($v['secret'],true);$pk=base64_decode($v['PUBLIC_KEY'],true);if(!hash_equals($pk,sodium_crypto_sign_publickey_from_secretkey($s)))exit(4);$n=base64_decode($v['NONCE'],true);$c=base64_decode($v['CIPHERTEXT'],true);if(!sodium_crypto_sign_verify_detached(base64_decode($v['SIGNATURE'],true),"sokna-universal-v1\0".$v['ARCHIVE_SHA']."\0".$v['TOKEN_HASH']."\0".$n.$c,$pk))exit(5);$k=hash('sha256',"sokna-universal-encryption-v1\0".$v['token'],true);$z=sodium_crypto_secretbox_open($c,$n,$k);if(!is_string($z)||hash('sha256',$z)!==$v['ARCHIVE_SHA'])exit(6);echo $z;sodium_memzero($k);sodium_memzero($s);'''
 inner=subprocess.run(['php','-r',php],input=json.dumps(values|{'secret':b64(secret),'token':token.decode()}).encode(),capture_output=True,check=True).stdout
import io
with zipfile.ZipFile(io.BytesIO(inner)) as z:
 m=json.loads(z.read('MANIFEST.json'));assert z.testzip() is None and (m['schema_profile']=='allocation-v5' or standalone and m['schema_profile'] in ('allocation-media-v6','allocation-crm-v7')) and m['control_profile'] in ('versioned-v2','versioned-v3')
 v3=m['control_profile']=='versioned-v3'
 if v3:
  assert standalone and m['schema_profile']=='allocation-crm-v7' and m['factory_profile'] in ('disposable-ci-v1','disposable-local-v3-v1','owner-private-test-v1') and json.loads(z.read('private/control-state.json'))['format']==3 and json.loads(z.read('private/control-baseline.json'))['format']==3
  assert z.read('private/control/ControlAnchor.php')==(source/'shared-host/update/ControlAnchorV3.php').read_bytes()
  assert b"define('SOKNA_CONTROL_V3',true)" in z.read('web/bootstrap.php')
 assert set(z.namelist())==set(m['files'])|{'MANIFEST.json'}|{x+'/' for x in m['directories']}
 assert all(len(z.read(n))==v['bytes'] and sha(z.read(n))==v['sha256'] for n,v in m['files'].items())
 assert z.read('private/release-trust.pub').decode()==values['PUBLIC_KEY'] and json.loads(z.read('private/update-recovery.json'))['sha256']==sha(recovery)
 if standalone:assert 'private/install-token.json' not in m['files'] and 'private/first-use-claim.json' not in m['files'] and 'private/routing-mode.json' not in m['files']
 else:assert json.loads(z.read('private/install-token.json'))['sha256']==sha(token)
 # Keep credentials and their verifier files out of the public inventory. All other file paths, sizes and digests can be inspected.
 inner_inventory=[{'path':n,'bytes':v['bytes'],'sha256':v['sha256'] if n not in ('private/install-token.json','private/update-recovery.json') else 'withheld: credential verifier'} for n,v in sorted(m['files'].items())]
 if standalone:probe_ht=b'# Legacy installation paths; not used by the direct PHP installer.\n'
 else:
  probe_ht=z.read('web/.htaccess').replace(b'DirectoryIndex index.php\n',b'DirectoryIndex disabled\nDirectoryIndex index.php\n');probe_ht+=b'\n<FilesMatch "^(?:php\\.ini|user\\.ini|sokna-install\\.php)$">\n Require all denied\n</FilesMatch>\n'
  # Server-side module-state probes, no client headers or dynamic host config files.
  catalog=re.search(r"function sz_probe_catalog\(\):array\{return (\[[^\n]+\]);\}",(zdir/'host-policy.php').read_text())[1]
  import ast
  modules=ast.literal_eval(catalog);assert len(modules)==len(set(modules)) and all(re.fullmatch(r'[A-Za-z0-9_.]+',x) for x in modules)
  probe_ht+=b'\n<IfModule env_module>\n'
  for i,name in enumerate(modules):
   key=f'SOKNA_INSTALL_MODULE_{i:02d}'
   probe_ht+=(f'<IfModule {name}>\n SetEnv {key} 2\n</IfModule>\n<IfModule !{name}>\n SetEnv {key} 1\n</IfModule>\n').encode()
  probe_ht+=b'</IfModule>\n'
 rescue_session_abi=v3 and b'RESCUE_SESSION_ABI=1' in z.read('private/control/Dispatch.php');identity=z.read('private/core/Installer.php').decode();versions=re.findall(r"^ public const PRODUCT_VERSION='([0-9]+\.[0-9]+\.[0-9]+)';$",identity,re.M);builds=re.findall(r"^ public const BUILD_ID='([a-f0-9]{40}|unbound)';",identity,re.M)
 product_version=m.get('product_version');build_id=m.get('build_id')
 if product_version is None:
  assert not versions and not builds and build_id is None,'unversioned payload must remain historical'
 else:
  assert versions==[product_version] and builds==[build_id] and build_id==m['source_commit'],'product identity mismatch'
 product_label=product_version or 'نسخه تاریخی (بدون شماره محصول)'
 schema=z.read('private/core/schema.sql');schema_tables=33 if m['schema_profile']=='allocation-crm-v7' else 31;assert len(re.findall(rb'^CREATE TABLE ',schema,re.M))==schema_tables
 qualification=None
 if m['schema_profile']=='allocation-crm-v7':
  assert schema.endswith((source/'shared-host/phase1/contact-profiles-migration.sql').read_bytes())
  if m['factory_profile']=='owner-private-test-v1':
   from private_crm_qualification import qualify,verify_payload,verify_transport,require
   qualification=qualify(source)
   require(qualification['manifest']['control_profile']==m['control_profile'],'independent control profile qualification')
   require(keys.is_file() and not keys.is_symlink() and keys.stat().st_mode&0o077==0,'offline signer permissions')
   verify_payload(qualification,m,z.read)
   require(qualification['owner_pk'].decode()==values['PUBLIC_KEY'],'existing signer trust')
  else:
   # CRM's synthetic branch must never become an alternate private signing path.
   from private_crm_qualification import require
   commit=m['source_commit']
   ci=m['factory_profile']=='disposable-ci-v1' and os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('GITHUB_SHA')==os.environ.get('SOKNA_FACTORY_QA_COMMIT')==commit
   local=v3 and m['factory_profile']=='disposable-local-v3-v1' and os.environ.get('GITHUB_ACTIONS')!='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and os.environ.get('SOKNA_FACTORY_LOCAL_QA_COMMIT')==commit and subprocess.check_output(['git','rev-parse','HEAD'],cwd=source,text=True).strip()==commit and not subprocess.check_output(['git','diff','--name-only','HEAD'],cwd=source,text=True).strip()
   require(__debug__ and re.fullmatch(r'[a-f0-9]{40}',commit) and (ci or local) and not os.environ.get('SOKNA_FACTORY_PRIVATE_COMMIT') and not os.environ.get('SOKNA_FACTORY_OFFLINE'),'synthetic CRM QA only')
   seed=sha(('sokna-zip-disposable-fixture-v1:'+commit).encode())
   expected=subprocess.check_output(['php','-r','$k=sodium_crypto_sign_seed_keypair(hex2bin($argv[1]));echo sodium_crypto_sign_publickey($k);',seed])
   require(secret[32:]==expected and recovery==sha(('sokna-events-disposable-ci-v1:recovery:'+commit).encode()).encode(),'deterministic disposable CRM signer and verifier')
 schema_sha=sha(schema)
 if m['schema_profile']=='allocation-media-v6':
  assert schema.endswith(b'ALTER TABLE event_media ADD COLUMN display_text VARCHAR(999) NULL;\nALTER TABLE event_media ADD COLUMN display_frame VARCHAR(40) NULL;\n')
 del schema
if v3:
 # Explicit V3 consumer, not an implicit format-3 state under the V2 manifest.
 a="$v2=($m['control_profile']??null)==='versioned-v2';";assert raw.count(a)==1
 raw=raw.replace(a,"$v2=($m['control_profile']??null)==='versioned-v3';if(!$v2)su_fail('invalid_package');")
 a="foreach($data as $n=>$v){$e=$m['files'][$n]??null;";assert raw.count(a)==1
 raw=raw.replace(a,"if(!defined('SZ_CONTROL_PROFILE')||SZ_CONTROL_PROFILE!=='versioned-v3'||(json_decode($data['private/control-state.json']??'',true)['format']??null)!==3||(json_decode($data['private/control-baseline.json']??'',true)['format']??null)!==3)su_fail('invalid_package');"+a)
# Preserve exact accepted functions, modifying only entry location, encrypted payload read and ZIP-owned destination allowlist.
head=raw.split("$error='';$req=[];$ready=false;",1)[0];assert len(head)<12000000 and 'function su_deploy' in head
if standalone:
 start=head.index("const SU_PUBLIC_KEY=");end=head.index("ini_set('display_errors'",start)
 head=head[:start]+"const SU_PUBLIC_KEY='"+values['PUBLIC_KEY']+"';\nconst SU_ARCHIVE_SHA='"+values['ARCHIVE_SHA']+"';\nif(!defined('SZ_ENTRY')){http_response_code(404);exit;}\n"+head[end:]
else:head=head.replace("const SU_CIPHERTEXT='"+values['CIPHERTEXT']+"';","if(!defined('SZ_ENTRY')){http_response_code(404);exit;}")
assert len(head)<100000
start=head.index("ini_set('display_errors','0');");end=head.index('function su_fail',start);head=head[:start]+head[end:]
assert head.count('__FILE__')==5,head.count('__FILE__')
head=head.replace('__FILE__','SZ_ENTRY')
# Preserve the accepted inner wrapper identity; apply the new official PHP floor to the ZIP transport.
assert head.count('PHP_VERSION_ID>=80200')+head.count('PHP_VERSION_ID>=80300')==1
head=head.replace('PHP_VERSION_ID>=80200','PHP_VERSION_ID>=80300').replace('PHP 8.2+ (64-bit)','PHP 8.3+ (64-bit)')
a=" $r['Apache / LiteSpeed']=preg_match('/Apache|LiteSpeed/i',$_SERVER['SERVER_SOFTWARE']??'')===1;";assert head.count(a)==1;head=head.replace(a," // Server brand is not a capability; the real routing and protection proofs remain mandatory.")
# apache_get_modules() can expose source names or identifiers. The HTTP probes, not this list, determine capability.
a=" if(function_exists('apache_get_modules')){$mods=apache_get_modules();$r['Apache Rewrite / Headers']=in_array('mod_rewrite',$mods,true)&&in_array('mod_headers',$mods,true);}";assert head.count(a)==1;head=head.replace(a,"")
start_empty=head.index('function su_empty_destination(');end_empty=head.index('function su_decrypt(',start_empty)
head=head[:start_empty]+"function su_empty_destination(array $c):void{sz_dest($c,su_private($c),null); }\n"+head[end_empty:]
# In the transport only, bind host plan to the authenticated payload under the existing lock.
a='$data=su_entries($root,$zip);';assert head.count(a)==2;head=head.replace(a,a+"$data=sz_plan_data($c,$root,$data);")
a='if(!su_matches($p,$v,$public?0644:0600))';assert head.count(a)==1;head=head.replace(a,"if(!su_matches($p,$v,$n==='web/.htaccess'?sz_host_plan($root)['mode']:($public?0644:0600)))")
a="foreach(['.htaccess','private-location.php','bootstrap.php'] as $name)";assert head.count(a)==1;head=head.replace(a,"sz_publish_ht($c,$root);unset($public['.htaccess']);foreach(['private-location.php','bootstrap.php'] as $name)")
a=' }finally{flock($lock,LOCK_UN);fclose($lock);}';assert head.count(a)==1;head=head.replace(a," }catch(Throwable $e){sz_rollback_ht_if_safe($c,$root);throw $e;}finally{flock($lock,LOCK_UN);fclose($lock);}")
if standalone:
 start=head.index('function su_decrypt(');end=head.index('/** Read only exact manifest-listed',start)
 head=head[:start]+"""function su_decrypt(#[\\SensitiveParameter] string $unused):string{
 $zip=sz_guarded_bytes(SZ_ROOT.'/'.SZ_PAYLOAD);
 if(strlen($zip)>8388608||!hash_equals(SU_ARCHIVE_SHA,hash('sha256',$zip)))su_fail('invalid_package');return $zip;
}
"""+head[end:]
 a="||json_decode($data['private/install-token.json']??'',true)['sha256']!==SU_TOKEN_HASH";assert head.count(a)==1;head=head.replace(a,"||(isset($data['private/install-token.json'])||isset($data['private/first-use-claim.json']))")
 # Record the chosen installation contract in the existing private deployment journal.
 # No install credential is generated, distributed or stored for the open setup.
 a="'phase'=>'deploying'];su_mark($root,$state);";assert head.count(a)==1;head=head.replace(a,"'phase'=>'deploying','open_setup'=>true];su_mark($root,$state);")
else:
 a='$cipher=base64_decode(SU_CIPHERTEXT,true);';assert head.count(a)==1
 head=head.replace(a,"$cipher=file_get_contents(SZ_ROOT.'/setup-package/payload.bin');")
a='su_dir($root);if(!defined(';assert head.count(a)==1;head=head.replace(a,'su_dir($root);sz_private_probe($root);if(!defined(')
if standalone:
 a="  $state['phase']='ready';su_mark($root,$state);";assert head.count(a)==1;head=head.replace(a,"  if(sz_host_plan($root)['routing']==='direct')sz_quarantine_archives($c,$root);\n"+a)
 a="   if(su_exists($root.'/config.json'))su_fail('already_installed');\n   return;";assert head.count(a)==1;head=head.replace(a,"   if(sz_host_plan($root)['routing']==='direct')sz_quarantine_archives($c,$root);\n"+a)

guard=b'<?php http_response_code(404); exit; __halt_compiler();\n'
if standalone:
 # The old placeholder-based wrapper remains an internal code template only, no embedded credential.
 assert '@TOKEN_HASH@' not in head and '@CIPHERTEXT@' not in head and '@NONCE@' not in head and '@SIGNATURE@' not in head
 a='"<?php\\nreturn ".var_export($root,true).";\\n"';assert head.count(a)==2;head=head.replace(a,'sz_private_pointer($root)')
 # Host plan will publish only the chosen transport, and create its exact private marker.
 head=head.replace("$data=sz_plan_data($c,$root,$data);","$data=sz_plan_data($c,$root,$data);")
guide_style='\n'.join([(assets/'tokens.css').read_text(),(zdir/'setup.css').read_text(),(zdir/'guide.css').read_text()])
assert '</style' not in guide_style.lower() and '<?' not in guide_style
guide=(zdir/'guide.php').read_text()
for placeholder,value in {'@GUIDE_STYLE_HASH@':b64(hashlib.sha256(guide_style.encode()).digest()),'@GUIDE_STYLE@':guide_style,'@GUIDE_ICON@':b64((assets/'brand-icon.png').read_bytes()),'@PRODUCT_VERSION@':product_label,'@INSTALLER_VERSION@':INSTALLER_VERSION}.items():
 assert guide.count(placeholder)==1
 guide=guide.replace(placeholder,value)
files={'guide.php':guide.encode(),'index.php':(zdir/'index.php').read_bytes(),'index.html':(zdir/'index.html').read_bytes(),'setup.php':(zdir/'setup.php').read_text().replace('@ZIP_TRUST@',values['PUBLIC_KEY']).replace('@ZIP_FORMAT@',format_name).encode(),'setup-engine.php':(head+(zdir/'host-policy.php').read_text()+((zdir/'first-use.php').read_text() if standalone else '')+(zdir/'engine-tail.php').read_text()).encode(),'INSTALL-FA.txt':(zdir/'INSTALL-FA.txt').read_text().replace('@PRODUCT_VERSION@',product_label).replace('@INSTALLER_VERSION@',INSTALLER_VERSION).encode(),'setup-assets/tokens.css':(assets/'tokens.css').read_bytes(),'setup-assets/brand-icon.png':(assets/'brand-icon.png').read_bytes(),'setup-assets/setup.css':(zdir/'setup.css').read_bytes(),'setup-assets/setup.js':(zdir/'setup.js').read_bytes(),'setup-package/.htaccess':b'Options -Indexes\nRequire all denied\n','setup-package/payload.bin':payload,'setup-check/.htaccess':probe_ht,'setup-check/api.php':(zdir/'probe-api.php').read_bytes(),'setup-check/asset.php':(zdir/'probe-asset.php').read_bytes(),'setup-check/index.php':(zdir/'probe-index.php').read_bytes(),'setup-check/bootstrap.php':(zdir/'probe-protected.php').read_bytes()}
if standalone:
 files['setup-package/payload.php']=guard+files.pop('setup-package/payload.bin')
 # PHP itself denies direct reads. Avoid directives unavailable on shared hosts.
 files['setup-package/.htaccess']=b'# SOKNA signed PHP-guarded distribution\n'
 # Keep the prior signed file layout for safe replacement of an unstarted installer. No Apache probe rules are needed.
 files['INSTALL-FA.txt']=(zdir/'INSTALL-V3-FA.txt').read_text().replace('@PRODUCT_VERSION@',product_label).replace('@INSTALLER_VERSION@',INSTALLER_VERSION).encode()
 # Guide source uses a generated flag, not a request switch.
 files['guide.php']=files['guide.php'].replace(b'@STANDALONE@',b'1')
else:files['guide.php']=files['guide.php'].replace(b'@STANDALONE@',b'0')
# The accepted standalone templates were authored for 31 tables. Bind the four
# presentation-only labels to the already verified CRM schema, before revision/signing.
if standalone and schema_tables==33:
 for n,count in {'INSTALL-FA.txt':1,'guide.php':1,'setup-assets/setup.js':2,'setup.php':1}.items():
  assert files[n].count('۳۱ جدول'.encode())==count
  files[n]=files[n].replace('۳۱ جدول'.encode(),'۳۳ جدول'.encode())
if v3:
 # The fresh Control V3 guide describes the actual independent session and
 # request-driven backup. Older signed source revisions remain unchanged.
 if rescue_session_abi:
  old='کلید مستقل نگهداری برای مسیر update.php و نجات اضطراری و رمز مستقل آرشیو فقط هنگام پشتیبان‌گیری/بازیابی به کار می‌روند؛ پیش‌نیاز نصب اولیه نیستند.'
  new='به‌روزرسانی عادی: یک ZIP و یک تأیید در مدیریت. در update.php یک بار کلید مستقل نگهداری را برای نشست کوتاه‌مدت وارد کنید؛ مراحل فنی خودکارند. پشتیبان خودکار هنگام مراجعه مدیر در موعد مقرر بررسی می‌شود؛ بدون درخواست یا زمان‌بندی میزبان اجرا نمی‌شود. نسخه رمزگذاری‌شده را خارج از هاست نگه دارید.'
  assert files['INSTALL-FA.txt'].count(old.encode())==1;files['INSTALL-FA.txt']=files['INSTALL-FA.txt'].replace(old.encode(),new.encode())
  old='برای سامانه نصب‌شده از مسیر به‌روزرسانی نسل دوم و بسته امضاشده سازگار استفاده کنید، نه ZIP نصب اولیه. ابتدا نسخه و وضعیت سلامت را بررسی و نسخه پشتیبان مستقل تهیه کنید.'
  new='در مدیریت، یک ZIP امضاشده سازگار انتخاب و نصب را تأیید کنید؛ مراحل فنی و نقطه بازگشت خودکارند. برای نگهداری مستقل به update.php بروید و فقط یک بار در هر نشست کوتاه‌مدت کلید نجات را وارد کنید. گزارش پالایش‌شده، تعمیر سازگار و پشتیبان اضطراری همان‌جا در دسترس‌اند. پشتیبان محلی در موعد مقرر هنگام مراجعه مدیر بررسی می‌شود؛ بدون درخواست یا زمان‌بندی میزبان اجرا نمی‌شود.'
  assert files['guide.php'].count(old.encode())==1;files['guide.php']=files['guide.php'].replace(old.encode(),new.encode()).replace(b'Control V2</span>',b'Control V3</span>')
 a=b"define('SZ_SCHEMA_TABLES',$tables);";assert files['setup.php'].count(a)==1
 files['setup.php']=files['setup.php'].replace(a,b"if(($m['control_profile']??null)!=='versioned-v3')throw new RuntimeException('invalid_package');define('SZ_CONTROL_PROFILE','versioned-v3');"+a)
# Pin fallback error-screen styles without depending on Sodium or reading unsigned metadata.
for placeholder,name in [(b'@SETUP_TOKENS_SHA@','setup-assets/tokens.css'),(b'@SETUP_STYLE_SHA@','setup-assets/setup.css')]:
 assert files['setup.php'].count(placeholder)==1;files['setup.php']=files['setup.php'].replace(placeholder,sha(files[name]).encode())
# Unique compile-time identity for the standalone entry and engine (no self-referential hash).
if standalone:
 revision=sha(b'\0'.join([INSTALLER_VERSION.encode(),sha(inner).encode()]+[files[n] for n in ('setup.php','setup-engine.php','setup-assets/setup.js','setup-assets/setup.css','setup-assets/tokens.css')]))
 for n in ('setup.php','setup-engine.php','setup-assets/setup.js'):
  files[n]=files[n].replace(b'@SETUP_REVISION@',revision.encode())
else:revision=None
transport_commit=os.environ.get('SOKNA_TRANSPORT_SOURCE_COMMIT',m['source_commit']);assert re.fullmatch(r'[0-9a-f]{40}',transport_commit)
if os.environ.get('GITHUB_ACTIONS')=='true':assert transport_commit==os.environ.get('GITHUB_SHA')
manifest={'product_version':product_version,'build_id':build_id,'installer_version':INSTALLER_VERSION,'transport_source_commit':transport_commit,'format':format_name,'minimum_php_id':80300,'product':'sokna-events','source_commit':m['source_commit'],'inner_archive_sha256':sha(inner),'inner_wrapper_sha256':None if standalone else sha(raw.encode()),'web_files':{n[4:]:v for n,v in m['files'].items() if n.startswith('web/')},'files':{n:{'bytes':len(v),'sha256':sha(v)} for n,v in sorted(files.items())}}
if standalone:
 manifest['setup_revision']=revision
 manifest['schema_profile']=m['schema_profile'];manifest['schema_tables']=schema_tables;manifest['schema_sha256']=schema_sha
if v3:manifest['control_profile']='versioned-v3'
if qualification:verify_transport(qualification,files,manifest)
mraw=json.dumps(manifest,sort_keys=True,separators=(',',':')).encode();sign=r'''$v=json_decode(stream_get_contents(STDIN),true,4,JSON_THROW_ON_ERROR);$s=base64_decode($v['sk'],true);echo base64_encode(sodium_crypto_sign_detached($v['format']."\0".base64_decode($v['manifest'],true),$s));sodium_memzero($s);'''
sig=subprocess.run(['php','-r',sign],input=json.dumps({'sk':b64(secret),'manifest':b64(mraw),'format':format_name}).encode(),capture_output=True,check=True).stdout;del secret,inner
if standalone:files.update({'setup-package/manifest.php':guard+mraw,'setup-package/manifest-sig.php':guard+sig})
else:files.update({'setup-package/manifest.json':mraw,'setup-package/manifest.sig':sig})
assert all((token is None or token not in x) and recovery not in x for x in files.values())
with zipfile.ZipFile(out,'x',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
 for n,b in sorted(files.items()):
  i=zipfile.ZipInfo(n,date_time=(2026,12,5,0,0,0));i.external_attr=0o100644<<16;i.compress_type=zipfile.ZIP_DEFLATED;z.writestr(i,b,compresslevel=9)
out.chmod(0o600)
with zipfile.ZipFile(out) as z:assert z.testzip() is None and set(z.namelist())==set(files)
inv={'product_version':product_version,'build_id':build_id,'installer_version':INSTALLER_VERSION,'transport_source_commit':transport_commit,'minimum_php_id':80300,'package_sha256':sha(out.read_bytes()),'package_bytes':out.stat().st_size,'source_commit':m['source_commit'],'inner_payload_sha256':manifest['inner_archive_sha256'],'inner_wrapper_sha256':manifest['inner_wrapper_sha256'],'schema_tables':schema_tables,'control_profile':m['control_profile'],'outer_files':[{'path':n,'bytes':len(b),'sha256':sha(b)} for n,b in sorted(files.items())],'inner_product_files':inner_inventory,'inner_directories':m['directories'],'note':'Standalone signed code-only distribution; runtime private credentials are not shipped.' if standalone else 'Private paths describe the product after authenticated deployment; no private plaintext is included in outer ZIP.'}
inv.update({'schema_profile':m['schema_profile'],'schema_sha256':schema_sha})
inventory.write_text(json.dumps(inv,ensure_ascii=False,indent=2));print(json.dumps({k:inv[k] for k in ('package_sha256','package_bytes','source_commit','inner_payload_sha256','inner_wrapper_sha256','schema_tables')}))
