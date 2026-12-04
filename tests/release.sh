#!/usr/bin/env bash
# @ee-align 257 | @ee-flow 11>3>8
# Run only on disposable installations. source = installed predecessor, target = fresh current version.
set -Eeuo pipefail
umask 077
work=$(realpath "$1")
bundle=$(realpath "$2")
src="$work/source"
target="$work/target"
restored="$work/recovered"
state="$work/upgrade-state.json"
report_failure() {
    printf 'Release verification failed at line %s\n' "$1" >&2
    for report in "$work/health.json" "$work/restored-health.json"; do
        if [[ -s "$report" ]]; then
            jq -c '{success, alerts_summary, alerts: [.alerts[]? | select(.severity=="critical") | {title, message}]}' "$report" >&2 || true
        fi
    done
}
trap 'report_failure "$LINENO"' ERR
test -f "$src/inc/configuration.php" && test -f "$target/tests/upgrade-fixture.php"
test ! -e "$state"
test -d "$restored" && test -z "$(ls -A "$restored")"
export MYSQL_PWD="$EE_DB_PASSWORD"
sql=(mariadb --host="${EE_DB_HOST:-localhost}" --user="$EE_DB_USER" --batch --skip-column-names)
test "$EE_DB_A" != "$EE_DB_C" && test "$EE_DB_B" != "$EE_DB_C" && test "$EE_DB_A" != "$EE_DB_B"
test "$("${sql[@]}" "$EE_DB_C" -e 'SHOW TABLES')" = ''
php "$target/tests/upgrade-fixture.php" seed "$src" "$state"
# All HTTP checks share one loopback address in disposable CI.
sed -i -E -e "/^[[:space:]]*'ENV_GUARD_RATE_LIMIT_WRITE_COUNT' => /s/[0-9]+,$/100,/" \
    -e "/^[[:space:]]*'ENV_GUARD_RATE_LIMIT_GET_COUNT' => /s/[0-9]+,$/200,/" "$src/inc/configuration.php"
php -r '$c=require $argv[1]; exit($c["ENV_GUARD_RATE_LIMIT_WRITE_COUNT"]===100 && $c["ENV_GUARD_RATE_LIMIT_GET_COUNT"]===200 ? 0 : 1);' "$src/inc/configuration.php"
config_sha=$(sha256sum "$src/inc/configuration.php")
tar -xzf "$bundle" -C "$src" --exclude='inc/configuration.php' --exclude='./inc/configuration.php' --exclude='uploads/*' --exclude='backups/*'
test "$(sha256sum "$src/inc/configuration.php")" = "$config_sha"
port=$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo parse_url("tcp://".stream_socket_get_name($s,false), PHP_URL_PORT);')
url="http://127.0.0.1:$port"
mkdir -p "$work/sessions"
(cd "$src" && exec php -d "session.save_path=$work/sessions" -S "127.0.0.1:$port" -t "$src" "$src/index.php") >"$work/http.log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
for ((i=0;i<50;i++)); do
    if curl --noproxy '*' -s -o /dev/null "$url/"; then break; fi
    sleep 0.1
done
php "$src/tests/api-keys.php" "--base-url=$url" --legacy
upgrade() { php "$src/inc/cli.php" ops:upgrade "$@"; }
upgrade | jq -e '.pending == ["api_key_scopes", "payments"]' >/dev/null
# Simulate process failure after auto-committed DDL and before the revision is recorded.
"${sql[@]}" "$EE_DB_A" <<'SQL'
DELIMITER |
CREATE TRIGGER ee_release_interrupt BEFORE INSERT ON ee_global_options FOR EACH ROW
BEGIN
    IF NEW.option_key = 'ee.schema_revision' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'release test interruption'; END IF;
END|
DELIMITER ;
SQL
if upgrade --apply >"$work/interruption.log" 2>&1; then
    echo 'Upgrade reported success after a failed revision write' >&2
    exit 1
fi
"${sql[@]}" "$EE_DB_A" -e 'DROP TRIGGER ee_release_interrupt'
test -n "$("${sql[@]}" "$EE_DB_A" -e "SHOW COLUMNS FROM ee_user_api_keys LIKE 'access_scope'")"
upgrade | jq -e '.revision == "0" and .pending == ["api_key_scopes", "payments"]' >/dev/null
upgrade --apply | jq -e '.revision == "2" and .applied == ["api_key_scopes", "payments"]' >/dev/null
upgrade --apply | jq -e '.pending == [] and .applied == []' >/dev/null
php "$src/tests/upgrade-fixture.php" check "$src" "$state"
php "$src/tests/api-keys.php" "--base-url=$url" "--fixture=$state"
php "$src/tests/auth-identity.php" "--test-root=$src" "--base-url=$url"
php -d "session.save_path=$work/sessions" "$src/tests/auth-identity.php" "--test-root=$src" --with-secret
php "$src/tests/auth-providers.php"
php "$src/tests/category-groups.php" "--test-root=$src"
php "$src/tests/payments.php" "--test-root=$src"
php "$src/tests/manager-access.php" "--base-url=$url"
php "$src/tests/content-fields.php"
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
php "$restored/tests/upgrade-fixture.php" check "$restored" "$state"
php "$restored/inc/cli.php" ops:health-check >"$work/restored-health.json"

# Manipulate an isolated copy of the snapshot, leaving the verified original intact.
mkdir "$work/corrupt"
cp "$snapshot/manifest.json" "$snapshot/$dump" "$snapshot/$files" "$work/corrupt/"
printf X >>"$work/corrupt/$files"
if php "$restored/inc/cli.php" ops:verify-snapshot "$work/corrupt"; then
    echo 'Corrupt archive passed verification' >&2
    exit 1
fi
echo 'PASS: upgrade, retry, HTTP scopes, property PATCH, portable model, health exit codes and independent restore.'
