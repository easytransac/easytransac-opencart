<?php

namespace EasyTransac\OpenCart;

use EasyTransac\Commerce\Api\Gateway;
use EasyTransac\Commerce\Notification\Event;
use EasyTransac\Commerce\Notification\InvalidNotification;
use EasyTransac\Commerce\Order\Customer;
use EasyTransac\Commerce\Order\EventProcessor;
use EasyTransac\Commerce\Order\PaymentRequest;
use EasyTransac\Commerce\Order\Plan;
use EasyTransac\Commerce\Order\RefundService;
use EasyTransac\Commerce\Support\ClientIp;
use EasyTransac\Commerce\Support\Locale;
use EasyTransac\Commerce\Support\Log;
use EasyTransac\Commerce\Support\Money;
use InvalidArgumentException;
use RuntimeException;

/**
 * Controller logic shared by the OpenCart 3 and 4 extensions. Answers carry error codes translated by the controllers.
 */
final class Flow
{
    /** @var Backend */
    private $backend;
    /** @var Settings */
    private $settings;
    /** @var OrderStore */
    private $store;
    /** @var Log */
    private $log;

    public function __construct(Backend $backend, Settings $settings, Log $log)
    {
        $this->backend = $backend;
        $this->settings = $settings;
        $this->store = new OrderStore($backend, $settings);
        $this->log = $log;
    }

    /**
     * Payment options for an order total in a currency.
     *
     * @return array<string, array{method: string, installments: int}> Option code => what it pays with
     */
    public function options(string $currency, float $total): array
    {
        if (!$this->settings->flag('status') || strtoupper($currency) !== strtoupper((string) $this->settings->get('account_currency')) || $total <= 0) {
            return [];
        }
        $options = [];
        if ($this->settings->isAvailable(PaymentRequest::CARD)) {
            $options['card'] = ['method' => PaymentRequest::CARD, 'installments' => 0];
            if ($total >= (float) $this->settings->get('installments_min')) {
                foreach ($this->settings->installmentCounts() as $count) {
                    $options['installments' . $count] = ['method' => PaymentRequest::CARD, 'installments' => $count];
                }
            }
        }
        if ($this->settings->isAvailable(PaymentRequest::SEPA)) {
            $options['sepa'] = ['method' => PaymentRequest::SEPA, 'installments' => 0];
        }
        if ($this->settings->isAvailable(PaymentRequest::PAY_BY_BANK)) {
            $options['pbb'] = ['method' => PaymentRequest::PAY_BY_BANK, 'installments' => 0];
        }

        return $options;
    }

    /** Amounts shown for an instalment option */
    public static function schedule(float $total, int $count): array
    {
        $cents = Money::toCents(round($total, 2));
        $first = Plan::installments($count)->firstChargeCents($cents);

        return ['first' => Money::toDecimal($first), 'next' => Money::toDecimal(intdiv($cents - $first, $count - 1))];
    }

