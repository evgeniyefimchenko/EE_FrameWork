<?php

use classes\plugins\SafeMySQL;
use classes\system\CronAgentRegistry;
use classes\system\PaymentSchema;
use classes\system\PaymentService;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 | @ee-intent exercise settled payments, retries and refunds without network access
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['test-root:', 'snapshot-state:', 'verify-state:']);
$root = realpath($options['test-root'] ?? '');
if (empty($options['test-root']) || !$root || !is_file($root . '/inc/configuration.php') || isset($options['snapshot-state'], $options['verify-state'])) {
    fwrite(STDERR, "Usage: php payments.php --test-root=/path/to/disposable/installation [--snapshot-state=file | --verify-state=file]\n");
    exit(2);
}
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectPayment(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = SafeMySQL::gi();
$objectId = bin2hex(random_bytes(12));
$yRemote = 'fixture-' . $objectId;
$yRemoteRefund = 'refund-' . $objectId;
$tRemote = (string) random_int(1000000000, 999999999999);
$keepPaymentId = null;
$originalOptions = [];
$yPaid = false;
$tPaid = false;
$yRefunded = 0;
$tRefunded = 0;
$bankRefundKey = null;
$bankRefundPosts = 0;
$yCreates = 0;
$tCreates = 0;
$yReference = '';
$tReference = '';
$lostRefundResponse = true;
$yUnavailable = false;
$refundPosts = 0;
$refundResponses = [];
$transport = static function ($url,$method,$raw,$headers) use (&$yPaid,&$tPaid,&$yRefunded,&$tRefunded,&$yCreates,&$tCreates,
    &$yReference,&$tReference,&$lostRefundResponse,&$refundResponses,&$refundPosts,&$yUnavailable,&$bankRefundKey,&$bankRefundPosts,
    $yRemote,$yRemoteRefund,$tRemote): string {
    $host = parse_url($url, PHP_URL_HOST);
    $path = parse_url($url, PHP_URL_PATH);
    $body = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    if ($host === 'api.yookassa.ru') {
        expectPayment(in_array('Authorization: Basic ' . base64_encode('fixture-shop:fixture-secret'), $headers, true), 'Incorrect shop profile');
        if ($path === '/v3/me') {
            return '{"account_id":"fixture-shop","test":true}';
        }
        if ($path === '/v3/refunds' && $method === 'POST') {
            ++$refundPosts;
            $keyHeader = array_values(array_filter($headers, static fn($header) => str_starts_with($header, 'Idempotence-Key: ')))[0] ?? '';
            expectPayment($keyHeader !== '', 'Missing refund idempotency header');
            if (!isset($refundResponses[$keyHeader])) {
                expectPayment($body['payment_id'] === $yRemote && $body['amount']['value'] === '2.50', 'Invalid refund request');
                $yRefunded += 250;
                $refundResponses[$keyHeader] = ['id' => $yRemoteRefund,'payment_id' => $yRemote,'status' => 'succeeded',
                    'amount' => $body['amount'], 'description' => $body['description']];
            }
            if ($lostRefundResponse) {
                $lostRefundResponse = false;
                throw new RuntimeException('Fixture connection interruption.');
            }
            return json_encode($refundResponses[$keyHeader], JSON_THROW_ON_ERROR);
        }
        if ($path === '/v3/refunds' && $method === 'GET') {
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
            expectPayment(($query['payment_id'] ?? '') === $yRemote, 'Refund lookup used the wrong payment');
            return json_encode(['items' => array_values($refundResponses)], JSON_THROW_ON_ERROR);
        }
        if ($path === '/v3/refunds/' . $yRemoteRefund) {
            return json_encode(reset($refundResponses), JSON_THROW_ON_ERROR);
        }
        if ($path === '/v3/payments') {
            expectPayment($method === 'POST' && $body['amount'] === ['value' => '10.05','currency' => 'RUB'], 'Invalid payment amount');
            $yReference = $body['metadata']['ee_payment'];
            ++$yCreates;
        } else {
            expectPayment($path === '/v3/payments/' . $yRemote && $method === 'GET', 'Unexpected YooKassa request');
            if ($yUnavailable) {
                throw new RuntimeException('Fixture service unavailable.');
            }
        }
        return json_encode(['id' => $yRemote, 'recipient' => ['account_id' => 'fixture-shop'], 'test' => true,
            'metadata' => ['ee_payment' => $yReference], 'amount' => ['value' => '10.05', 'currency' => 'RUB'],
            'refunded_amount' => ['value' => sprintf('%d.%02d', intdiv($yRefunded,100), $yRefunded % 100), 'currency' => 'RUB'],
            'paid' => $yPaid, 'status' => $yPaid ? 'succeeded' : 'pending',
            'confirmation' => ['confirmation_url' => 'https://checkout.example.test/1']], JSON_THROW_ON_ERROR);
    }
    expectPayment($host === 'rest-api-test.tinkoff.ru' && $method === 'POST', 'Unexpected network destination');
    $signature = $body['Token'];
    $signed = $body;
    unset($signed['Token']);
    $signed['Password'] = 'fixture-password';
    ksort($signed, SORT_STRING);
    expectPayment($signature === hash('sha256', implode('', $signed)) && $body['TerminalKey'] === 'fixture-terminal', 'Incorrect terminal signature');
    $response = ['TerminalKey' => 'fixture-terminal', 'Success' => true, 'ErrorCode' => '0', 'PaymentId' => $tRemote];
    if ($path === '/v2/Init') {
        expectPayment($body['PayType'] === 'O' && $body['Amount'] === 1100, 'Invalid T-Bank init');
        $tReference = $body['OrderId'];
        $response['PaymentURL'] = 'https://checkout.example.test/2';
        ++$tCreates;
    } elseif ($path === '/v2/Cancel') {
        expectPayment($body['Amount'] === 1100 && strlen($body['ExternalRequestId']) <= 30, 'Invalid bank refund');
        ++$bankRefundPosts;
        if ($bankRefundKey === null) {
            $bankRefundKey = $body['ExternalRequestId'];
            $tRefunded = 1100;
            throw new RuntimeException('Fixture bank refund response interrupted.');
        }
        expectPayment($bankRefundKey === $body['ExternalRequestId'], 'Bank refund retry changed ExternalRequestId');
        $response['OriginalAmount'] = 1100;
        $response['NewAmount'] = 0;
    } else {
        expectPayment($path === '/v2/GetState' && $body['PaymentId'] === $tRemote, 'Unexpected T-Bank request');
    }
    return json_encode($response + ['OrderId' => $tReference,'Amount' => 1100 - $tRefunded,
        'Status' => $tRefunded ? 'REFUNDED' : ($tPaid ? 'CONFIRMED' : 'NEW')], JSON_THROW_ON_ERROR);
};

try {
    foreach (['yookassa','tbank'] as $name) {
        foreach (['payments.' . $name . '.enabled' => '1', 'payments.' . $name . '.mode' => 'test',
            'integration.secret.payments.' . $name . '.test' => null] as $key => $value) {
            $originalOptions[$key] = SysClass::getOption($key);
            $value === null ? SysClass::deleteOption($key) : SysClass::setOption($key,$value);
        }
    }
    foreach (['EE_YOOKASSA_TEST=1','EE_YOOKASSA_SHOP_ID=fixture-shop','EE_YOOKASSA_SECRET_KEY=fixture-secret',
        'EE_TBANK_TEST=1','EE_TBANK_TERMINAL_KEY=fixture-terminal','EE_TBANK_PASSWORD=fixture-password'] as $entry) {
        putenv($entry);
    }
    $service = new PaymentService($transport);
    $url = rtrim(ENV_URL_SITE,'/') . '/complete';
    if (isset($options['verify-state'])) {
        $state = json_decode(file_get_contents($options['verify-state']), true, flags: JSON_THROW_ON_ERROR);
        $read = new PaymentService(static fn() => throw new LogicException('Replaying a restored operation contacted a gateway'));
        $saved = $read->getPayment($state['payment_id']);
        expectPayment($saved && $saved['object_type'] === 'fixture' && $saved['object_id'] === $state['object_id']
            && $saved['mode'] === 'test' && $saved['provider'] === 'yookassa' && $saved['status'] === 'succeeded'
            && $saved['remote_id'] === $state['remote_id'] && (int) $saved['amount_minor'] === 1005
            && (int) $saved['refunded_minor'] === 250, 'Restored payment identity or balance changed');
        $history = $read->history($state['payment_id']);
        $settlements = array_values(array_filter($history['events'], static fn($e) => $e['event_type'] === 'payment.succeeded'));
        expectPayment(count($settlements) === 1 && (int) $settlements[0]['event_id'] === $state['event_id'], 'Restored settlement event changed');
        expectPayment(count($history['refunds']) === 1 && (int) $history['refunds'][0]['refund_id'] === $state['refund_id']
            && $history['refunds'][0]['status'] === 'succeeded' && (int) $history['refunds'][0]['amount_minor'] === 250, 'Restored refund changed');
        $replay = $read->createPayment('yookassa','fixture',$state['object_id'],1005,$state['object_id'] . 'yookassa','Test',$saved['return_url']);
        $replayRefund = $read->refund($state['payment_id'],250,'fixture-refund');
        expectPayment((int) $replay['payment_id'] === $state['payment_id'] && (int) $replayRefund['refund_id'] === $state['refund_id']
            && $history === $read->history($state['payment_id']), 'Replaying a restored request changed its ledger');
        echo "Restored payment, refund and settlement event OK\n";
        return;
    }
    $start = fn($provider,$amount) => $service->createPayment($provider,'fixture',$objectId,$amount,$objectId . $provider,'Test',$url);
    expectPayment($service->testConnection('yookassa')['ok'] === true && $service->testConnection('tbank')['supported'] === false, 'Invalid probe');
    $yp = $start('yookassa',1005);
    $tp = $start('tbank',1100);
    expectPayment($start('yookassa',1005)['payment_id'] === $yp['payment_id'] && $yCreates === 1 && $tCreates === 1, 'Duplicate checkout');
    expectPayment($yp['status'] === 'pending' && $tp['mode'] === 'test' && $yp['currency'] === 'RUB', 'Invalid initial payment');
    try {
        $start('yookassa',1006);
        throw new RuntimeException('Reused payment key accepted a changed amount');
    } catch (DomainException) {}
    $yPaid = true;
    $id = (int) $yp['payment_id'];
    $db->query('UPDATE ?n SET created_at=NOW()-INTERVAL 3 DAY, verified_at=NOW()-INTERVAL 3 DAY WHERE payment_id=?i', PaymentSchema::PAYMENTS,$id);
    $yUnavailable = true;
    $failed = $service->reconcileDue();
    expectPayment($failed['failed'] === 1 && $service->reconcileDue()['checked'] === 0, 'Reconciliation did not back off');
    expectPayment($service->reconciliationHealth()['failed_old'] >= 1, 'Health missed a stale failing payment');
    $yUnavailable = false;
    $db->query('UPDATE ?n SET reconcile_at=NOW()-INTERVAL 1 SECOND WHERE payment_id=?i', PaymentSchema::PAYMENTS,$id);
    expectPayment($service->reconcileDue()['settled'] === 1 && $service->getPayment($id)['status'] === 'succeeded', 'Payment was not settled without a webhook');
    expectPayment($service->reconcileDue()['checked'] === 0 && $yCreates === 1, 'Settled payment was dispatched again');
    expectPayment(isset(CronAgentRegistry::getAutoCreatedDefaultAgents()['payments.reconcile']), 'Payment scheduler missing');
    $yEvent = ['type' => 'notification','event' => 'payment.succeeded','object' => ['id' => $yRemote,'metadata' => ['ee_payment' => $yReference]]];
    $service->notify('yookassa',$yEvent);
    $service->notify('yookassa',$yEvent);
    $events = array_column($service->history($id)['events'],'event_type');
    expectPayment(count(array_keys($events,'payment.succeeded',true)) === 1, 'Duplicate settlement event');
    try {
        $service->refund($id,250,'fixture-refund');
        throw new LogicException('Expected fixture interruption');
    } catch (RuntimeException $error) {
        expectPayment($error->getMessage() === 'Fixture connection interruption.', 'Unexpected failure during uncertain refund');
    }
    $refund = $service->history($id)['refunds'][0];
    $db->query('UPDATE ?n SET created_at=NOW()-INTERVAL 2 HOUR WHERE refund_id=?i', PaymentSchema::REFUNDS,$refund['refund_id']);
    expectPayment($service->reconciliationHealth()['stale_refunds'] >= 1, 'Missing stale refund alert');
    expectPayment($refund['status'] === 'pending' && $service->reconcileDue()['settled'] === 1 && $refundPosts === 1, 'Read-only refund recovery failed');
    expectPayment($service->retryRefund((int) $refund['refund_id'])['status'] === 'succeeded' && $refundPosts === 1, 'Recovered refund was resubmitted');
    $service->notify('yookassa',['type' => 'notification','event' => 'refund.succeeded','object' => ['id' => $yRemoteRefund,'payment_id' => $yRemote]]);
    expectPayment($yRefunded === 250 && (int) $service->getPayment($id)['refunded_minor'] === 250, 'Refund was counted twice');
    try {
        $service->refund($id,756,'over-refund');
        throw new RuntimeException('Accepted a refund exceeding available balance');
    } catch (DomainException) {}
    $tPaid = true;
    $tEvent = ['TerminalKey' => 'fixture-terminal','OrderId' => $tReference,'PaymentId' => $tRemote,'Success' => true,'Status' => 'CONFIRMED','Amount' => 1100];
    $signed = $tEvent + ['Password' => 'fixture-password'];
    $signed['Success'] = 'true';
    ksort($signed, SORT_STRING);
    $tEvent['Token'] = hash('sha256',implode('', $signed));
    $service->notify('tbank',$tEvent);
    $tid = (int) $tp['payment_id'];
    expectPayment($service->getPayment($tid)['status'] === 'succeeded', 'T-Bank webhook not reconciled');
    try {
        $service->refund($tid,1100,'full');
        throw new LogicException('Expected bank fixture interruption');
    } catch (RuntimeException $error) {
        expectPayment($error->getMessage() === 'Fixture bank refund response interrupted.', 'Unexpected bank refund failure');
    }
    $tRefund = $service->history($tid)['refunds'][0];
    $db->query('UPDATE ?n SET created_at=NOW()-INTERVAL 6 MINUTE WHERE refund_id=?i', PaymentSchema::REFUNDS,$tRefund['refund_id']);
    expectPayment($service->reconcileDue()['settled'] === 1 && $bankRefundPosts === 2, 'Bank operation was not recovered by its original key');
    expectPayment($service->reconcileDue()['checked'] === 0 && (int) $service->refresh($tid)['refunded_minor'] === 1100, 'T-Bank full refund failed');
    expectPayment(count($service->listPayments(10,0,['id'=>$tid,'provider'=>'tbank','mode'=>'test'])) === 1, 'Journal filters failed');
    putenv('EE_TBANK_TERMINAL_KEY=other-merchant');
    try {
        $service->refresh($tid);
        throw new LogicException('Changed merchant was accepted');
    } catch (RuntimeException $error) {
        expectPayment(str_contains($error->getMessage(), 'original merchant profile'), 'Unexpected credential error');
    }
    if (isset($options['snapshot-state'])) {
        $history = $service->history($id);
        $events = array_values(array_filter($history['events'], static fn($event) => $event['event_type'] === 'payment.succeeded'));
        $state = ['payment_id' => $id, 'object_id' => $objectId, 'remote_id' => $yRemote, 'refund_id' => (int) $refund['refund_id'],
            'event_id' => (int) $events[0]['event_id']];
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $stream = fopen($options['snapshot-state'],'xb');
        expectPayment(is_resource($stream), 'Use a new fixture state file outside the installation');
        try {
            expectPayment(fwrite($stream,$json) === strlen($json) && fflush($stream), 'Could not save payment fixture state');
        } finally {
            fclose($stream);
        }
        $keepPaymentId = $id;
    }
} finally {
    $ids = $db->getCol('SELECT payment_id FROM ?n WHERE object_type=?s AND object_id=?s AND payment_id<>?i', PaymentSchema::PAYMENTS,'fixture',$objectId,$keepPaymentId ?? 0);
    if ($ids) {
        foreach ([PaymentSchema::EVENTS,PaymentSchema::REFUNDS,PaymentSchema::PAYMENTS] as $table) {
            $db->query('DELETE FROM ?n WHERE payment_id IN (?a)', $table, $ids);
        }
    }
    foreach ($originalOptions as $key => $value) {
        $value === false || $value === null ? SysClass::deleteOption($key) : SysClass::setOption($key, $value);
    }
}
echo "Payment gateways, ledger and reconciliation OK\n";
