#!/usr/bin/env bash
# @ee-align 257 | @ee-flow 11>3>8 | @ee-intent test public scripts and private source boundaries on both supported servers
set -euo pipefail
work=$(realpath "$1")
src=$(realpath "$2")
[[ "$src" == "$work/source" && -f "$src/tests/installation-fixture.php" ]]

# Check newly added static files too. Only source-only locations may contain annotations.
if git grep -IlE '@ee-(align|intent|flow|cycle|finance)|11>3>8|5>3>6>8>5>1>0|\b(5368510|9112)\b' HEAD \
    -- . ':!*.php' ':!inc/**' ':!tests/**' ':!custom/docs/**' ':!.*' ':(exclude,glob)*.md'; then
    echo 'Found source metadata in browser files.' >&2
    exit 1
else
    [[ $? == 1 ]]
fi

free_port() {
    php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo parse_url("tcp://".stream_socket_get_name($s,false), PHP_URL_PORT);'
}

verify_server() {
    local url="http://127.0.0.1:$1" path status pass
    local scripts=(app/index/js/login-register.js app/admin/js/edit_user.js app/admin/js/filters_panel.js assets/js/plugins/ee_show_table.js assets/js/ee-analytics-choice.js)
    local private=(README.md AGENTS.md CHANGELOG.md .gitignore .github/workflows/release.yml
        .agents/skills/ee-core-classes/SKILL.md custom/docs/17_Payments.md tests/release.sh)
    for path in "${scripts[@]}"; do private+=("inc/browser-src/${path##*/}"); done
    for pass in {1..50}; do
        kill -0 "$server" 2>/dev/null || { echo "$2 did not start." >&2; exit 1; }
        if curl --noproxy '*' -s -o /dev/null "$url/${scripts[0]}"; then break; fi
        sleep .1
    done
    for pass in 1 2; do
        for path in "${scripts[@]}"; do
            curl --noproxy '*' -fsS "$url/$path?v=$version" -o "$work/script.js"
            cmp "$src/$path" "$work/script.js"
        done
        for path in "${private[@]}"; do
            test -f "$src/$path"
            status=$(curl --noproxy '*' -sS -o "$work/denied" -w '%{http_code}' "$url/$path")
            if [[ "$status" != 403 && "$status" != 404 ]] || grep -Fq '@ee-' "$work/denied"; then
                echo "Unexpected access to $path (HTTP $status)" >&2
                exit 1
            fi
        done
    done
    echo "$2 static access checks passed."
}

version=$(php -r 'echo require $argv[1];' "$src/inc/version.php")
port=$(free_port)
# Use the actual documented nginx locations. Only static requests are sent here.
cp /etc/nginx/fastcgi_params "$work/fastcgi_params"
cat >"$work/nginx.conf" <<CONF
pid $work/nginx.pid;
error_log stderr;
events {}
http {
    access_log off;
    client_body_temp_path $work/client;
    proxy_temp_path $work/proxy;
    fastcgi_temp_path $work/fastcgi;
    uwsgi_temp_path $work/uwsgi;
    scgi_temp_path $work/scgi;
    server {
        listen 127.0.0.1:$port;
        root "$src";
CONF
sed -n '/^    location \/ {$/,/^}$/p' "$src/custom/docs/ServerSetup.md" >>"$work/nginx.conf"
echo '}' >>"$work/nginx.conf"
nginx -p "$work/" -c "$work/nginx.conf" -g 'daemon off;' &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
verify_server "$port" nginx
kill "$server"
wait "$server" || true
trap - EXIT

port=$(free_port)
cat >"$work/apache.conf" <<CONF
ServerRoot "$work"
Listen 127.0.0.1:$port
ServerName 127.0.0.1
ErrorLog /dev/stderr
PidFile "$work/apache.pid"
DocumentRoot "$src"
LoadModule mpm_event_module /usr/lib/apache2/modules/mod_mpm_event.so
LoadModule authz_core_module /usr/lib/apache2/modules/mod_authz_core.so
LoadModule access_compat_module /usr/lib/apache2/modules/mod_access_compat.so
LoadModule headers_module /usr/lib/apache2/modules/mod_headers.so
LoadModule mime_module /usr/lib/apache2/modules/mod_mime.so
LoadModule dir_module /usr/lib/apache2/modules/mod_dir.so
LoadModule rewrite_module /usr/lib/apache2/modules/mod_rewrite.so
TypesConfig /etc/mime.types
<Directory "$src">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
CONF
apache2 -X -f "$work/apache.conf" &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
verify_server "$port" Apache
echo 'PASS: nginx and Apache serve identical clean scripts and deny direct source access.'
