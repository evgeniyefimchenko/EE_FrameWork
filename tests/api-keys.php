<?php

use classes\plugins\SafeMySQL;
use classes\system\ApiKeyService;
use classes\system\Constants;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent verify schema access and independent revocation over HTTP
// Run against a disposable installation with its own loopback HTTP server.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['base-url:', 'fixture:']);
$baseUrl = rtrim((string) ($options['base-url'] ?? ''), '/');
if (!preg_match('~^http://127\.0\.0\.1:[0-9]{1,5}$~D', $baseUrl)) {
    fwrite(STDERR, "Usage: php tests/api-keys.php --base-url=http://127.0.0.1:PORT [--fixture=/private/state.json]\n");
    exit(2);
}

define('EE_CLI_RUN', true);
define('PROJECT_ROOT_DIR', dirname(__DIR__));
chdir(PROJECT_ROOT_DIR);
require_once PROJECT_ROOT_DIR . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function checkKey(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function checkHttp(string $base, string $key, string $method, string $path, array $params, int $status, string $code, ?array $payload = null,
    ?string $ifMatch = null, ?string &$etag = null): array {
    $route = 'api/v1/' . $path;
    // The route query reproduces the rewrite used by Apache/nginx on the PHP development server.
    $url = $base . '/' . $route . '?' . http_build_query(['route' => $route] + $params);
    $request = curl_init($url);
    $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    if ($ifMatch !== null) {
        $headers[] = 'If-Match: ' . $ifMatch;
    }
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($request, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    }
    $etag = null;
    curl_setopt_array($request, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_USERAGENT => 'EE-Framework-Release-Check/1',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_PROXY => '',
        CURLOPT_HEADERFUNCTION => static function (CurlHandle $curl, string $line) use (&$etag): int {
            if (str_starts_with(strtolower($line), 'etag:')) {
                $etag = trim(substr($line, 5));
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($request);
    checkKey(!str_contains((string) $body, '@ee-'), "Source annotation in $method $route.");
    $httpStatus = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $json = is_string($body) ? json_decode($body, true) : null;
    $actualCode = is_array($json) ? ($json['code'] ?? 'missing') : 'non_json';
    checkKey($httpStatus === $status && $actualCode === $code, "$method $path expected $status/$code, got $httpStatus/$actualCode");
    return $json;
}

function checkCardPatch(string $base, string $key, string $readKey, string $fixture): void {
    $state = json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
    $card = $state['cards'][0];
    checkKey($card['attachment'] === (string) $state['file_id'] && $state['file_id'] > 0, 'Fixture card must have a linked file.');
    $route = 'pages/id/' . $card['page_id'];
    $params = ['language_code' => $state['language']];
    $address = ['property_id' => $state['properties']['card']['property_id'], 'set_id' => $state['set_id']];
    $payload = static fn(array $fields) => ['properties' => [$address + ['fields' => $fields]]];
    $stored = static function () use ($card, $params, $address): array {
        $json = SafeMySQL::gi()->getOne(
            "SELECT property_values FROM ?n WHERE value_id = ?i AND entity_id = ?i AND entity_type = 'page' AND set_id = ?i AND property_id = ?i AND language_code = ?s",
            Constants::PROPERTY_VALUES_TABLE, $card['value_id'], $card['page_id'], $address['set_id'], $address['property_id'], $params['language_code']
        );
        checkKey(is_string($json), 'Fixture value row is missing from this installation.');
        return array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'value', 'uid');
    };
    $assertCard = static function (array $response, string $sku) use ($card, $address, $stored): void {
        checkKey((int) $response['data']['entity']['page_id'] === $card['page_id'], 'HTTP returned a different page.');
        $matches = array_filter($response['data']['properties'], static fn($row) =>
            $row['property_id'] === $address['property_id'] && $row['set_id'] === $address['set_id']);
        checkKey(count($matches) === 1, 'HTTP returned a different property assignment.');
        $fields = array_column(reset($matches)['fields'], 'value', 'uid');
        foreach ([$fields, $stored()] as $actual) {
            checkKey(($actual['sku'] ?? null) === $sku && ($actual['attachment'] ?? null) === $card['attachment'], 'SKU or linked file differs from the expected value.');
        }
    };

    $assertCard(checkHttp($base, $readKey, 'GET', $route, $params, 200, 'ok', etag: $initialTag), $card['sku']);
    checkKey(is_string($initialTag) && preg_match('/^"[a-f0-9]{64}"$/D', $initialTag), 'Card read did not return a strong ETag.');
    $collection = $params + ['category_id' => $state['catalog_id']];
    $schema = checkHttp($base, $readKey, 'GET', 'pages/schema', $collection, 200, 'ok')['data']['properties'];
    $matches = array_filter($schema, static fn($row) => $row['property_id'] === $address['property_id'] && $row['set_id'] === $address['set_id']);
    $definition = reset($matches);
    checkKey(!empty($definition['property_key']) && !empty($definition['set_key']), 'Portable property keys missing from schema.');
    $keys = ['set_key' => $definition['set_key'], 'property_key' => $definition['property_key']];
    $sku = '00123';
    $createdId = 0;
    try {
        $fields = ['fields' => [['uid' => 'sku', 'value' => $sku]]];
        $updated = checkHttp($base, $key, 'PATCH', $route, $params, 200, 'ok', ['properties' => [$keys + $fields]], $initialTag, $patchedTag);
        checkKey(is_string($patchedTag) && $patchedTag !== $initialTag, 'Successful PATCH did not return a new ETag.');
        $assertCard($updated, $sku);
        $overlap = $payload([['uid' => 'sku', 'value' => 'stale-write']]);
        checkHttp($base, $key, 'PATCH', $route, $params, 412, 'precondition_failed', $overlap, $initialTag);
        checkHttp($base, $key, 'PUT', $route, $params, 412, 'precondition_failed', $overlap, $initialTag);
        checkKey($stored()['sku'] === $sku, 'A stale client overwrote the current field.');
        $properties = SysClass::getModelObject('admin', 'm_properties');
        checkKey($properties !== false, 'Property editor unavailable.');
        $edited = $properties->updatePropertiesValueEntities($address + [
            'entity_id' => $card['page_id'], 'entity_type' => 'page',
            'fields' => [['uid' => 'sku', 'type' => 'text', 'value' => 'catalog-edit'],
                ['uid' => 'attachment', 'type' => 'file', 'value' => $card['attachment']]],
        ], $state['language']);
        checkKey($edited->isSuccess(), 'The property editor could not update the fixture.');
        checkHttp($base, $key, 'PATCH', $route, $params, 412, 'precondition_failed', $overlap, $patchedTag);
        $assertCard(checkHttp($base, $readKey, 'GET', $route, $params, 200, 'ok', etag: $editedTag), 'catalog-edit');
        checkKey(is_string($editedTag) && $editedTag !== $patchedTag, 'A model edit did not change the ETag.');
        $assertCard(checkHttp($base, $key, 'PUT', $route, $params, 200, 'ok', ['properties' => [$keys + $fields]], $editedTag), $sku);
        $search = $collection + $keys + ['field_uid' => 'sku'];
        $found = checkHttp($base, $readKey, 'GET', 'pages', $search + ['value' => $sku], 200, 'ok')['data'];
        checkKey(array_column($found['items'], 'page_id') === [$card['page_id']], 'Exact SKU lookup returned the wrong cards.');
        $missing = checkHttp($base, $readKey, 'GET', 'pages', $search + ['value' => '123'], 200, 'ok');
        checkKey($missing['data']['items'] === [], 'Search discarded leading zeroes.');
        checkHttp($base, $readKey, 'GET', 'pages', $collection + $keys + ['field_uid' => 'attachment', 'value' => '1'], 422, 'validation_error');
        checkHttp($base, $readKey, 'GET', 'pages', ['category_id' => $state['catalog_id']], 422, 'validation_error');
        $first = checkHttp($base, $readKey, 'GET', 'pages', $collection + ['limit' => 1], 200, 'ok')['data'];
        $next = checkHttp($base, $readKey, 'GET', 'pages', $collection + ['limit' => 1, 'after_id' => $first['next_after_id']], 200, 'ok')['data'];
        checkKey(array_column($first['items'], 'page_id') === [$card['page_id']] &&
            array_column($next['items'], 'page_id') === [$state['cards'][1]['page_id']] && $next['next_after_id'] === null, 'Unstable collection cursor.');
        $categoryParams = $params + ['type_id' => $state['category_type_id']];
        $categories = checkHttp($base, $readKey, 'GET', 'categories', $categoryParams, 200, 'ok')['data']['items'];
        checkKey(array_column($categories, 'category_id') === [$state['storage_id'], $state['catalog_id']], 'Category list did not return this type and language.');
        $created = checkHttp($base, $key, 'POST', 'pages', $params, 201, 'ok', [
            'page' => ['category_id' => $state['catalog_id'], 'title' => 'api-key-test-' . bin2hex(random_bytes(6))],
            'properties' => [$keys + ['fields' => [['uid' => 'sku', 'value' => 'test-create']]]],
        ])['data'];
        $createdId = (int) $created['entity']['page_id'];
        $createdFields = array_column($created['properties'], 'fields', 'property_key');
        checkKey((array_column($createdFields[$keys['property_key']], 'value', 'uid')['sku'] ?? null) === 'test-create', 'POST did not store the field addressed by portable keys.');
        $assertCard(checkHttp($base, $key, 'PUT', $route, $params, 200, 'ok', ['properties' => [$address + $keys + $fields]]), $sku);
        checkHttp($base, $key, 'PATCH', $route, $params, 422, 'validation_error', ['properties' => [$keys + ['set_id' => $address['set_id'] + 100] + $fields]]);
        checkHttp($base, $key, 'PATCH', $route, ['language_code' => 'UNKNOWN'], 422, 'validation_error', $payload([['uid' => 'sku', 'value' => 'invalid-language']]));
        $invalid = checkHttp($base, $key, 'PATCH', $route, $params, 422, 'validation_error', $payload([
            ['uid' => 'sku', 'value' => $sku . '-invalid'], ['uid' => 'unknown', 'value' => 'x'],
        ]));
        checkKey(($invalid['context']['uid'] ?? '') === 'unknown', 'HTTP failed to identify the invalid field.');
        $assertCard(checkHttp($base, $key, 'GET', $route, $params, 200, 'ok'), $sku);
    } finally {
        if ($createdId > 0) {
            $deleted = SysClass::getModelObject('admin', 'm_pages')->deletePage($createdId);
            checkKey($deleted->isSuccess(), 'Could not remove the test page.');
        }
        $restored = checkHttp($base, $key, 'PATCH', $route, $params, 200, 'ok', $payload([
            ['uid' => 'sku', 'value' => $card['sku']], ['uid' => 'attachment', 'value' => $card['attachment']],
        ]));
        $assertCard($restored, $card['sku']);
    }
}

$db = SafeMySQL::gi();
$owner = (int) $db->getOne('SELECT user_id FROM ?n WHERE user_role = ?i AND active = 2 AND deleted = 0 LIMIT 1', Constants::USERS_TABLE, Constants::ADMIN);
checkKey($owner > 0, 'Install an active administrator for this test.');
$label = 'api-keys-test-' . bin2hex(random_bytes(12));
$fixtureEmail = $label . '@example.invalid';
$fixtureUser = 0;
$exitCode = 0;
try {
    $writer = ApiKeyService::generateForUser($owner, $label, ApiKeyService::CONTENT_WRITE);
    $reader = ApiKeyService::generateForUser($owner, $label, ApiKeyService::CONTENT_READ);
    $writeKey = $writer['api_key'];
    if (isset($options['fixture'])) {
        checkCardPatch($baseUrl, $writeKey, $reader['api_key'], $options['fixture']);
    }
    $type = $db->getRow('SELECT type_id, language_code FROM ?n ORDER BY type_id LIMIT 1', Constants::CATEGORIES_TYPES_TABLE);
    checkKey((bool) $type, 'Create a category type on this test installation.');
    $schemaParams = ['type_id' => $type['type_id'], 'language_code' => $type['language_code']];
    $agent = ApiKeyService::generateForUser($owner, $label, ApiKeyService::SCHEMA_READ);
    $second = ApiKeyService::generateForUser($owner, $label, ApiKeyService::SCHEMA_READ);
    $agentId = (int) $agent['api_key_id'];
    $key = $agent['api_key'];
    $listed = array_map('intval', array_column(ApiKeyService::getActiveKeysForUser($owner), 'api_key_id'));
    checkKey(!array_diff([$writer['api_key_id'], $agentId, $second['api_key_id']], $listed), 'Issuing a key removed an existing key.');
    checkKey(!ApiKeyService::revokeForUser(0, $agentId), 'A different owner could revoke a key.');
    $schema = checkHttp($baseUrl, $key, 'GET', 'categories/schema', $schemaParams, 200, 'ok');
    checkKey(isset($schema['data']['properties']), 'Schema response is missing properties.');
    checkHttp($baseUrl, $key, 'GET', 'pages/schema', [], 422, 'validation_error');
    checkHttp($baseUrl, $reader['api_key'], 'GET', 'categories/schema', $schemaParams, 200, 'ok');
    foreach (['pages', 'categories'] as $entity) {
        checkHttp($baseUrl, $key, 'GET', $entity, [], 403, 'api_scope_forbidden');
        checkHttp($baseUrl, $reader['api_key'], 'PATCH', "$entity/id/1", [], 403, 'api_scope_forbidden');
        checkHttp($baseUrl, $reader['api_key'], 'POST', $entity, [], 403, 'api_scope_forbidden');
        checkHttp($baseUrl, $key, 'GET', "$entity/id/1", [], 403, 'api_scope_forbidden');
        checkHttp($baseUrl, $key, 'POST', $entity, [], 403, 'api_scope_forbidden');
        checkHttp($baseUrl, $key, 'PUT', "$entity/id/1", [], 403, 'api_scope_forbidden');
        checkHttp($baseUrl, $key, 'PATCH', "$entity/id/1", [], 403, 'api_scope_forbidden');
        checkHttp($baseUrl, $key, 'POST', "$entity/schema", [], 403, 'api_scope_forbidden');
    }
    checkKey(ApiKeyService::revokeForUser($owner, $agentId), 'Owner could not revoke the selected key.');
    checkKey(!ApiKeyService::revokeForUser($owner, $agentId), 'Revoking an inactive key reported a second update.');
    checkHttp($baseUrl, $key, 'GET', 'categories/schema', $schemaParams, 401, 'api_key_invalid');
    checkHttp($baseUrl, $second['api_key'], 'GET', 'categories/schema', $schemaParams, 200, 'ok');
    checkHttp($baseUrl, $writeKey, 'PATCH', 'pages/id/0', [], 422, 'missing_entity_id');
    $db->query('INSERT INTO ?n SET ?u', Constants::USERS_TABLE, [
        'email' => $fixtureEmail, 'name' => $label, 'pwd' => '*', 'user_role' => Constants::USER, 'active' => 2, 'comment' => '',
    ]);
    $fixtureUser = (int) $db->insertId();
    try {
        ApiKeyService::generateForUser($fixtureUser, $label, ApiKeyService::SCHEMA_READ);
        throw new RuntimeException('Issuing a key for a non-admin must fail.');
    } catch (DomainException $e) {
        // The account also takes over a test key below to emulate a role change after issuance.
    }
    $db->query('UPDATE ?n SET user_id = ?i WHERE api_key_id = ?i', Constants::USERS_API_KEYS_TABLE, $fixtureUser, $second['api_key_id']);
    checkHttp($baseUrl, $second['api_key'], 'GET', 'categories/schema', $schemaParams, 403, 'api_role_forbidden');
    $db->query('UPDATE ?n SET active = 3 WHERE user_id = ?i', Constants::USERS_TABLE, $fixtureUser);
    checkHttp($baseUrl, $second['api_key'], 'GET', 'categories/schema', $schemaParams, 403, 'api_user_inactive');
    $db->query('UPDATE ?n SET deleted = 1 WHERE user_id = ?i', Constants::USERS_TABLE, $fixtureUser);
    checkHttp($baseUrl, $second['api_key'], 'GET', 'categories/schema', $schemaParams, 401, 'api_key_invalid');
    echo "Scoped API key checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    $db->query('DELETE FROM ?n WHERE user_id = ?i AND label = ?s', Constants::USERS_API_KEYS_TABLE, $owner, $label);
    if ($fixtureUser) {
        $db->query('DELETE FROM ?n WHERE user_id = ?i AND email = ?s', Constants::USERS_TABLE, $fixtureUser, $fixtureEmail);
    }
}
exit($exitCode);
