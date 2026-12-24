<?php
/**
 * eSewa round-trip test — everything except the final "pay" click on eSewa's page.
 *
 * Verifies WITHOUT a live gateway connection (safe to run offline):
 *   - initiate(): required v2 fields, signature correctness, UUID format
 *   - verify(): tampered signatures rejected locally (HMAC gate)
 *   - esewa-return.php: `data` param + flat-field parsing, unknown-ref handling,
 *     fail-closed behavior when the status API is unreachable (nothing mutates),
 *     and completed-idempotency (302 short-circuit, no duplicate owner bell).
 * The real COMPLETE path still needs the manual browser sandbox round-trip.
 *
 * Usage: php tests/esewa_roundtrip_test.php   (requires Apache + MySQL running)
 * Self-cleaning: removes every row it creates.
 */
require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/helpers/EsewaPayment.php';

$db = getDB();
$pass = 0; $fail = 0;
function check($name, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS | $name" . ($detail !== '' ? " | $detail" : '') . "\n"; }
    else       { $fail++; echo "FAIL | $name" . ($detail !== '' ? " | $detail" : '') . "\n"; }
}
function httpGet($url) {
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 45,
        'follow_location' => 0, 'ignore_errors' => true]]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0; $loc = false;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int) $m[1];
        if (stripos($h, 'location:') === 0) $loc = trim(substr($h, 9));
    }
    return [$code, $body === false ? '' : $body, $loc];
}
$endpoint = APP_URL . '/public/payment/esewa-return.php';

// ---- Setup: real driver + charger, minimal pending_payment booking ----
$driver  = $db->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetch();
$charger = $db->query("SELECT id FROM chargers ORDER BY id LIMIT 1")->fetch();
if (!$driver || !$charger) { echo "FAIL | setup | need one driver user and one charger row\n"; exit(1); }
$db->prepare("INSERT INTO bookings (user_id, charger_id, status, payment_status, base_fee, estimated_total_cost)
    VALUES (?, ?, 'pending_payment', 'pending', 50, 50)")->execute([$driver['id'], $charger['id']]);
$bookingId = (int) $db->lastInsertId();

$gw = EsewaPayment::initiate($bookingId, 50, 'Round-trip test');
check('1. initiate ok', $gw['ok'] === true, $gw['error'] ?? '');
$f = $gw['fields'] ?? [];
check('2. v2 fields present', isset($f['amount'], $f['tax_amount'], $f['total_amount'], $f['transaction_uuid'],
    $f['product_code'], $f['product_service_charge'], $f['product_delivery_charge'],
    $f['success_url'], $f['failure_url'], $f['signed_field_names'], $f['signature']));
check('3. total_amount == amount (no charges)', ($f['total_amount'] ?? '') === ($f['amount'] ?? '') && $f['total_amount'] === '50.00');
check('4. uuid alphanumeric+hyphen', isset($f['transaction_uuid']) && preg_match('/^[A-Za-z0-9-]+$/', $f['transaction_uuid']) === 1, $f['transaction_uuid'] ?? '');
$expectedSig = base64_encode(hash_hmac('sha256',
    'total_amount=' . $f['total_amount'] . ',transaction_uuid=' . $f['transaction_uuid'] . ',product_code=' . $f['product_code'],
    ESEWA_SECRET_KEY, true));
check('5. HMAC signature re-computes', hash_equals($expectedSig, $f['signature'] ?? ''));
check('6. urls point at callback page', strpos($f['success_url'] ?? '', 'esewa-return.php') !== false && strpos($f['failure_url'] ?? '', 'esewa-return.php') !== false);

$db->prepare("INSERT INTO payment_transactions (booking_id, payment_method, amount, currency, gateway_order_ref, status)
    VALUES (?, 'esewa', 50, 'NPR', ?, 'pending')")->execute([$bookingId, $f['transaction_uuid']]);
$txnId = (int) $db->lastInsertId();
$uuid = $f['transaction_uuid'];

// ---- verify(): tampered signature must die at the local HMAC gate ----
$tampered = $f; $tampered['total_amount'] = '1.00';
$v = EsewaPayment::verify($tampered);
check('7. tampered signature -> Invalid (local HMAC)', $v['ok'] === false && $v['status'] === 'Invalid');

// ---- HTTP: unknown reference ----
[$code, $body] = httpGet($endpoint . '?transaction_uuid=ESEWA-doesnotexist123');
check('8. unknown ref -> status page says so', $code === 200 && strpos($body, 'Unknown payment reference.') !== false);

// ---- HTTP: valid signed callback via `data` param (v2 shape) — gateway unreachable => fail-closed ----
$cb = $f; $cb['status'] = 'COMPLETE';
$dataParam = urlencode(base64_encode(json_encode($cb)));
[$code, $body] = httpGet($endpoint . '?data=' . $dataParam);
$stmt = $db->query("SELECT status FROM payment_transactions WHERE id = $txnId")->fetch();
$bRow  = $db->query("SELECT status, payment_status FROM bookings WHERE id = $bookingId")->fetch();
check('9. valid sig but gateway unreachable -> fails closed, no mutation',
    $code === 200 && strpos($body, 'Could not verify payment right now') !== false
    && $stmt['status'] === 'pending' && $bRow['status'] === 'pending_payment' && $bRow['payment_status'] === 'pending');

// ---- HTTP: flat GET fields path (valid sig, still fail-closed) ----
[$code, $body] = httpGet($endpoint . '?transaction_uuid=' . urlencode($uuid)
    . '&total_amount=50.00&product_code=' . urlencode($f['product_code'])
    . '&signature=' . urlencode($f['signature']) . '&status=COMPLETE');
check('10. flat-field path parsed the same', $code === 200 && strpos($body, 'Could not verify payment right now') !== false);

// ---- HTTP: tampered signature -> distinct message, no mutation ----
[$code, $body] = httpGet($endpoint . '?data=' . urlencode(base64_encode(json_encode($tampered))));
$stmt = $db->query("SELECT status FROM payment_transactions WHERE id = $txnId")->fetch();
check('11. tampered sig -> invalid-signature page, txn untouched',
    $code === 200 && strpos($body, 'invalid signature') !== false && $stmt['status'] === 'pending');

// ---- Idempotency: simulate an earlier verified completion, re-hit -> 302 short-circuit ----
$db->exec("UPDATE payment_transactions SET status='completed' WHERE id = $txnId");
$db->exec("UPDATE bookings SET status='booked', payment_status='completed' WHERE id = $bookingId");
$bellBefore = (int) $db->query("SELECT COUNT(*) c FROM activity_logs WHERE resource_type='booking' AND resource_id=$bookingId")->fetch()['c'];
[$code, $body, $loc] = httpGet($endpoint . '?data=' . $dataParam);
$bellAfter = (int) $db->query("SELECT COUNT(*) c FROM activity_logs WHERE resource_type='booking' AND resource_id=$bookingId")->fetch()['c'];
check('12. already-completed -> 302 to bookings, no double bell',
    $code === 302 && strpos($loc, 'driver.php?page=bookings') !== false && $bellBefore === $bellAfter);

// ---- Cleanup ----
$db->exec("DELETE FROM activity_logs WHERE resource_type='booking' AND resource_id=$bookingId");
$db->exec("DELETE FROM payment_transactions WHERE id = $txnId");
$db->exec("DELETE FROM bookings WHERE id = $bookingId");
echo "DONE | cleanup ok\n";
echo "RESULT: $pass PASS / $fail FAIL\n";
exit($fail > 0 ? 1 : 0);

