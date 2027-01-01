#!/usr/bin/env bash
# @ee-align 257 | @ee-flow 11>3>8 | @ee-intent preserve site choices and stored records through the registration upgrade
# Disposable CI only. Run from the checkout with the private work directory used by release.sh.
set -Eeuo pipefail
umask 077
trap 'printf "Analytics upgrade verification failed at line %s\n" "$LINENO" >&2' ERR
work=$(realpath -e "${1:?Pass the CI work directory}")
[[ "$EE_DB_HOST" == 127.0.0.1 && "$EE_DB_D" =~ ^[a-zA-Z0-9_]+$ ]]
[[ "$EE_DB_D" != "$EE_DB_A" && "$EE_DB_D" != "$EE_DB_B" && "$EE_DB_D" != "$EE_DB_C" ]]
export MYSQL_PWD="$EE_DB_PASSWORD"
sql=(mariadb --host="$EE_DB_HOST" --user="$EE_DB_USER" --batch --skip-column-names "$EE_DB_D")
tables=$("${sql[@]}" -e 'SHOW TABLES')
[[ -z "$tables" ]]

tmp=$(mktemp -d "$work/analytics-upgrade.XXXXXXXX")
site="$tmp/site"
mkdir "$site" "$tmp/sessions"
git archive v6.2.2 -- . ':(exclude)inc/configuration.php' ':(exclude)uploads/**' ':(exclude)backups/**' | tar -xf - -C "$site"
php "$site/inc/cli.php" install:run --site-host=properties.test --canonical-scheme=http \
    --site-author=Test --site-email=admin@properties.test --admin-email=admin@properties.test \
    --db-host="$EE_DB_HOST" --db-name="$EE_DB_D" --db-user="$EE_DB_USER" --db-pass="$EE_DB_PASSWORD" \
    --proto-language=RU --content-langs=RU,EN --json >"$tmp/install.json"
php "$site/tests/installation-fixture.php" seed "$site" "$tmp/state.json"

# A site on 6.2.2 owns its optional choices. Keep those separate from registration consent.
cat >>"$site/custom/bootstrap.php" <<'PHP'

if (PHP_SAPI === 'cli-server') {
    header(($_COOKIE['site_choice'] ?? '') === 'denied' ? 'X-Existing-Choice: denied' : 'X-Existing-Choice: unknown');
}
PHP
cp "$site/inc/configuration.php" "$tmp/configuration.php"
cp "$site/custom/bootstrap.php" "$tmp/bootstrap.php"
cat >"$tmp/choices.php" <<'PHP'
<?php
use classes\plugins\SafeMySQL;
use classes\system\AnalyticsChoice;
use classes\system\LegalConsentService;
use classes\system\SysClass;
use classes\system\View;

chdir(__DIR__ . '/site');
define('PROJECT_ROOT_DIR', getcwd());
define('EE_CLI_RUN', true);
require 'inc/bootstrap.php';
ee_bootstrap_runtime();
if (ENV_DB_NAME !== getenv('EE_DB_D') || ENV_VERSION_CORE !== $argv[1]) {
    throw new RuntimeException('Unexpected fixture database or core version.');
}
$state = json_decode(file_get_contents(__DIR__ . '/state.json'), true, flags: JSON_THROW_ON_ERROR);
$user = $state['identity_user_id'];
$key = 'fixture.site.choices';
if ($argv[1] === '6.2.2') {
    $data = [
        'product' => false,
        'necessary' => true,
        'external' => ['a' => 'denied', 'b' => 'withdrawn', 'c' => 'granted'],
    ];
    SysClass::setOption($key, json_encode($data, JSON_THROW_ON_ERROR));
    LegalConsentService::updateUserConsents($user, ['privacy_policy_accepted' => 1, 'personal_data_consent_accepted' => 1]);
} else {
    // The CLI has no Router::delegate() to set the current view's folder.
    if (!defined('ENV_CONTROLLER_FOLDER')) {
        define('ENV_CONTROLLER_FOLDER', 'index');
    }
    $view = new View();
    $db = SafeMySQL::gi();
    $before = $db->getStats();
    $html = AnalyticsChoice::render($view, [], true);
    if (preg_replace('/<!--.*?-->/s', '', $html) !== '' || $before !== $db->getStats()) {
        throw new RuntimeException('An unconfigured choice produced markup or SQL.');
    }
}
$stored = SysClass::getOption($key);
$legal = LegalConsentService::getConsentStateByUserId($user);
if (!LegalConsentService::hasRequiredConsents($legal) || (isset($data) && json_decode($stored, true) !== $data)) {
    throw new RuntimeException('Could not verify existing consent records.');
}
file_put_contents(__DIR__ . '/' . $argv[1] . '.json', json_encode([$stored, $legal], JSON_THROW_ON_ERROR));
PHP
cat >"$tmp/router.php" <<'PHP'
<?php
$_GET['route'] = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: 'index';
require getcwd() . '/index.php';
PHP