    /**
     * Starts the payment of an order.
     *
     * @param array $urls return, cancel
     * @return array One of: redirect => url; dropin => [token, script]; error => code
     */
    public function start(array $order, string $option, array $urls, string $language, array $savedCard = []): array
    {
        $orderId = (int) $order['order_id'];
        // An order already confirmed (paid, awaiting collection, other method) is never paid again.
        if ((int) $order['order_status_id'] > 0) {
            return ['error' => 'order'];
        }
        $options = $this->options((string) $order['currency_code'], round((float) $order['total'] * (float) $order['currency_value'], 2));
        if (!isset($options[$option])) {
            return ['error' => 'unavailable'];
        }
        $method = $options[$option]['method'];
        $count = $options[$option]['installments'];

        // OpenCart 4 asks for no payment address by default: the shipping one is then the only one.
        $address = trim((string) $order['payment_address_1']) === '' && trim((string) ($order['shipping_address_1'] ?? '')) !== '' ? 'shipping_' : 'payment_';
        try {
            $request = new PaymentRequest(
                (string) $orderId,
                OrderStore::amountCents($order),
                (string) $order['currency_code'],
                new Customer([
                    'email' => $order['email'],
                    'firstname' => $order['payment_firstname'] ?: $order['firstname'],
                    'lastname' => $order['payment_lastname'] ?: $order['lastname'],
                    'address' => trim($order[$address . 'address_1'] . ' ' . $order[$address . 'address_2']),
                    'zipCode' => $order[$address . 'postcode'],
                    'city' => $order[$address . 'city'],
                    'country' => ($order[$address . 'iso_code_2'] ?? '') ?: (($order['payment_iso_code_2'] ?? '') ?: ($order['shipping_iso_code_2'] ?? '')),
                    'phone' => $order['telephone'],
                ]),
                ClientIp::fromServer($_SERVER, $this->settings->flag('trust_proxy')),
                $urls['return']
            );
        } catch (InvalidArgumentException $e) {
            return ['error' => 'unavailable'];
        }
        $request->operationType = $method;
        $request->cancelUrl = $urls['cancel'];
        $request->language = Locale::language($language);
        $request->description = 'Order ' . $orderId;
        if ($count > 0) {
            $request->plan = Plan::installments($count);
        }
        $customerId = (int) $order['customer_id'];
        if ($method === PaymentRequest::CARD && $count === 0 && $customerId > 0 && $this->settings->flag('one_click')) {
            $request->saveCard = true;
            $request->clientId = $this->store->payments()->clientId($customerId);
        }

        $payments = $this->store->payments();
        if (!$payments->lock((string) $orderId)) {
            return ['error' => 'unavailable'];
        }
        try {
            $row = $payments->get($orderId);
            if ($row !== null && in_array($row['status'], ['paid', 'pending', 'review', 'refunded'], true)) {
                return ['error' => 'order'];
            }
            $payments->start($orderId, $method, $count > 0 ? 'installments:' . $count : 'single', $request->amountCents, $request->expectedFirstChargeCents(), $request->currency);
        } finally {
            $payments->unlock((string) $orderId);
        }
        $gateway = $this->settings->gateway($method);

        if (!empty($savedCard['alias'])) {
            return $this->oneClick($request, $gateway, $customerId, (string) $savedCard['alias'], (string) ($savedCard['cvv'] ?? ''), $urls['return']);
        }

        if ($method === PaymentRequest::CARD && $this->settings->get('integration') === 'dropin') {
            $result = $gateway->createDropinSession($request, $this->settings->providers());
            if (!$result->success || !$result->get('Token')) {
                return $this->apiError($orderId, $result);
            }
            $this->store->payments()->update($orderId, ['request_id' => (string) $result->get('RequestId')]);

            return ['dropin' => ['token' => (string) $result->get('Token'), 'script' => $this->settings->api()->dropinScriptUrl()]];
        }

        $result = $gateway->createPaymentPage($request);
        if (!$result->success || !$result->get('PageUrl')) {
            return $this->apiError($orderId, $result);
        }
        $this->store->payments()->update($orderId, ['request_id' => (string) $result->get('RequestId')]);

        return ['redirect' => (string) $result->get('PageUrl')];
    }

    /** @return array[] Saved cards of a customer */
    public function savedCards(int $customerId): array
    {
        if ($customerId <= 0 || !$this->settings->flag('one_click') || !$this->settings->isAvailable(PaymentRequest::CARD)) {
            return [];
        }
        $clientId = $this->store->payments()->clientId($customerId);

        return $clientId !== null ? $this->settings->gateway(PaymentRequest::CARD)->savedCards($clientId) : [];
    }

    private function oneClick(PaymentRequest $request, Gateway $gateway, int $customerId, string $alias, string $cvv, string $returnUrl): array
    {
        if (!preg_match('/^\d{3,4}$/', $cvv)) {
            return ['error' => 'cvv'];
        }
        if (!$request->clientId || !$request->plan->isSingle() || !in_array($alias, array_column($this->savedCards($customerId), 'alias'), true)) {
            return ['error' => 'card'];
        }
        $result = $gateway->oneClick($request, $alias, $cvv);
        if (!$result->success) {
            return $this->apiError((int) $request->orderReference, $result);
        }
        $this->store->payments()->update((int) $request->orderReference, ['tid' => (string) $result->get('Tid')]);
        if ($result->get('3DSecureUrl')) {
            return ['redirect' => (string) $result->get('3DSecureUrl')];
        }
        $this->process(Event::fromArray($result->data, PaymentRequest::CARD), $gateway);

        return ['redirect' => $returnUrl];
    }

