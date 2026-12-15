<?php

namespace EasyTransac\OpenCart;

use EasyTransac\Commerce\Api\Gateway;
use EasyTransac\Commerce\Api\Settings as ApiSettings;
use EasyTransac\Commerce\Notification\NotificationReader;
use EasyTransac\Commerce\Order\PaymentRequest;

/**
 * Extension settings (payment_easytransac_*).
 */
final class Settings
{
    public const PREFIX = 'payment_easytransac_';

    public const KEYS = [
        PaymentRequest::CARD => 'card_key',
        PaymentRequest::SEPA => 'sepa_key',
        PaymentRequest::PAY_BY_BANK => 'pbb_key',
    ];

    public const ENABLED = [
        PaymentRequest::CARD => 'enable_card',
        PaymentRequest::SEPA => 'enable_sepa',
        PaymentRequest::PAY_BY_BANK => 'enable_pbb',
    ];

    public const DEFAULTS = [
        'status' => 0,
        'environment' => ApiSettings::PRODUCTION,
        'card_key' => '',
        'sepa_key' => '',
        'pbb_key' => '',
        'enable_card' => 1,
        'enable_sepa' => 0,
        'enable_pbb' => 0,
        'integration' => 'redirect',
        'apple_pay' => 0,
        'google_pay' => 0,
        'one_click' => 0,
        'installments' => '',
        'installments_min' => '50',
        'account_currency' => 'EUR',
        'pending_status_id' => 1,
        'approved_status_id' => 2,
        'failed_status_id' => 10,
        'canceled_status_id' => 7,
        'refunded_status_id' => 11,
        'review_status_id' => 1,
        'trust_proxy' => 0,
        'ca_bundle' => '',
        'debug' => 0,
        'sort_order' => 1,
        'secret' => '',
    ];

    /** @var callable */
    private $reader;

    /** @var array|null Settings of extension 1.x, converted, until the settings page is opened */
    private $legacy;

    public function __construct(callable $reader)
    {
        $this->reader = $reader;
        if (($this->reader)(self::PREFIX . 'card_key') === null && ($this->reader)(self::PREFIX . 'card_api_key_live') !== null) {
            $old = [];
            foreach (self::LEGACY_KEYS as $key) {
                $old[self::PREFIX . $key] = ($this->reader)(self::PREFIX . $key);
            }
            $this->legacy = self::migrate(array_filter($old, function ($value) {
                return $value !== null;
            }));
            // Notifications of payments started with 1.x are still checked; the checkout waits for the settings page.
            $this->legacy[self::PREFIX . 'status'] = 0;
        }
    }

    public function get(string $key)
    {
        if ($this->legacy !== null) {
            return $this->legacy[self::PREFIX . $key] ?? (self::DEFAULTS[$key] ?? null);
        }
        $value = ($this->reader)(self::PREFIX . $key);

        return $value === null ? (self::DEFAULTS[$key] ?? null) : $value;
    }

    public function flag(string $key): bool
    {
        return (bool) (int) $this->get($key);
    }

    public function apiKey(string $method): string
    {
        return isset(self::KEYS[$method]) ? trim((string) $this->get(self::KEYS[$method])) : '';
    }

    public function isAvailable(string $method): bool
    {
        return isset(self::ENABLED[$method]) && $this->flag(self::ENABLED[$method]) && $this->apiKey($method) !== '';
    }

    public function api(): ApiSettings
    {
        $settings = new ApiSettings((string) $this->get('environment'), trim((string) $this->get('ca_bundle')) ?: null);
        // Acceptance tests only: constants defined in config.php pointing to an API simulator.
        if (defined('EASYTRANSAC_API_URL')) {
            $settings->apiUrl = (string) constant('EASYTRANSAC_API_URL');
            $settings->scriptBaseUrl = defined('EASYTRANSAC_SCRIPT_URL') ? (string) constant('EASYTRANSAC_SCRIPT_URL') : null;
        }

        return $settings;
    }

    public function gateway(string $method): Gateway
    {
        return new Gateway($this->apiKey(isset(self::KEYS[$method]) ? $method : PaymentRequest::CARD), $this->api());
    }

    public function reader(): NotificationReader
    {
        $keys = [];
        foreach (array_keys(self::KEYS) as $method) {
            $keys[$method] = $this->apiKey($method);
        }

        return new NotificationReader($keys);
    }

    /** @return int[] */
    public function installmentCounts(): array
    {
        $counts = array_map('intval', array_filter(explode(',', (string) $this->get('installments'))));

        return array_values(array_filter($counts, function ($n) { return $n >= 2 && $n <= 12; }));
    }

    public function providers(): array
    {
        $providers = ['card'];
        if ($this->flag('apple_pay')) {
            $providers[] = 'applepay';
        }
        if ($this->flag('google_pay')) {
            $providers[] = 'googlepay';
        }

        return $providers;
    }

    /**
     * Settings of extension 1.x mapped to this version. The environment of 1.x only applied to the Drop-in.
     */
    private const LEGACY_KEYS = ['status', 'card_environment', 'card_integration', 'card_api_key_test', 'card_api_key_live', 'sepa_api_key_live',
        'pbb_api_key_live', 'enable_card', 'enable_sepa', 'enable_pbb', 'apple_pay', 'google_pay', 'one_click', 'debug', 'sort_order',
        'approved_status_id', 'order_status_id', 'failed_status_id', 'canceled_status_id', 'refunded_status_id'];

    public static function migrate(array $old): array
    {
        $new = [];
        $get = function ($key) use ($old) {
            return $old[self::PREFIX . $key] ?? null;
        };
        // 1.x used the Drop-in unless "redirect" was chosen, and its live card key when no test key was set.
        $dropin = strtolower(trim((string) $get('card_integration'))) !== 'redirect';
        $sandbox = in_array($get('card_environment'), ['sandbox', 'test'], true) && $dropin;
        $new['environment'] = $sandbox ? 'sandbox' : 'production';
        $new['card_key'] = (string) ($sandbox && (string) $get('card_api_key_test') !== '' ? $get('card_api_key_test') : $get('card_api_key_live'));
        $new['sepa_key'] = (string) $get('sepa_api_key_live');
        $new['pbb_key'] = (string) $get('pbb_api_key_live');
        $new['integration'] = $dropin ? 'dropin' : 'redirect';
        foreach (['status', 'enable_card', 'enable_sepa', 'enable_pbb', 'apple_pay', 'google_pay', 'one_click', 'debug', 'sort_order',
            'failed_status_id', 'canceled_status_id', 'refunded_status_id'] as $key) {
            if ($get($key) !== null) {
                $new[$key] = $get($key);
            }
        }
        if ($get('approved_status_id') !== null) {
            $new['approved_status_id'] = $get('approved_status_id');
        }
        if ($get('order_status_id') !== null) {
            $new['pending_status_id'] = $get('order_status_id');
        }

        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[self::PREFIX . $key] = $new[$key] ?? $default;
        }

        return $out;
    }
}
