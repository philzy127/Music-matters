<?php
declare(strict_types=1);

require __DIR__ . '/../public_html/dj-desk/api/Database.php';
require __DIR__ . '/../public_html/dj-desk/api/RetainerCheckout.php';

function expect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

DJ_Database::init(['db' => ['driver' => 'sqlite', 'path' => ':memory:']]);
DJ_Database::insert('dj_events', ['id' => 'booking', 'body' => '{"paid":100,"depositReceived":100}', 'version' => 1, 'client_id' => 'client', 'created_at' => DJ_Database::now()]);
$row = ['id' => 'attempt', 'event_id' => 'booking', 'amount' => 15000];
$sessionId = 'cs_test_' . str_repeat('A', 58);
DJ_Database::insert('dj_stripe_invoices', ['id' => $row['id'], 'number' => substr($sessionId, 0, 64), 'status' => 'open',
    'event_id' => 'booking', 'kind' => 'retainer_checkout', 'payer' => '', 'amount' => 15000,
    'body' => '{}', 'created_at' => DJ_Database::now()]);

$record = new ReflectionMethod(DJ_RetainerCheckout::class, 'record');
$checkout = ['id' => $sessionId, 'livemode' => false, 'mode' => 'payment', 'currency' => 'usd',
    'amount_total' => 15000, 'metadata' => ['dj_desk_retainer' => 'attempt'], 'payment_status' => 'unpaid', 'status' => 'complete'];
expect($record->invoke(null, $row, $checkout) === 'pending', 'An unpaid session must remain pending');
expect((int)DJ_Database::get_var('SELECT COUNT(*) FROM dj_stripe_receipts') === 0, 'An unpaid session must not record a receipt');
$savedAttempt = DJ_Database::get_row('SELECT number, body FROM dj_stripe_invoices');
expect(strlen($savedAttempt['number']) === 64 && json_decode($savedAttempt['body'], true)['sessionId'] === $sessionId,
    'Recover a truncated reference and retain the full Checkout ID');
$checkout['payment_status'] = 'paid';
$checkout['payment_intent'] = 'pi_example';
try {
    $record->invoke(null, $row, array_replace($checkout, ['amount_total' => 1]));
    throw new LogicException('Mismatched amount was accepted');
} catch (RuntimeException $error) {
    expect(str_contains($error->getMessage(), 'does not match'), 'Unexpected amount verification result');
}
expect($record->invoke(null, $row, $checkout) === 'paid', 'A matching paid session must settle');
expect($record->invoke(null, $row, $checkout) === 'paid', 'Duplicate delivery must remain settled');
expect($record->invoke(null, $row, array_replace($checkout, ['payment_status' => 'unpaid'])) === 'paid', 'A stale notification must not reverse a payment');
$event = DJ_Database::get_row('SELECT body, version FROM dj_events');
$amounts = json_decode($event['body'], true);
expect($amounts['paid'] === 250 && $amounts['depositReceived'] === 250 && (int)$event['version'] === 2,
    'A successful payment must update the retainer and balance once');
expect((int)DJ_Database::get_var('SELECT COUNT(*) FROM dj_stripe_receipts') === 1, 'A single payment must have a single receipt');

$verify = new ReflectionMethod(DJ_RetainerCheckout::class, 'verifyWebhook');
$payload = '{"type":"checkout.session.completed"}';
$timestamp = time();
$signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'test-secret');
expect($verify->invoke(null, $payload, "t=$timestamp,v1=$signature", 'test-secret')['type'] === 'checkout.session.completed',
    'A valid signature must be accepted');
try {
    $verify->invoke(null, $payload . ' ', "t=$timestamp,v1=$signature", 'test-secret');
    throw new LogicException('Tampered webhook was accepted');
} catch (InvalidArgumentException $error) {
    expect($error->getMessage() === 'Invalid Stripe webhook signature.', 'Unexpected signature verification result');
}

echo "Retainer Checkout reconciliation and webhook checks passed.\n";