    private function apiError(int $orderId, $result): array
    {
        $this->log->error('Payment start failed for order ' . $orderId, ['code' => $result->errorCode, 'message' => $result->errorMessage]);

        return ['error' => $result->transportError ? 'transport' : 'refused'];
    }

    /**
     * Customer return: the order changes on the transaction read from the API only.
     *
     * @return string paid, pending, failed, waiting
     */
    public function confirm(int $orderId, array $post): string
    {
        $row = $this->store->payments()->get($orderId);
        if ($row === null) {
            return 'failed';
        }
        if (!in_array($row['status'], ['paid', 'pending', 'review', 'refunded'], true)) {
            $gateway = $this->settings->gateway((string) $row['operation_type']);
            $event = null;
            if (!empty($post['Tid'])) {
                try {
                    $signed = $this->settings->reader()->read($post, '', $_SERVER);
                    if ($signed->orderReference === (string) $orderId) {
                        $event = $gateway->status($signed->tid);
                    }
                } catch (InvalidNotification $e) {
                    $this->log->warning('Unsigned return data for order ' . $orderId);
                }
            }
            if ($event === null && !empty($row['tid'])) {
                $event = $gateway->status((string) $row['tid']);
            }
            if ($event === null && !empty($row['request_id'])) {
                $event = $gateway->statusOfRequest((string) $row['request_id']);
            }
            if ($event !== null && $event->orderReference === (string) $orderId) {
                $this->process($event, $gateway);
            }
            $row = $this->store->payments()->get($orderId);
        }

        switch ($row['status']) {
            case 'paid':
            case 'review':
            case 'refunded':
                return 'paid';
            case 'pending':
                return 'pending';
            case 'failed':
                return 'failed';
            default:
                return 'waiting';
        }
    }

    /** @return array{0: int, 1: string} HTTP status and body */
    public function notify(array $post, string $rawBody, array $server): array
    {
        try {
            $event = $this->settings->reader()->read($post, $rawBody, $server);
        } catch (InvalidNotification $e) {
            $this->log->warning('Notification refused: ' . $e->getMessage());

            return [403, 'Invalid signature'];
        }
        try {
            $decision = (new EventProcessor($this->store))->process($event, $this->settings->gateway($event->keyName));
        } catch (RuntimeException $e) {
            return [503, 'Busy, retry later'];
        }
        $this->log->debug('Notification ' . $event->tid . ' ' . $event->status . ': ' . $decision->action . ' (' . $decision->reason . ')');

        return [200, 'OK'];
    }

    public function process(Event $event, Gateway $gateway): void
    {
        try {
            (new EventProcessor($this->store))->process($event, $gateway);
        } catch (RuntimeException $e) {
            // Processed at the same time by the notification.
        }
    }

    /** What the order page shows */
    public function summary(int $orderId): ?array
    {
        $row = $this->store->payments()->get($orderId);
        if ($row === null) {
            return null;
        }
        $refundable = strpos((string) $row['plan'], 'installments:') === 0 ? (int) $row['expected_cents'] : (int) $row['amount_cents'];

        return [
            'tid' => (string) $row['tid'],
            'method' => (string) $row['operation_type'],
            'plan' => (string) $row['plan'],
            'plan_kind' => strpos((string) $row['plan'], 'installments:') === 0 ? 'installments' : ($row['plan'] === 'single' ? 'single' : 'subscription'),
            'installments' => strpos((string) $row['plan'], 'installments:') === 0 ? (int) substr((string) $row['plan'], 13) : 0,
            'charges' => (int) $row['charges'],
            'plan_stopped' => (bool) $row['plan_stopped'],
            'status' => (string) $row['status'],
            'currency' => (string) $row['currency'],
            'paid' => Money::toDecimal($refundable),
            'refunded' => Money::toDecimal((int) $row['refunded_cents']),
            'refundable' => Money::toDecimal(max(0, $refundable - (int) $row['refunded_cents'])),
            'can_refund' => $row['tid'] && in_array($row['status'], ['paid', 'review', 'refunded'], true) && $refundable > (int) $row['refunded_cents'],
            'can_stop' => $row['tid'] && $row['plan'] !== 'single' && !$row['plan_stopped'],
            'environment' => (string) $this->settings->get('environment'),
        ];
    }