start_server() {
    port=$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo parse_url("tcp://".stream_socket_get_name($s,false), PHP_URL_PORT);')
    (cd "$site" && exec php -d "session.save_path=$tmp/sessions" -S "127.0.0.1:$port" -t "$site" "$tmp/router.php") >"$tmp/http-$1.log" 2>&1 &
    server=$!
    trap 'kill "$server" 2>/dev/null || true' EXIT
}

request() {
    local route=$1 code
    shift
    code=$(curl -q --noproxy '*' -fsS --retry 4 --retry-connrefused --retry-delay 1 --max-time 10 \
        "$@" -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "http://127.0.0.1:$port$route")
    [[ "$code" == 200 ]]
    grep -Fq "/assets/js/core.js?v=$version" "$tmp/body"
    grep -iq '</html>' "$tmp/body"
    if grep -Eiq '(^Set-Cookie: site_choice=|@ee-|metrika/tag|mc\.yandex\.|<noscript|\bym\(|(Warning|Fatal error|Notice|Deprecated)(</b>)?:)' "$tmp/headers" "$tmp/body"; then
        printf 'Unexpected response or provider tag on %s (%s)\n' "$route" "$version" >&2
        exit 1
    fi
}

check_http() (
    version=$1
    start_server "$version"
    for route in / /show_login_form; do
        cookie=()
        expected=unknown
        if [[ "$route" == /show_login_form ]]; then
            cookie=(--cookie 'site_choice=denied')
            expected=denied
        fi
        request "$route" "${cookie[@]}"
        grep -iq "^X-Existing-Choice: $expected" "$tmp/headers"
        if grep -Eiq 'ee-?analytics|metrika' "$tmp/headers" "$tmp/body"; then
            printf 'Unexpected output with analytics disabled on %s (%s)\n' "$route" "$version" >&2
            exit 1
        fi
    done
)

