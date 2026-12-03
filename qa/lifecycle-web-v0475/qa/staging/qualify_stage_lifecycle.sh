#!/usr/bin/env bash
set -euo pipefail
# Only a disposable GitHub runner with its dedicated service database.
[[ "${GITHUB_ACTIONS:-}" == true && "${SOKNA_DISPOSABLE_DB:-}" == YES && "${SOKNA_PDO_DSN:-}" =~ ^pgsql:host=127\.0\.0\.1\;port=[0-9]+\;dbname=sokna_events_stage_ci$ ]]
root="$1"
[[ "$root" =~ ^/tmp/sokna-stage\.[a-zA-Z0-9]+$ && -d "$root/release/public" ]]
export STAGE_ROOT="$root"
# Cleanup only the two privately configured QA daemons.
cleanup(){
 for p in nginx.pid fpm.pid; do
  if [[ -f "$root/$p" ]]; then sudo kill -TERM "$(sudo cat "$root/$p")" 2>/dev/null || true; fi
 done
}
trap cleanup EXIT
release="$root/release"; private="$root/private"
/usr/bin/php8.3 "$release/qa/staging/seed_stage_combined.php"
mkdir -p "$private/sessions" "$private/media"
/usr/bin/php8.3 -r '$c=["mode"=>"private-stage-synthetic","origin"=>"https://events-stage.example.invalid","stage_gate_user"=>"qa-gate","dsn"=>getenv("SOKNA_PDO_DSN"),"db_user"=>"events_runtime","db_password"=>"disposable-runtime-only","key_version"=>"stage-fixture","dummy_hash"=>password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID),"session_dir"=>$argv[1]."/sessions","media_dir"=>$argv[1]."/media","ticket_key"=>base64_encode(random_bytes(32))];file_put_contents($argv[1]."/config.json",json_encode($c,JSON_THROW_ON_ERROR));' "$private"
chmod 700 "$private" "$private/sessions" "$private/media";chmod 600 "$private/config.json"
sudo chown -R www-data:www-data "$private"
sudo chown -R root:root "$release"
sudo find "$release" -type d -exec chmod 755 '{}' +;sudo find "$release" -type f -exec chmod 644 '{}' +
chmod 755 "$root"
# Test-only CA and certificate; no externally routable listener or production secrets.
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=SOKNA stage QA CA' -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' -keyout "$root/ca.key" -out "$root/ca.pem" >/dev/null 2>&1
openssl req -new -newkey rsa:2048 -nodes -subj '/CN=events-stage.example.invalid' -keyout "$root/server.key" -out "$root/server.csr" >/dev/null 2>&1
printf '%s\n' 'subjectAltName=DNS:events-stage.example.invalid' 'basicConstraints=critical,CA:FALSE' 'keyUsage=critical,digitalSignature,keyEncipherment' 'extendedKeyUsage=serverAuth' > "$root/server.ext"
openssl x509 -req -days 1 -in "$root/server.csr" -CA "$root/ca.pem" -CAkey "$root/ca.key" -CAcreateserial -extfile "$root/server.ext" -out "$root/server.pem" >/dev/null 2>&1
htpasswd -bcB "$root/htpasswd" qa-gate disposable-gate-only >/dev/null 2>&1
sudo chown root:www-data "$root/htpasswd";sudo chmod 640 "$root/htpasswd"
printf '127.0.0.1 events-stage.example.invalid\n' | sudo tee -a /etc/hosts >/dev/null
mkdir -p "$HOME/.pki/nssdb";[[ -f "$HOME/.pki/nssdb/cert9.db" ]] || certutil -N --empty-password -d "sql:$HOME/.pki/nssdb"
certutil -A -d "sql:$HOME/.pki/nssdb" -n 'SOKNA disposable stage QA CA' -t 'C,,' -i "$root/ca.pem"
# Private PHP-FPM instance; no default virtual host or direct public PHP files.
cat > "$root/fpm.conf" <<EOF
[global]
pid = $root/fpm.pid
error_log = $root/fpm.log
daemonize = yes
[stage]
user = www-data
group = www-data
listen = $root/fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0600
pm = static
pm.max_children = 2
clear_env = yes
env[SOKNA_PRIVATE_STAGING] = SYNTHETIC_ONLY
env[SOKNA_STAGE_STAFF_ADMIN] = SYNTHETIC_IAM_ONLY
env[SOKNA_STAGE_TARIFFS] = SYNTHETIC_TARIFFS_ONLY
env[SOKNA_STAGING_CONFIG] = $private/config.json
security.limit_extensions = .php
EOF
cat > "$root/nginx.conf" <<EOF
user www-data;
worker_processes 1;
pid $root/nginx.pid;
error_log $root/nginx.log warn;
events { worker_connections 128; }
http {
 access_log off;
 client_max_body_size 6m;
 client_body_temp_path $root/body;
 fastcgi_temp_path $root/fastcgi;
 server {
  listen 127.0.0.1:443 ssl;
  server_name events-stage.example.invalid;
  ssl_certificate $root/server.pem;
  ssl_certificate_key $root/server.key;
  ssl_protocols TLSv1.2 TLSv1.3;
  root $release/public;
  auth_basic "Private synthetic stage";
  auth_basic_user_file $root/htpasswd;
  location / {
   fastcgi_pass unix:$root/fpm.sock;
   fastcgi_param SCRIPT_FILENAME $release/deployment/staging/entry-candidate.php;
   fastcgi_param SCRIPT_NAME /entry-candidate.php;
   fastcgi_param DOCUMENT_ROOT \$document_root;
   fastcgi_param REQUEST_METHOD \$request_method;
   fastcgi_param REQUEST_URI \$request_uri;
   fastcgi_param QUERY_STRING \$query_string;
   fastcgi_param CONTENT_TYPE \$content_type;
   fastcgi_param CONTENT_LENGTH \$content_length;
   fastcgi_param SERVER_PROTOCOL \$server_protocol;
   fastcgi_param SERVER_NAME \$server_name;
   fastcgi_param SERVER_PORT \$server_port;
   fastcgi_param HTTPS \$https;
   fastcgi_param HTTP_HOST \$http_host;
   fastcgi_param AUTH_TYPE Basic;
   fastcgi_param REMOTE_USER \$remote_user;
   fastcgi_param REMOTE_ADDR \$remote_addr;
   fastcgi_param REDIRECT_STATUS 200;
  }
 }
}
EOF
# The intended web-service identity must pass local host checks too.
sudo -u www-data /usr/bin/php8.3 "$release/deployment/staging/host_preflight.php" "$release/public" "$private" > "$RUNNER_TEMP/private-stage-evidence/preflight.json"
sudo php-fpm8.3 -t -y "$root/fpm.conf"
sudo nginx -t -p "$root/" -c "$root/nginx.conf"
sudo php-fpm8.3 -D -y "$root/fpm.conf"
sudo nginx -p "$root/" -c "$root/nginx.conf"
for _ in $(seq 1 30);do if curl --noproxy '*' --cacert "$root/ca.pem" --silent --output /dev/null --max-time 2 https://events-stage.example.invalid/;then break;fi;sleep 1;done
"$RUNNER_TEMP/stage-venv/bin/python" -u "$release/qa/staging/test_private_stage_https.py"
"$RUNNER_TEMP/stage-venv/bin/python" -u "$release/qa/staging/test_staff_admin_https.py"
"$RUNNER_TEMP/stage-venv/bin/python" -u "$release/qa/staging/test_tariffs_https.py"
# Verify inactive brand is not accessible before applying new candidates.
for uri in /brand.html /api/public/brand;do
 [[ "$(curl --noproxy '*' --cacert "$root/ca.pem" -u qa-gate:disposable-gate-only -s -o /dev/null -w '%{http_code}' "https://events-stage.example.invalid$uri")" == 404 ]]
done
printf '%s\n' '{"checks":[{"name":"brand disabled by default on actual stage","passed":true}],"all_pass":true}' > "$RUNNER_TEMP/private-stage-evidence/brand-disabled.json"
# The original 72 checks above ran with the original opt-in flags, without brand.
sudo kill -QUIT "$(sudo cat "$root/fpm.pid")"
for _ in $(seq 1 50);do [[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]] && break;sleep .2;done
[[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]]
/usr/bin/php8.3 "$release/qa/staging/seed_brand_module.php"
sed -i '/env\[SOKNA_STAGE_TARIFFS\]/a env[SOKNA_STAGE_BRAND] = SYNTHETIC_BRAND_ONLY' "$root/fpm.conf"
sudo php-fpm8.3 -t -y "$root/fpm.conf"
sudo php-fpm8.3 -D -y "$root/fpm.conf"
for _ in $(seq 1 30);do if [[ "$(curl --noproxy '*' --cacert "$root/ca.pem" -u qa-gate:disposable-gate-only -s -o /dev/null -w '%{http_code}' --max-time 2 https://events-stage.example.invalid/api/public/brand)" == 200 ]];then break;fi;sleep 1;done
"$RUNNER_TEMP/stage-venv/bin/python" -u "$release/qa/staging/test_brand_https.py"
/usr/bin/php8.3 "$release/qa/staging/check_brand_history.php" > "$RUNNER_TEMP/private-stage-evidence/brand-history.json"
python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["all_pass"] is True and len(d["checks"])==6 and all(c["passed"] is True for c in d["checks"])' "$RUNNER_TEMP/private-stage-evidence/brand-history.json"
# No visual assets before the distinct opt-in; existing brand regression used old rendering.
[[ "$(curl --noproxy '*' --cacert "$root/ca.pem" -u qa-gate:disposable-gate-only -s -o /dev/null -w '%{http_code}' https://events-stage.example.invalid/visual-snapshot.js)" == 404 ]]
printf '%s\n' '{"checks":[{"name":"visual assets disabled before opt-in","passed":true}],"all_pass":true}' > "$RUNNER_TEMP/private-stage-evidence/visual-disabled.json"
sudo kill -QUIT "$(sudo cat "$root/fpm.pid")"
for _ in $(seq 1 50);do [[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]] && break;sleep .2;done
[[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]]
/usr/bin/php8.3 "$release/qa/staging/seed_visual_module.php"
sed -i '/env\[SOKNA_STAGE_BRAND\]/a env[SOKNA_STAGE_VISUAL] = SYNTHETIC_VISUAL_ONLY' "$root/fpm.conf"
sudo php-fpm8.3 -t -y "$root/fpm.conf";sudo php-fpm8.3 -D -y "$root/fpm.conf"
for _ in $(seq 1 30);do if [[ "$(curl --noproxy '*' --cacert "$root/ca.pem" -u qa-gate:disposable-gate-only -s -o /dev/null -w '%{http_code}' --max-time 2 https://events-stage.example.invalid/visual-snapshot.js)" == 200 ]];then break;fi;sleep 1;done
"$RUNNER_TEMP/stage-venv/bin/python" -u "$release/qa/staging/test_visual_https.py"

# All 130 prior checks have run without lifecycle. Save one disposable legacy session.
"$RUNNER_TEMP/stage-venv/bin/python" -u "$release/qa/staging/test_lifecycle_https.py" before
sudo kill -QUIT "$(sudo cat "$root/fpm.pid")"
for _ in $(seq 1 50);do [[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]] && break;sleep .2;done
[[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]]
/usr/bin/php8.3 "$release/qa/staging/seed_lifecycle_module.php"
# Schema present but old adapter flag: fail closed.
sudo php-fpm8.3 -D -y "$root/fpm.conf"
for _ in $(seq 1 30);do [[ -S "$root/fpm.sock" ]] && break;sleep .2;done
[[ "$(curl --noproxy '*' --cacert "$root/ca.pem" -u qa-gate:disposable-gate-only -s -o /dev/null -w '%{http_code}' https://events-stage.example.invalid/api/session)" == 503 ]]
printf '%s\n' '{"checks":[{"name":"installed lifecycle schema rejects old adapter","passed":true}],"all_pass":true}' > "$RUNNER_TEMP/private-stage-evidence/lifecycle-mismatch.json"
sudo kill -QUIT "$(sudo cat "$root/fpm.pid")"
for _ in $(seq 1 50);do [[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]] && break;sleep .2;done
[[ ! -e "$root/fpm.pid" && ! -S "$root/fpm.sock" ]]
sed -i '/env\[SOKNA_STAGE_VISUAL\]/a env[SOKNA_STAGE_LIFECYCLE] = SYNTHETIC_LIFECYCLE_ONLY' "$root/fpm.conf"
sudo php-fpm8.3 -t -y "$root/fpm.conf";sudo php-fpm8.3 -D -y "$root/fpm.conf"
for _ in $(seq 1 30);do [[ "$(curl --noproxy '*' --cacert "$root/ca.pem" -u qa-gate:disposable-gate-only -s -o /dev/null -w '%{http_code}' https://events-stage.example.invalid/api/session)" == 200 ]] && break;sleep 1;done
# Playwright APIRequestContext uses Node HTTPS, not Chromium's NSS store.
NODE_EXTRA_CA_CERTS="$root/ca.pem" "$RUNNER_TEMP/stage-venv/bin/python" -u "$release/qa/staging/test_lifecycle_https.py"