    /** @return string|null Error message, null on success */
    public function refund(int $orderId, int $cents): ?string
    {
        $row = $this->store->payments()->get($orderId);
        if ($row === null || !$row['tid']) {
            return 'No EasyTransac transaction for this order';
        }
        $summary = $this->summary($orderId);
        if ($cents <= 0 || $cents > Money::toCents($summary['refundable'])) {
            return 'Invalid refund amount';
        }
        if ($summary['plan_kind'] !== 'single' && !$row['plan_stopped'] && $cents === Money::toCents($summary['refundable'])) {
            // Refunding everything collected so far: the next scheduled payments are stopped first.
            $error = $this->stopPlan($orderId);
            if ($error !== null) {
                return $error;
            }
        }
        $gateway = $this->settings->gateway((string) $row['operation_type']);
        try {
            $result = (new RefundService($gateway))->refund((string) $row['tid'], $cents, Money::toCents($summary['paid']), (int) $row['refunded_cents']);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        if (!$result->success) {
            return $result->transportError ? 'No answer from EasyTransac: check the transaction before trying again' : 'Refused by EasyTransac: ' . $result->errorMessage;
        }
        $error = $this->backend->sync($orderId);

        return $error === null ? null : 'Refunded at EasyTransac. ' . $error;
    }

    public function refresh(int $orderId): void
    {
        $row = $this->store->payments()->get($orderId);
        if ($row === null) {
            return;
        }
        if (!$row['tid']) {
            $this->confirm($orderId, []);

            return;
        }
        $gateway = $this->settings->gateway((string) $row['operation_type']);
        $event = $gateway->status((string) $row['tid']);
        if ($event !== null) {
            $this->process($event, $gateway);
        }
    }

    public function stopPlan(int $orderId): ?string
    {
        $row = $this->store->payments()->get($orderId);
        if ($row === null || !$row['tid'] || $row['plan'] === 'single') {
            return 'No payment schedule for this order';
        }
        $result = $this->settings->gateway(PaymentRequest::CARD)->cancel((string) $row['tid']);
        if (!$result->success) {
            return 'Refused by EasyTransac: ' . ($result->errorMessage ?: 'no answer');
        }
        $this->store->payments()->update($orderId, ['plan_stopped' => 1]);
        $order = $this->backend->order($orderId);
        $this->backend->addHistory($orderId, (int) $order['order_status_id'], 'EasyTransac: payment schedule stopped (' . $row['tid'] . ')');

        return null;
    }

    /** Proof that a return link was built by the shop for this order */
    public static function orderKey(int $orderId, string $secret): string
    {
        if ($secret === '') {
            // Never matches: no return link before the settings page has created the secret.
            return bin2hex(random_bytes(16));
        }

        return substr(hash_hmac('sha256', 'easytransac-return-' . $orderId, $secret), 0, 32);
    }

    /** Signature of an admin request to apply the transaction of an order from the shop front */
    public static function syncSignature(int $orderId, int $time, string $secret): string
    {
        return hash_hmac('sha256', 'easytransac-sync-' . $orderId . '-' . $time, $secret);
    }

    public static function validSync(int $orderId, int $time, string $signature, string $secret): bool
    {
        return $secret !== '' && abs(time() - $time) <= 300 && hash_equals(self::syncSignature($orderId, $time, $secret), $signature);
    }

    /**
     * Admin side of Backend::sync(): asks the shop front to re-read and apply the transaction.
     *
     * @return string|null Error message, null on success
     */
    public static function requestSync(string $catalogUrl, string $route, int $orderId, string $secret): ?string
    {
        $time = time();
        $ch = curl_init(rtrim($catalogUrl, '/') . '/index.php?route=' . $route);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['order_id' => $orderId, 'time' => $time, 'signature' => self::syncSignature($orderId, $time, $secret)]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = is_string($body) ? json_decode($body, true) : null;

        return $code === 200 && is_array($json) && !empty($json['success'])
            ? null
            : 'The shop could not be reached to update the order: its status will follow the EasyTransac notification.';
    }
}
