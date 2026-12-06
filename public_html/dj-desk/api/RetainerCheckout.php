<?php
declare(strict_types=1);

final class DJ_RetainerCheckout {
    private const ORIGIN = 'https://staging.music-matters.me';
    private const KIND = 'retainer_checkout';

    public static function available(array $stripe): bool {
        return strtolower($_SERVER['HTTP_HOST'] ?? '') === parse_url(self::ORIGIN, PHP_URL_HOST)
            && !empty($stripe['enabled']) && ($stripe['mode'] ?? 'test') === 'test'
            && preg_match('/^(?:rk|sk)_test_/', trim((string)($stripe['secret_key'] ?? '')))
            && str_starts_with(trim((string)($stripe['webhook_secret'] ?? '')), 'whsec_') && function_exists('curl_init');
    }

    public static function route(string $path, string $method, array $config): void {
        if ($method !== 'POST' || strtolower($_SERVER['HTTP_HOST'] ?? '') !== parse_url(self::ORIGIN, PHP_URL_HOST)) return;
        $webhook = $path === 'stripe/retainer-webhook';
        if (!$webhook && !preg_match('#^portal/events/([a-f0-9-]+)/retainer-checkout(?:/(status))?$#D', $path, $match)) return;
        $stripe = $config['stripe'] ?? [];
        $key = trim((string)($stripe['secret_key'] ?? ''));
        $secret = trim((string)($stripe['webhook_secret'] ?? ''));

        if (!$webhook) {
            $session = require_auth();
            if (empty($session['csrf']) || !hash_equals((string)$session['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
                json_error('Refresh the page and try again.', 403);
            }
        }
        if (!self::available($stripe)) {
            json_error('Stripe test payments are not configured. Contact DJ Jesse B for help paying your retainer.', 503);
        }
        require_db();

        try {
            if ($webhook) {
                $event = self::verifyWebhook(file_get_contents('php://input'), $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '', $secret);
                if (in_array($event['type'] ?? '', ['checkout.session.completed', 'checkout.session.async_payment_succeeded',
                    'checkout.session.async_payment_failed', 'checkout.session.expired'], true)) {
                    $checkout = $event['data']['object'] ?? [];
                    $id = $checkout['metadata']['dj_desk_retainer'] ?? '';
                    if (is_string($id) && preg_match('/^[a-f0-9-]{36}$/D', $id)) {
                        $row = DJ_Database::get_row('SELECT * FROM ' . self::table() . ' WHERE id = ? AND kind = ?', [$id, self::KIND]);
                        if ($row) self::record($row, $checkout, $event['type'] === 'checkout.session.async_payment_failed');
                    }
                }
                json_response(['received' => true]);
            }

            $id = $match[1];
            $event = DJ_Database::get_event($id);
            if (!$event || DJ_ClientBooking::access($session['user'], $event) !== 'planner') {
                json_error('Payment access required.', 403);
            }
            $statusOnly = isset($match[2]);
            $row = self::current($id);
            if ($row && str_starts_with($row['number'], 'cs_test_')) {
                $checkout = self::retrieve($key, $row);
                $status = self::record($row, $checkout);
                if ($statusOnly || $status === 'paid' || $status === 'pending') {
                    json_response(['status' => $status]);
                }
            }
            if ($statusOnly) json_response(['status' => $row ? 'preparing' : 'unstarted']);

            $row = self::reserve($id, $session['user']);
            if (($status ?? '') === 'open' && ($checkout['metadata']['dj_desk_retainer'] ?? '') === $row['id']) {
                self::respondWithCheckout($checkout);
            }
            $body = json_decode($row['body'], true, 512, JSON_THROW_ON_ERROR);
            if ((int)$body['expiresAt'] < time() + 1800) {
                json_error('A previous payment attempt needs review. Contact DJ Jesse B for help.', 409);
            }
            $return = self::ORIGIN . '/dj-desk/#portal/' . $id;
            $params = [
                'mode' => 'payment',
                'integration_identifier' => 'dj_desk_retainer_vrqtksaw',
                'success_url' => $return,
                'cancel_url' => $return,
                'expires_at' => $body['expiresAt'],
                'adaptive_pricing' => ['enabled' => 'false'],
                'metadata' => ['dj_desk_retainer' => $row['id']],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => ['currency' => 'usd', 'unit_amount' => $row['amount'], 'product_data' => ['name' => 'DJ Jesse B retainer']],
                ]],
            ];
            if (filter_var($row['payer'], FILTER_VALIDATE_EMAIL)) $params['customer_email'] = $row['payer'];
            $checkout = self::stripe($key, '/v1/checkout/sessions', $params, $row['id']);
            $status = self::record($row, $checkout);
            if ($status !== 'open') json_response(['status' => $status]);
            self::respondWithCheckout($checkout);
        } catch (InvalidArgumentException $error) {
            json_error($error->getMessage(), $webhook ? 400 : 409);
        } catch (Throwable $error) {
            error_log('DJ Desk retainer checkout: ' . $error->getMessage());
            json_error('Stripe payment could not be checked. Please try again.', 502);
        }
    }

