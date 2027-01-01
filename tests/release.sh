#!/usr/bin/env bash
# @ee-align 257 | @ee-flow 11>3>8 | @ee-intent exercise registration, installation and browser boundaries before release
# Run only on separate disposable installations of this release.
set -Eeuo pipefail
umask 077
work=$(realpath "$1")
bundle=$(realpath "$2")
src="$work/source"
target="$work/target"
restored="$work/recovered"
state="$work/installation-state.json"
payment_state="$work/payment-state.json"
report_failure() {
    printf 'Release verification failed at line %s\n' "$1" >&2
    for report in "$work/health.json" "$work/restored-health.json"; do
        if [[ -s "$report" ]]; then
            jq -c '{success, alerts_summary, alerts: [.alerts[]? | select(.severity=="critical") | {title, message}]}' "$report" >&2 || true
        fi
    done
}
trap 'report_failure "$LINENO"' ERR
test -f "$src/inc/configuration.php" && test -f "$target/tests/installation-fixture.php"
test ! -e "$state"
php "$src/tests/ee-alignment.php"
base=${EE_DIFF_BASE:-HEAD^}
if ! git rev-parse --verify --quiet "$base^{commit}" >/dev/null; then base=HEAD^; fi
git diff --no-color --no-ext-diff -U0 "$base" HEAD -- . ':(exclude)classes/plugins/**' ':(exclude)uploads/**' \
    | php "$src/tests/ee-alignment.php" --diff
php "$src/tests/browser-assets.php"
php "$src/tests/analytics-choice.php"
php "$src/tests/analytics-choice.php" --no-cache
grep -Fq "$(sha256sum "$src/assets/js/ee-analytics-choice.js" | cut -d' ' -f1)" "$src/custom/docs/20_AnalyticsChoice.md"
bash "$src/tests/browser-http.sh" "$work" "$src"
test -d "$restored" && test -z "$(ls -A "$restored")"
export MYSQL_PWD="$EE_DB_PASSWORD"
sql=(mariadb --host="${EE_DB_HOST:-localhost}" --user="$EE_DB_USER" --batch --skip-column-names)
test "$EE_DB_A" != "$EE_DB_C" && test "$EE_DB_B" != "$EE_DB_C" && test "$EE_DB_A" != "$EE_DB_B"
test "$("${sql[@]}" "$EE_DB_C" -e 'SHOW TABLES')" = ''
php "$src/tests/installation-fixture.php" seed "$src" "$state"
# All HTTP checks share one loopback address in disposable CI.
sed -i -E -e "/^[[:space:]]*'ENV_GUARD_RATE_LIMIT_WRITE_COUNT' => /s/[0-9]+,$/100,/" \
    -e "/^[[:space:]]*'ENV_GUARD_RATE_LIMIT_GET_COUNT' => /s/[0-9]+,$/200,/" "$src/inc/configuration.php"
php -r '$c=require $argv[1]; exit($c["ENV_GUARD_RATE_LIMIT_WRITE_COUNT"]===100 && $c["ENV_GUARD_RATE_LIMIT_GET_COUNT"]===200 ? 0 : 1);' "$src/inc/configuration.php"
port=$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo parse_url("tcp://".stream_socket_get_name($s,false), PHP_URL_PORT);')
url="http://127.0.0.1:$port"
mkdir -p "$work/sessions"
php -d "session.save_path=$work/sessions" "$src/tests/registration.php" "--test-root=$src"
cat >"$work/router.php" <<'PHP'
<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('~^/uploads/runtime/lang/public/[A-Z0-9_-]+/[a-z][a-z0-9_-]*\.[a-f0-9]{64}\.js$~D', $path)) {
    return false;
}
$_GET['route'] ??= trim($path, '/') ?: 'index';
require getcwd() . '/index.php';
PHP
(cd "$src" && exec php -d "session.save_path=$work/sessions" -S "127.0.0.1:$port" -t "$src" "$work/router.php") >"$work/http.log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
for ((i=0;i<50;i++)); do
    if curl --noproxy '*' -s -o /dev/null "$url/"; then break; fi
    sleep 0.1
done
php "$src/tests/installation-fixture.php" check "$src" "$state"
php "$src/tests/api-keys.php" "--base-url=$url" "--fixture=$state"
php "$src/tests/auth-identity.php" "--test-root=$src" "--base-url=$url"
php -d "session.save_path=$work/sessions" "$src/tests/auth-identity.php" "--test-root=$src" --with-secret
php "$src/tests/auth-providers.php"
php "$src/tests/category-groups.php" "--test-root=$src"
php "$src/tests/payments.php" "--test-root=$src" "--snapshot-state=$payment_state"
php "$src/tests/project-modules.php" "$src"
php "$src/inc/cli.php" module:check | jq -e '.errors == [] and .modules["example.release"].enabled' >/dev/null
php "$src/tests/manager-access.php" "--base-url=$url"
php "$src/tests/user-workspace.php" "--base-url=$url"
php "$src/tests/content-fields.php"
php "$src/tests/docs-links.php"
for pass in 1 2; do
    for route in docs/payments docs/quick-start docs/localization docs/analytics-choice api/v1 show_login_form; do
        curl --noproxy '*' -fsS "$url/$route" -o "$work/response"
        test -s "$work/response"
        if grep -Fq '@ee-' "$work/response"; then
            echo "Source annotation in /$route (pass $pass)" >&2
            exit 1
        fi
        if [[ "$route" = docs/payments ]]; then grep -q 'Шлюзы и роли' "$work/response"; fi
    done