# After the preservation checks, exercise the upgraded site with a private test-only hook.
check_cached_http() (
    version=$1
    sed -i "/^[[:space:]]*'ENV_CACHE' => /s/=> .*/=> 1,/" "$site/inc/configuration.php"
    php "$tmp/choices.php" "$version"
    cmp "$tmp/6.2.2.json" "$tmp/$version.json"
    cat >>"$site/custom/hooks.php" <<'PHP'

ee_add_custom_hook('C_afterGetStandardViews', static function (\classes\system\View $view): void {
    if (ENV_CONTROLLER_FOLDER !== 'index' || ENV_CONTROLLER_ACTION !== 'index') {
        return;
    }
    $revision = $_SERVER['HTTP_X_FIXTURE_REVISION'] ?? '';
    if (!ENV_CACHE || !in_array($revision, ['r1', 'r2', 'off', 'r3'], true)) {
        throw new RuntimeException('Invalid cache fixture.');
    }
    $view->set('fixtureRevision', $revision);
    $view->set('fixtureChoice', \classes\system\AnalyticsChoice::render($view, [
        'enabled' => $revision !== 'off', 'counterId' => 12345, 'scope' => 'public',
        'revision' => $revision, 'ttlDays' => 30, 'routes' => ['/' => '/home'],
    ], true));
});
PHP
    # v_index is cached. The top panel is the next dynamic block after the optional choice.
    cat >>"$site/app/index/views/v_index.php" <<'PHP'
<div data-first-render="<?= $fixtureRevision ?>"><?= $fixtureChoice ?></div>
PHP
    cat >>"$site/app/index/views/v_top_panel.php" <<'PHP'
<span data-live-panel="<?= $fixtureRevision ?>"></span>
PHP
    cat >"$tmp/check-cached.php" <<'PHP'
<?php
$html = file_get_contents(__DIR__ . '/body');
$revision = $argv[1];
if (substr_count($html, 'data-first-render="r1"') !== 1 || substr_count($html, 'data-live-panel="' . $revision . '"') !== 1) {
    throw new RuntimeException('Page was not reused or the next dynamic block shifted at ' . $revision);
}
if ($revision === 'off') {
    if (preg_match('/ee-?analytics/i', $html)) {
        throw new RuntimeException('Disabled choice leaked from the cache.');
    }
    exit;
}
if (substr_count($html, '/assets/js/ee-analytics-choice.js?') !== 1
    || !str_contains($html, '/assets/js/ee-analytics-choice.js?v=' . $argv[2] . '"')
    || substr_count($html, 'data-ee-analytics-controls') !== 1
    || preg_match_all('/data-ee-analytics-config="([^"]+)"/', $html, $matches) !== 1) {
    throw new RuntimeException('Missing or duplicated analytics block at ' . $revision);
}
$config = json_decode(html_entity_decode($matches[1][0], ENT_QUOTES, 'UTF-8'), true, flags: JSON_THROW_ON_ERROR);
if (($config['revision'] ?? null) !== $revision || ($config['enabled'] ?? null) !== true) {
    throw new RuntimeException('Stale analytics configuration at ' . $revision);
}
PHP
    start_server cached
    for revision in r1 r2 off r3; do
        request / -H "X-Fixture-Revision: $revision"
        php "$tmp/check-cached.php" "$revision" "$version"
    done
)

schema='SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION'
php "$tmp/choices.php" 6.2.2
check_http 6.2.2
php "$site/tests/installation-fixture.php" check "$site" "$tmp/state.json"
"${sql[@]}" -e "$schema" >"$tmp/schema-before"

# Install once. Check the original records and schema after each runtime delta.
upgrade_core() {
    local source_ref=$1 target_ref=$2 version=$3
    local -a core
    git diff --name-only -z --diff-filter=AM "$source_ref" "$target_ref" -- inc classes app assets layouts index.php error.php \
        ':(exclude)inc/configuration.php' >"$tmp/core"
    mapfile -d '' -t core <"$tmp/core"
    (( ${#core[@]} > 0 ))
    git archive "$target_ref" -- "${core[@]}" | tar -xf - -C "$site"
    cmp "$tmp/configuration.php" "$site/inc/configuration.php"
    cmp "$tmp/bootstrap.php" "$site/custom/bootstrap.php"
    check_http "$version"
    php "$site/tests/installation-fixture.php" check "$site" "$tmp/state.json"
    php "$tmp/choices.php" "$version"
    cmp "$tmp/6.2.2.json" "$tmp/$version.json"
    "${sql[@]}" -e "$schema" >"$tmp/schema-$version"
    cmp "$tmp/schema-before" "$tmp/schema-$version"
}

upgrade_core v6.2.2 v6.3.0 6.3.0
upgrade_core v6.3.0 v6.3.1 6.3.1
upgrade_core v6.3.1 HEAD 6.4.0
check_cached_http 6.4.0
echo 'Analytics upgrade 6.2.2 -> 6.3.0 -> 6.3.1 -> 6.4.0 OK'