    private static function respondWithCheckout(array $checkout): void {
        $url = (string)($checkout['url'] ?? '');
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'checkout.stripe.com') {
            throw new RuntimeException('Invalid Checkout URL.');
        }
        json_response(['status' => 'open', 'url' => $url]);
    }

    private static function table(): string {
        return DJ_Database::get_table_name('stripe_invoices');
    }

    private static function current(string $eventId): ?array {
        return DJ_Database::get_row('SELECT * FROM ' . self::table()
            . " WHERE event_id = ? AND kind = ? AND status IN ('preparing','open','pending') ORDER BY created_at DESC LIMIT 1",
            [$eventId, self::KIND]) ?: null;
    }

    private static function reserve(string $eventId, array $user): array {
        $pdo = DJ_Database::pdo();
        $events = DJ_Database::get_table_name('events');
        $pdo->beginTransaction();
        try {
            DJ_Database::query("UPDATE $events SET version = version WHERE id = ?", [$eventId]);
            $event = DJ_Database::get_event($eventId);
            if (!$event || DJ_ClientBooking::access($user, $event) !== 'planner'
                || in_array($event['status'] ?? '', ['Canceled', 'Archived', 'Completed'], true)) {
                throw new InvalidArgumentException('This booking is unavailable for payment.');
            }
            $step = DJ_ClientBooking::step($event, 'planner');
            $amount = (int)round($step['retainerRemaining'] * 100);
            if ($step['stage'] !== 'retainer' || $amount < 50) {
                throw new InvalidArgumentException('This booking has no retainer payable through Stripe.');
            }
            $invoice = DJ_Database::get_var('SELECT 1 FROM ' . self::table()
                . " WHERE event_id = ? AND kind = 'retainer' AND status = 'open' AND url <> '' LIMIT 1", [$eventId]);
            if ($invoice) throw new InvalidArgumentException('Use the Stripe retainer invoice already issued for this booking.');
            $row = self::current($eventId);
            if ($row && (int)$row['amount'] !== $amount) {
                throw new InvalidArgumentException('The retainer changed while a Stripe payment was open. Contact DJ Jesse B.');
            }
            if (!$row) {
                $row = [
                    'id' => DJ_Database::uuid(), 'event_id' => $eventId, 'kind' => self::KIND,
                    'payer' => $event['client']['email'] ?? '', 'amount' => $amount, 'status' => 'preparing',
                    'url' => '', 'number' => '', 'body' => json_encode(['expiresAt' => time() + 23 * 3600]),
                    'created_at' => DJ_Database::now(),
                ];
                DJ_Database::insert(self::table(), $row);
            }
            $pdo->commit();
            return $row;
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    private static function retrieve(string $key, array $row): array {
        $body = json_decode($row['body'], true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $body['sessionId'] ?? null;
        if (is_string($sessionId) && preg_match('/^cs_test_[A-Za-z0-9]+$/D', $sessionId)) {
            return self::stripe($key, '/v1/checkout/sessions/' . rawurlencode($sessionId));
        }

        // Older deployments stored only the first 64 characters of long Checkout IDs.
        $expires = (int)($body['expiresAt'] ?? 0);
        if ($expires < 23 * 3600) throw new RuntimeException('Checkout attempt expiration is missing.');
        $filters = ['limit' => 100, 'created' => ['gte' => $expires - 23 * 3600 - 60, 'lte' => $expires]];
        for ($page = 0; $page < 10; $page++) {
            $list = self::stripe($key, '/v1/checkout/sessions?' . http_build_query($filters));
            $sessions = $list['data'] ?? [];
            foreach ($sessions as $checkout) {
                if (($checkout['metadata']['dj_desk_retainer'] ?? '') === $row['id']
                    && self::matchesSessionId($row, (string)($checkout['id'] ?? ''))) return $checkout;
            }
            if (empty($list['has_more']) || !$sessions) break;
            $filters['starting_after'] = end($sessions)['id'];
        }
        throw new RuntimeException('The original Stripe Checkout session could not be found.');
    }

    private static function matchesSessionId(array $row, string $id): bool {
        $body = json_decode($row['body'], true, 512, JSON_THROW_ON_ERROR);
        $stored = $body['sessionId'] ?? null;
        if ($stored !== null) return $stored === $id;
        $number = $row['number'];
        return $number === '' || $number === $id || (strlen($number) === 64 && str_starts_with($id, $number));
    }

    private static function record(array $row, array $checkout, bool $failed = false): string {
        $id = $checkout['id'] ?? '';
        if (!is_string($id) || !preg_match('/^cs_test_[A-Za-z0-9]+$/D', $id)
            || ($checkout['livemode'] ?? true) !== false || ($checkout['mode'] ?? '') !== 'payment'
            || ($checkout['metadata']['dj_desk_retainer'] ?? '') !== $row['id']
            || ($checkout['currency'] ?? '') !== 'usd' || ($checkout['amount_total'] ?? null) !== (int)$row['amount']) {
            throw new RuntimeException('Stripe session does not match the booked retainer.');
        }
        $paid = ($checkout['payment_status'] ?? '') === 'paid';
        $status = $paid ? 'paid' : ($failed ? 'failed' : match ($checkout['status'] ?? '') {
            'open' => 'open', 'complete' => 'pending', 'expired' => 'expired',
            default => throw new RuntimeException('Unexpected Stripe Checkout status.'),
        });
        $pdo = DJ_Database::pdo();
        $table = self::table();
        $events = DJ_Database::get_table_name('events');
        $receipts = DJ_Database::get_table_name('stripe_receipts');
        $pdo->beginTransaction();
        try {
            DJ_Database::query("UPDATE $events SET version = version WHERE id = ?", [$row['event_id']]);
            $current = DJ_Database::get_row("SELECT number, status, body FROM $table WHERE id = ?", [$row['id']]);
            if (!$current) throw new RuntimeException('Retainer attempt no longer exists.');
            if (!self::matchesSessionId($current, $id)) throw new RuntimeException('Checkout session ID changed.');
            if ($current['status'] === 'paid' || (!$paid && in_array($current['status'], ['failed', 'expired'], true))) {
                $pdo->commit();
                return $current['status'];
            }
            if ($paid) {
                $event = DJ_Database::get_row("SELECT body, version FROM $events WHERE id = ?", [$row['event_id']]);
                if (!$event) throw new RuntimeException('Paid booking no longer exists.');
                $paymentId = $checkout['payment_intent'] ?? '';
                if (!is_string($paymentId) || !str_starts_with($paymentId, 'pi_')) throw new RuntimeException('Payment reference is missing.');
                $body = json_decode($event['body'], true, 512, JSON_THROW_ON_ERROR);
                $amount = $row['amount'] / 100;
                $body['paid'] = round((float)($body['paid'] ?? 0) + $amount, 2);
                $body['depositReceived'] = round((float)($body['depositReceived'] ?? 0) + $amount, 2);
                DJ_Database::insert($receipts, ['payment_id' => $paymentId, 'invoice_id' => $row['id'],
                    'amount' => $row['amount'], 'created_at' => DJ_Database::now()]);
                DJ_Database::update($events, ['body' => json_encode($body, JSON_THROW_ON_ERROR),
                    'version' => (int)$event['version'] + 1], ['id' => $row['event_id']]);
            }
            $attempt = json_decode($current['body'], true, 512, JSON_THROW_ON_ERROR);
            $attempt['sessionId'] = $id;
            DJ_Database::update($table, ['number' => substr($id, 0, 64), 'status' => $status,
                'body' => json_encode($attempt, JSON_THROW_ON_ERROR)], ['id' => $row['id']]);
            $pdo->commit();
            return $status;
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    private static function stripe(string $key, string $path, ?array $params = null, ?string $id = null): array {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL support is required.');
        $curl = curl_init('https://api.stripe.com' . $path);
        $headers = ['Authorization: Bearer ' . $key, 'Stripe-Version: 2026-11-18.endive'];
        if ($params !== null) {
            $headers[] = 'Idempotency-Key: dj-desk-retainer-' . $id;
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($params));
        }
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
        $payload = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if (!is_string($payload) || $code < 200 || $code >= 300) throw new RuntimeException('Stripe Checkout API returned HTTP ' . $code . '.');
        return json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function verifyWebhook(string $payload, string $header, string $secret): array {
        $fields = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $fields[$key][] = $value;
        }
        $timestamp = $fields['t'][0] ?? '';
        if (ctype_digit($timestamp) && abs(time() - (int)$timestamp) <= 300) {
            $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
            foreach ($fields['v1'] ?? [] as $signature) {
                if (hash_equals($expected, $signature)) return json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            }
        }
        throw new InvalidArgumentException('Invalid Stripe webhook signature.');
    }
}