done
curl --noproxy '*' -fsS "$url/docs/localization" >"$work/docs-localization.html"
grep -q 'href="/docs/server-setup">Правила веб-сервера</a>' "$work/docs-localization.html"
curl --noproxy '*' -fsS "$url/docs/server-setup" >"$work/docs-server-setup.html"
grep -q 'href="/docs/server-setup"' "$work/docs-server-setup.html"
php "$src/tests/localization.php" "$work" --scale
php "$src/inc/cli.php" lang:check | jq -e 'all(.issues[]; .type != "client_key_missing")' >/dev/null
php "$src/inc/cli.php" lang:rebuild --lang=RU --package=auth | jq -e '.assets.RU.auth | startswith("auth.")' >/dev/null
curl --noproxy '*' -fsS "$url/show_login_form?ui_lang=RU" >"$work/localized-login.html"
auth_asset=$(grep -oE '/uploads/runtime/lang/public/RU/auth\.[a-f0-9]{64}\.js' "$work/localized-login.html" | head -n 1)
curl --noproxy '*' -fsS "$url$auth_asset" >"$work/auth-dictionary.js"
grep -q '"sys.log_in"' "$work/auth-dictionary.js"
if grep -Eq '"sys.dashboard_auth_online_load_error"|@ee-' "$work/auth-dictionary.js"; then
    echo 'Administrative translation appeared in the public auth package' >&2
    exit 1
fi
php "$src/tests/admin-table-state.php"
php "$src/tests/content-fields-integration.php" "--test-root=$src"
php "$src/tests/lifecycle-queue.php" "--test-root=$src"
php "$src/tests/lifecycle-values.php" "--test-root=$src"
php "$src/tests/lifecycle-types.php" "--test-root=$src"
if php "$src/inc/cli.php" cron:lifecycle 0; then
    echo 'Invalid lifecycle job ID was accepted' >&2
    exit 1
fi
php "$src/tests/model-package.php" "$src" "$target"
php "$src/inc/cli.php" ops:health-check >"$work/health.json"
jq -e '.alerts_summary.critical == 0' "$work/health.json" >/dev/null
mv "$target/app/admin/models/ModelSystems.php" "$work/saved-health-model.php"
if php "$target/inc/cli.php" ops:health-check >"$work/unavailable.json"; then
    echo 'health-check accepted a missing model' >&2
    exit 1
fi
jq -e '.success == false' "$work/unavailable.json" >/dev/null
mv "$work/saved-health-model.php" "$target/app/admin/models/ModelSystems.php"

# Test an actual critical failure against the same CLI used by monitoring.
mv "$src/uploads/tmp" "$work/saved-tmp"
if php "$src/inc/cli.php" ops:health-check >"$work/critical.json"; then
    echo 'health-check accepted a missing runtime directory' >&2
    exit 1
fi
jq -e '.alerts_summary.critical > 0' "$work/critical.json" >/dev/null
mv "$work/saved-tmp" "$src/uploads/tmp"

printf '%s' 'distribution backup fixture' >"$src/backups/ee-release-fixture.txt"
snapshot=$(php "$src/tests/create-snapshot.php")
core_version=$(php -r 'echo require $argv[1];' "$target/inc/version.php")
fresh_version=$(php -r 'echo (require $argv[1])["ENV_VERSION_CORE"];' "$target/inc/configuration.php")
test "$fresh_version" = "$core_version"
jq -e --arg version "$core_version" '.version == $version' "$snapshot/manifest.json" >/dev/null
verified=$(php "$src/inc/cli.php" ops:verify-snapshot "$snapshot")
dump=$(jq -er .db_archive <<<"$verified")
files=$(jq -er .files_archive <<<"$verified")
unzip -Z1 "$snapshot/$files" >"$work/members.txt"
if grep -q '^uploads/tmp/backups/' "$work/members.txt"; then
    echo 'Snapshot recursively includes managed backups' >&2
    exit 1
fi
tar -xzf "$bundle" -C "$restored" --exclude='inc/configuration.php'
unzip -oq "$snapshot/$files" -d "$restored"
cmp "$src/backups/ee-release-fixture.txt" "$restored/backups/ee-release-fixture.txt"
# The installer emits this quoted DB name once. Switch it before bootstrapping the restored copy.
php -r '$p=$argv[1]; $s=file_get_contents($p); $a=var_export(getenv("EE_DB_A"),true); $b=var_export(getenv("EE_DB_C"),true); $k="\x27ENV_DB_NAME\x27 => "; $s=str_replace($k.$a,$k.$b,$s,$n); if($n!==1||!file_put_contents($p,$s)){exit(1);}' "$restored/inc/configuration.php"
mkdir -p "$restored/cache" "$restored/logs/errors" "$restored/uploads/tmp/backups"
unzip -p "$snapshot/$dump" | "${sql[@]}" "$EE_DB_C"
php "$restored/inc/cli.php" ops:relocate-uploads "$src" --apply | jq -e '.changed_paths >= 1' >/dev/null
php "$restored/inc/cli.php" ops:relocate-uploads "$src" --apply | jq -e '.changed_paths == 0' >/dev/null
php "$restored/tests/installation-fixture.php" check "$restored" "$state"
php "$restored/tests/payments.php" "--test-root=$restored" "--verify-state=$payment_state"
php "$restored/inc/cli.php" ops:health-check >"$work/restored-health.json"

# Manipulate an isolated copy of the snapshot, leaving the verified original intact.
mkdir "$work/corrupt"
cp "$snapshot/manifest.json" "$snapshot/$dump" "$snapshot/$files" "$work/corrupt/"
printf X >>"$work/corrupt/$files"
if php "$restored/inc/cli.php" ops:verify-snapshot "$work/corrupt"; then
    echo 'Corrupt archive passed verification' >&2
    exit 1
fi
echo 'PASS: installation, role boundaries, HTTP scopes, property changes, modules, payment reconciliation and independent restore.'
