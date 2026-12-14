<?php
class ControllerExtensionPaymentEasytransac extends Controller {
    private function addOrderHistory(int $order_id, int $order_status_id, string $comment = '', bool $notify = false): void {
        if ($order_id <= 0 || $order_status_id <= 0) {
            return;
        }

        if (isset($this->model_checkout_order)) {
            try {
                $this->model_checkout_order->addOrderHistory($order_id, $order_status_id, $comment, $notify);
                return;
            } catch (\Throwable $e) {
                $this->log('[order_history] addOrderHistory_failed order=' . $order_id . ' error=' . $e->getMessage());
            }

            try {
                $this->model_checkout_order->addHistory($order_id, $order_status_id, $comment, $notify);
                return;
            } catch (\Throwable $e) {
                $this->log('[order_history] addHistory_failed order=' . $order_id . ' error=' . $e->getMessage());
            }
        }

        $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `order_status_id` = '" . (int)$order_status_id . "', `date_modified` = NOW() WHERE `order_id` = '" . (int)$order_id . "'");
        $this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET `order_id` = '" . (int)$order_id . "', `order_status_id` = '" . (int)$order_status_id . "', `notify` = '" . (int)$notify . "', `comment` = '" . $this->db->escape($comment) . "', `date_added` = NOW()");
    }

    private function getOrderProducts(int $order_id): array {
        if ($order_id <= 0) {
            return [];
        }

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_product` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `order_product_id` ASC");

        return $query->rows ?: [];
    }

    private function getOrderProductOptions(int $order_id, int $order_product_id): array {
        if ($order_id <= 0 || $order_product_id <= 0) {
            return [];
        }

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_option` WHERE `order_id` = '" . (int)$order_id . "' AND `order_product_id` = '" . (int)$order_product_id . "'");
        $options = [];

        foreach ($query->rows ?: [] as $row) {
            $product_option_id = (int)($row['product_option_id'] ?? 0);

            if ($product_option_id <= 0) {
                continue;
            }

            $product_option_value_id = (int)($row['product_option_value_id'] ?? 0);
            $options[$product_option_id] = $product_option_value_id > 0 ? $product_option_value_id : (string)($row['value'] ?? '');
        }

        return $options;
    }

    private function restoreCartFromOrder(int $order_id): void {
        if ($order_id <= 0) {
            return;
        }

        try {
            if (count($this->cart->getProducts()) > 0) {
                $this->log('[cart] restore skipped reason=cart_not_empty order=' . $order_id);
                return;
            }
        } catch (\Throwable $e) {
            $this->log('[cart] restore cart_check_exception order=' . $order_id . ' error=' . $e->getMessage());
        }

        foreach ($this->getOrderProducts($order_id) as $product) {
            $product_id = (int)($product['product_id'] ?? 0);
            $quantity = (int)($product['quantity'] ?? 0);

            if ($product_id <= 0 || $quantity <= 0) {
                continue;
            }

            try {
                $this->cart->add(
                    $product_id,
                    $quantity,
                    $this->getOrderProductOptions($order_id, (int)($product['order_product_id'] ?? 0))
                );
            } catch (\Throwable $e) {
                $this->log('[cart] restore product_failed order=' . $order_id . ' product=' . $product_id . ' error=' . $e->getMessage());
            }
        }
    }

    private function text(string $key, string $fallback = ''): string {
        $value = $this->language->get($key);

        if (!is_string($value)) {
            return $fallback;
        }

        $value = trim($value);

        if ($value === '' || $value === $key) {
            return $fallback;
        }

        return $value;
    }

    private function getUserMessageFromSdkError(string $raw): string {
        $raw = trim($raw);

        if ($raw === '') {
            return $this->text('error_sdk_unavailable', 'The payment service is temporarily unavailable. Please try again later.');
        }

        if (
            stripos($raw, "not authorized") !== false ||
            stripos($raw, "not allowed") !== false ||
            stripos($raw, "adresse ip") !== false ||
            stripos($raw, "ip") !== false && (stripos($raw, "autor") !== false || stripos($raw, "allow") !== false) ||
            stripos($raw, "signature is incorrect") !== false ||
            stripos($raw, "api key") !== false
        ) {
            return $this->text('error_sdk_configuration', 'Payment is temporarily unavailable due to a configuration issue. Please contact the merchant.');
        }

        if (
            stripos($raw, 'curl error') !== false ||
            stripos($raw, 'timed out') !== false ||
            stripos($raw, 'ssl') !== false ||
            stripos($raw, 'unable to json decode') !== false ||
            stripos($raw, 'malformed or empty') !== false ||
            stripos($raw, 'request has failed') !== false ||
            stripos($raw, 'temporarily unavailable') !== false
        ) {
            return $this->text('error_sdk_unavailable', 'The payment service is temporarily unavailable. Please try again later.');
        }

        return $this->text('error_sdk_unavailable', 'The payment service is temporarily unavailable. Please try again later.');
    }

    private function logSdkFailure(int $order_id, string $method, $response): string {
        $error_message = method_exists($response, 'getErrorMessage') ? trim((string)$response->getErrorMessage()) : '';
        $error_code = method_exists($response, 'getErrorCode') ? (string)$response->getErrorCode() : '';
        $real_response = method_exists($response, 'getRealArrayResponse') ? $response->getRealArrayResponse() : null;

        $this->log(
            '[confirm] order=' . $order_id
            . ' method=' . $method
            . ' sdk_error_code=' . $error_code
            . ' sdk_error=' . ($error_message !== '' ? $error_message : '[empty]')
            . ' sdk_response=' . json_encode($real_response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
        );

        return $error_message;
    }

    private function respondJson(array $payload, ?int $buffer_level = null, string $context = ''): void {
        $unexpected_output = '';

        if ($buffer_level !== null) {
            while (ob_get_level() > $buffer_level) {
                $chunk = ob_get_clean();

                if (is_string($chunk) && $chunk !== '') {
                    $unexpected_output .= $chunk;
                }
            }
        }

        if ($unexpected_output !== '') {
            $clean_output = trim(preg_replace('/\s+/', ' ', strip_tags($unexpected_output)) ?? '');

            if ($clean_output !== '') {
                $prefix = $context !== '' ? '[' . $context . '] ' : '';
                $this->log($prefix . 'unexpected_output=' . $clean_output);
            }
        }

        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if ($json === false) {
            $this->log('[json] encoding_failed=' . json_last_error_msg());

            $json = json_encode([
                'error' => [
                    'warning' => $this->text('error_generic', 'An unexpected error occurred. Please try again.')
                ]
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput($json ?: '{"error":{"warning":"An unexpected error occurred. Please try again."}}');
    }

    private function getRecurringProductSettings(array $cart_products): array {
        foreach ($cart_products as $product) {
            $native_subscription = $this->model_extension_payment_easytransac->getNativeSubscriptionContext($product);

            if ($native_subscription) {
                return $native_subscription;
            }

            $product_id = (int)($product['product_id'] ?? 0);

            if ($product_id <= 0) {
                continue;
            }

            $settings = $this->model_extension_payment_easytransac->getProductSettings($product_id);
            $mode = (string)($settings['et_mode'] ?? 'standard');

            if (in_array($mode, ['multiple', 'rebill'], true)) {
                return $settings;
            }
        }

        return [];
    }

    private function getRecurringValidation(array $cart_products): array {
        try {
            $validation = $this->model_extension_payment_easytransac->getRecurringCartValidation($cart_products);
        } catch (\Throwable $e) {
            $this->log('[recurring] validation_exception=' . $e->getMessage());

            return [
                'valid' => true,
                'reason' => 'exception',
                'message' => ''
            ];
        }

        $valid = !empty($validation['valid']);
        $message = isset($validation['message']) && is_string($validation['message']) ? trim($validation['message']) : '';

        if (!$valid && $message === '') {
            $message = $this->text(
                'error_recurring_cart_with_other_items',
                'Subscription or instalment EasyTransac products must be purchased alone, without other items in the cart.'
            );
        }

        return [
            'valid' => $valid,
            'reason' => isset($validation['reason']) && is_string($validation['reason']) ? $validation['reason'] : 'unknown',
            'message' => $message
        ];
    }

    private function getCartEtModeSafe(array $products): string {
        try {
            return $this->model_extension_payment_easytransac->getCartEtMode($products);
        } catch (\Throwable $e) {
            $this->log('[recurring] cart_mode_exception=' . $e->getMessage());

            return 'standard';
        }
    }

    private function getAvailableMethodCodesSafe(array $products): array {
        try {
            return $this->model_extension_payment_easytransac->getAvailableMethodCodes($products);
        } catch (\Throwable $e) {
            $this->log('[recurring] methods_exception=' . $e->getMessage());

            $codes = [];

            if ($this->config->get('payment_easytransac_enable_card')) {
                $codes[] = 'card';
            }

            if ($this->config->get('payment_easytransac_enable_sepa')) {
                $codes[] = 'sepa';
            }

            if ($this->config->get('payment_easytransac_enable_pbb')) {
                $codes[] = 'pbb';
            }

            return $codes;
        }
    }

    private function buildCheckoutNoticeSafe(array $products): string {
        try {
            return $this->model_extension_payment_easytransac->buildCheckoutNotice($products);
        } catch (\Throwable $e) {
            $this->log('[recurring] notice_exception=' . $e->getMessage());

            return '';
        }
    }

    private function getPayloadValue(array $payload, array $keys, $default = null) {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null && $payload[$key] !== '') {
                return $payload[$key];
            }
        }

        return $default;
    }

    private function getScheduleContext(array $products, array $payload = [], int $order_id = 0): array {
        $settings = $this->getRecurringProductSettings($products);
        $mode = '';
        $period = '';
        $value = null;
        $duration = null;
        $subscription_plan_id = null;
        $source = '';

        if (!$settings && $order_id > 0) {
            $settings = $this->model_extension_payment_easytransac->getOrderNativeSubscriptionContext($order_id);
        }

        if ($settings) {
            $product_mode = (string)($settings['et_mode'] ?? 'standard');
            $source = (string)($settings['source'] ?? '');

            if ($product_mode === 'multiple' && !empty($settings['mp_enabled'])) {
                $mode = 'multiple';
                $period = (($settings['mp_mode'] ?? 'daily') === 'monthly') ? 'monthly' : 'daily';
                $configured_value = (int)($settings['mp_value'] ?? 0);
                $value = $configured_value > 0 ? $configured_value : null;
            } elseif ($product_mode === 'rebill') {
                $mode = 'rebill';
                $period = (string)($settings['rebill_period'] ?? '');
                $configured_value = isset($settings['rebill_value']) ? (int)$settings['rebill_value'] : (int)($settings['cycle'] ?? 0);
                $value = $configured_value > 0 ? $configured_value : null;
                $duration = isset($settings['duration']) ? (int)$settings['duration'] : null;
                $subscription_plan_id = isset($settings['subscription_plan_id']) ? (int)$settings['subscription_plan_id'] : null;
            }
        }

        $multiple_enabled = strtolower((string)$this->getPayloadValue($payload, ['MultiplePayments', 'multiple_payments'], 'no')) === 'yes';
        $has_multiple = $multiple_enabled
            || $this->getPayloadValue($payload, ['MultiplePaymentsStatus', 'multiple_payments_status']) !== null
            || $this->getPayloadValue($payload, ['MultiplePaymentsRepeat', 'multiple_payments_repeat']) !== null
            || $this->getPayloadValue($payload, ['MultiplePaymentsCount', 'multiple_payments_count']) !== null;
        $rebill_enabled = strtolower((string)$this->getPayloadValue($payload, ['Rebill', 'rebill'], 'no')) === 'yes';
        $has_rebill = $rebill_enabled
            || $this->getPayloadValue($payload, ['RebillStatus', 'rebill_status']) !== null
            || $this->getPayloadValue($payload, ['RebillRecurrence', 'rebill_recurrence']) !== null
            || $this->getPayloadValue($payload, ['RebillCount', 'rebill_count']) !== null;

        if ($has_multiple) {
            $mode = 'multiple';

            $payload_period = strtolower((string)$this->getPayloadValue($payload, ['MultiplePaymentsRecurrence', 'multiple_payments_recurrence'], ''));
            if ($payload_period !== '') {
                $period = $payload_period;
            }

            $payload_value = (int)$this->getPayloadValue($payload, ['MultiplePaymentsRepeat', 'multiple_payments_repeat'], 0);
            if ($payload_value <= 0) {
                $payload_value = (int)$this->getPayloadValue($payload, ['MultiplePaymentsCount', 'multiple_payments_count'], 0);
            }

            if ($payload_value > 0) {
                $value = $payload_value;
            }
        } elseif ($has_rebill) {
            $mode = 'rebill';

            $payload_period = strtolower((string)$this->getPayloadValue($payload, ['RebillRecurrence', 'rebill_recurrence'], ''));
            if ($payload_period !== '') {
                $period = $payload_period;
            }

            $payload_value = (int)$this->getPayloadValue($payload, ['RebillCount', 'rebill_count'], 0);
            if ($payload_value > 0) {
                $value = $value !== null ? $value : $payload_value;
            }
        }

        return [
            'enabled' => in_array($mode, ['multiple', 'rebill'], true),
            'mode' => $mode,
            'period' => $period !== '' ? $period : null,
            'value' => $value !== null && $value > 0 ? $value : null,
            'duration' => $duration !== null && $duration > 0 ? $duration : null,
            'subscription_plan_id' => $subscription_plan_id !== null && $subscription_plan_id > 0 ? $subscription_plan_id : null,
            'source' => $source,
        ];
    }

    private function getScheduleStatus(array $payload, string $mode, string $fallback_status = ''): string {
        if ($mode === 'multiple') {
            $status = strtolower(trim((string)$this->getPayloadValue($payload, ['MultiplePaymentsStatus', 'multiple_payments_status'], '')));
            if ($status !== '') {
                return $status;
            }
        }

        if ($mode === 'rebill') {
            $status = strtolower(trim((string)$this->getPayloadValue($payload, ['RebillStatus', 'rebill_status'], '')));
            if ($status !== '') {
                return $status;
            }
        }

        $status = strtolower(trim((string)$this->getPayloadValue($payload, ['Status', 'status'], '')));
        if ($status !== '') {
            return $status;
        }

        return strtolower(trim($fallback_status));
    }

    private function addTransactionActivity(int $order_id, string $message, string $tid = '', ?int $amount = null, string $status = '', string $currency = '', array $payload = []): void {
        $message = trim($message);

        if ($order_id <= 0 || $message === '') {
            return;
        }

        $this->model_extension_payment_easytransac->addTransactionMessage([
            'order_id' => $order_id,
            'tid' => $tid,
            'message' => $message,
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'payload' => $payload ? json_encode($payload) : ''
        ]);
    }

    private function logScheduleEvent(int $order_id, int $cart_id, array $products, array $payload, string $fallback_status = ''): void {
        $context = $this->getScheduleContext($products, $payload, $order_id);

        if (!$context['enabled']) {
            return;
        }

        $tid = trim((string)$this->getPayloadValue($payload, ['Tid', 'tid'], ''));
        if ($tid === '') {
            $this->log('[schedule] skipped reason=missing_tid order=' . $order_id . ' mode=' . $context['mode']);
            return;
        }

        $status = $this->getScheduleStatus($payload, $context['mode'], $fallback_status);
        $original_tid = trim((string)$this->getPayloadValue($payload, ['OriginalPaymentTid', 'original_payment_tid', 'original_tid'], ''));
        $status_element = '';
        $instalment_count = null;
        $instalment_repeat = null;

        if ($context['mode'] === 'multiple') {
            $status_element = strtolower(trim((string)$this->getPayloadValue($payload, ['MultiplePaymentsStatus', 'multiple_payments_status'], '')));
            $payload_count = (int)$this->getPayloadValue($payload, ['MultiplePaymentsCount', 'multiple_payments_count'], 0);
            $payload_repeat = (int)$this->getPayloadValue($payload, ['MultiplePaymentsRepeat', 'multiple_payments_repeat'], 0);
            $instalment_count = $payload_count > 0 ? $payload_count : null;
            $instalment_repeat = $payload_repeat > 0 ? $payload_repeat : ($context['value'] ?? null);
        } elseif ($context['mode'] === 'rebill') {
            $status_element = strtolower(trim((string)$this->getPayloadValue($payload, ['RebillStatus', 'rebill_status'], '')));
            $payload_count = (int)$this->getPayloadValue($payload, ['RebillCount', 'rebill_count'], 0);
            $instalment_count = $payload_count > 0 ? $payload_count : null;
            $instalment_repeat = $context['duration'] ?? null;
        }

        $raw_amount = $this->getPayloadValue($payload, ['Amount', 'amount'], null);
        $amount = null;
        if ($raw_amount !== null && $raw_amount !== '') {
            $amount = (int)round(((float)str_replace(',', '.', (string)$raw_amount)) * 100);
        }

        $this->model_extension_payment_easytransac->upsertSchedule([
            'order_id' => $order_id,
            'cart_id' => $cart_id > 0 ? $cart_id : null,
            'tid' => $tid,
            'original_tid' => $original_tid,
            'mode' => $context['mode'],
            'period' => $context['period'],
            'value' => $context['value'],
            'status' => $status,
            'status_element' => $status_element,
            'amount' => $amount,
            'instalment_count' => $instalment_count,
            'instalment_repeat' => $instalment_repeat,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);

        $this->log(
            '[schedule] order=' . $order_id
            . ' cart=' . $cart_id
            . ' tid=' . $tid
            . ' original_tid=' . ($original_tid !== '' ? $original_tid : 'null')
            . ' mode=' . $context['mode']
            . ' period=' . (($context['period'] ?? null) !== null ? $context['period'] : 'null')
            . ' value=' . (($context['value'] ?? null) !== null ? (string)$context['value'] : 'null')
            . ' status=' . ($status !== '' ? $status : 'null')
            . ' status_element=' . ($status_element !== '' ? $status_element : 'null')
            . ' amount=' . ($amount !== null ? (string)$amount : 'null')
            . ' source=' . (($context['source'] ?? '') !== '' ? $context['source'] : 'module')
            . ' subscription_plan_id=' . (($context['subscription_plan_id'] ?? null) !== null ? (string)$context['subscription_plan_id'] : 'null')
            . ' duration=' . (($context['duration'] ?? null) !== null ? (string)$context['duration'] : 'null')
            . ' instalment=' . ($instalment_count !== null ? (string)$instalment_count : 'null') . '/' . ($instalment_repeat !== null ? (string)$instalment_repeat : 'null')
        );
    }

    private function applyProductPaymentMode(\EasyTransac\Entities\PaymentPageTransaction $transaction, array $cart_products): void {
        $settings = $this->getRecurringProductSettings($cart_products);

        if (!$settings) {
            $this->log('[confirm] standard mode, no rebill/multiple applied');

            return;
        }

        $mode = (string)($settings['et_mode'] ?? 'standard');

        if ($mode === 'multiple' && !empty($settings['mp_enabled'])) {
            $repeat = (int)($settings['mp_value'] ?? 0);
            $period = (($settings['mp_mode'] ?? 'daily') === 'monthly') ? 'monthly' : 'daily';

            if ($repeat <= 0) {
                $this->log('[confirm] MultiplePay invalid repeat value');

                return;
            }

            $transaction
                ->setMultiplePayments('yes')
                ->setMultiplePaymentsRepeat($repeat)
                ->setRecurrence($period);

            $this->log('[confirm] MultiplePay applied period=' . $period . ' repeat=' . $repeat);

            return;
        }

        if ($mode === 'rebill') {
            $period = (string)($settings['rebill_period'] ?? 'daily');

            $transaction
                ->setRebill('yes')
                ->setRecurrence($period);

            $this->log('[confirm] Rebill applied period=' . $period . ' source=' . (string)($settings['source'] ?? 'module') . ' subscription_plan_id=' . (string)($settings['subscription_plan_id'] ?? 'null') . ' duration=' . (string)($settings['duration'] ?? 'null'));

            return;
        }

        $this->log('[confirm] standard mode, no rebill/multiple applied');
    }

    private function sdkBootstrap(): void {
        require_once DIR_SYSTEM . 'library/easytransac/bootstrap.php';
        require_once DIR_SYSTEM . 'library/easytransac/EasyTransac/autoload.php';

        $logs_dir = $this->getLogsDir();
        if (!is_dir($logs_dir)) {
            @mkdir($logs_dir, 0775, true);
        }

        \EasyTransac\Core\Logger::getInstance()->setFilePath(rtrim($logs_dir, '/\\') . DIRECTORY_SEPARATOR);
    }

    private function getLogsDir(): string {
        return DIR_LOGS . 'easytransac/';
    }

    private function getModuleLogFile(): string {
        return $this->getLogsDir() . 'easytransac.txt';
    }

    private function getMethodDisplayData(string $type): array {
        $map = [
            'card' => ['label' => $this->language->get('text_card'), 'file' => 'cb.svg'],
            'sepa' => ['label' => $this->language->get('text_sepa'), 'file' => 'sepa.svg'],
            'pbb'  => ['label' => $this->language->get('text_pbb'), 'file' => 'paybybank.svg']
        ];

        $data = $map[$type] ?? ['label' => ucfirst($type), 'file' => ''];
        $data['icon'] = $data['file'] ? '/catalog/view/theme/default/image/payment/easytransac/' . $data['file'] : '';

        return $data;
    }

    private function log(string $message): void {
        if (!$this->config->get('payment_easytransac_debug')) {
            return;
        }

        $logs_dir = $this->getLogsDir();
        if (!is_dir($logs_dir)) {
            @mkdir($logs_dir, 0775, true);
        }

        @file_put_contents(
            $this->getModuleLogFile(),
            date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL . PHP_EOL,
            FILE_APPEND
        );
    }

    private function getBaseUrl(): string {
        if (defined('HTTPS_SERVER') && HTTPS_SERVER) {
            return rtrim(HTTPS_SERVER, '/') . '/';
        }

        if (defined('HTTP_SERVER') && HTTP_SERVER) {
            return rtrim(HTTP_SERVER, '/') . '/';
        }

        return '/';
    }

    private function getSelectedMethod(): string {
        if (!empty($this->request->post['easytransac_method'])) {
            return (string)$this->request->post['easytransac_method'];
        }

        if (!empty($this->session->data['easytransac_method'])) {
            return (string)$this->session->data['easytransac_method'];
        }

        if ($this->config->get('payment_easytransac_enable_card')) {
            return 'card';
        }

        if ($this->config->get('payment_easytransac_enable_sepa')) {
            return 'sepa';
        }

        if ($this->config->get('payment_easytransac_enable_pbb')) {
            return 'pbb';
        }

        return '';
    }

    private function getApiKey(string $method): string {
        $method = strtolower(trim($method));

        if ($method === 'sepa') {
            return (string)$this->config->get('payment_easytransac_sepa_api_key_live');
        }

        if ($method === 'pbb') {
            return (string)$this->config->get('payment_easytransac_pbb_api_key_live');
        }

        // Same principle as the PrestaShop module: the Drop-in environment chooses
        // the EasyTransac endpoint/script. OpenCart historically exposes one card key;
        // if a future/test key exists we use it for sandbox, otherwise we safely fall back
        // to the configured card API key.
        if ($this->getDropinEnvironment() === 'sandbox') {
            $test_key = (string)$this->config->get('payment_easytransac_card_api_key_test');
            if ($test_key !== '') {
                return $test_key;
            }
        }

        return (string)$this->config->get('payment_easytransac_card_api_key_live');
    }



    private function isCardDropinEnabled(): bool {
        return strtolower(trim((string)$this->config->get('payment_easytransac_card_integration'))) !== 'redirect';
    }

    private function getDropinEnvironment(): string {
        $environment = strtolower(trim((string)$this->config->get('payment_easytransac_card_environment')));

        return $environment === 'sandbox' ? 'sandbox' : 'production';
    }

    private function getDropinScriptUrl(): string {
        return $this->getDropinEnvironment() === 'sandbox'
            ? 'https://sandbox.easytransac.com/api/js/dropin.js'
            : 'https://www.easytransac.com/api/js/dropin.js';
    }

    private function getDropinProviders(): array {
        $providers = ['card'];

        if ($this->config->get('payment_easytransac_apple_pay')) {
            $providers[] = 'applepay';
        }

        if ($this->config->get('payment_easytransac_google_pay')) {
            $providers[] = 'googlepay';
        }

        return array_values(array_unique($providers));
    }

    private function applySdkEnvironment(string $environment): void {
        if (method_exists(\EasyTransac\Core\Services::getInstance(), 'setEnvironment')) {
            \EasyTransac\Core\Services::getInstance()->setEnvironment(
                $environment === 'sandbox'
                    ? \EasyTransac\Core\Services::ENV_SANDBOX
                    : \EasyTransac\Core\Services::ENV_PRODUCTION
            );
        }
    }

    public function dropinSession(): void {
        $this->load->language('extension/payment/easytransac');
        $this->load->model('checkout/order');
        $this->load->model('extension/payment/easytransac');

        $json = ['success' => false, 'data' => ['message' => $this->text('error_dropin_init', 'The card payment form could not be initialized. Please try again or choose another payment method.')]];

        try {
            if (!$this->isCardDropinEnabled() || !$this->config->get('payment_easytransac_enable_card')) {
                $json['data']['message'] = $this->text('error_dropin_unavailable', 'The card payment form is not available.');
                $this->respondJson($json);
                return;
            }

            $order_id = (int)($this->request->get['order_id'] ?? ($this->session->data['order_id'] ?? 0));
            $order_info = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];

            if (!$order_info) {
                $json['data']['message'] = $this->text('error_order', 'Unable to load the order.');
                $this->respondJson($json);
                return;
            }

            $cart_products = $this->cart->getProducts();
            $recurring_validation = $this->getRecurringValidation($cart_products);
            if (!$recurring_validation['valid']) {
                $json['data']['message'] = $recurring_validation['message'];
                $this->respondJson($json);
                return;
            }

            $available_methods = $this->getAvailableMethodCodesSafe($cart_products);
            if (!in_array('card', $available_methods, true)) {
                $json['data']['message'] = $this->text('error_no_method', 'Please choose a payment method.');
                $this->respondJson($json);
                return;
            }

            $api_key = $this->getApiKey('card');
            if ($api_key === '') {
                $json['data']['message'] = $this->text('error_no_api_key', 'Payment configuration is incomplete. Please contact the merchant.');
                $this->respondJson($json);
                return;
            }

            $this->sdkBootstrap();
            $environment = $this->getDropinEnvironment();
            \EasyTransac\Core\Services::getInstance()->setDebug((bool)$this->config->get('payment_easytransac_debug'));
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);
            $this->applySdkEnvironment($environment);

            $amount = (int)round(((float)$order_info['total']) * 100);
            $customer = (new \EasyTransac\Entities\Customer())
                ->setEmail((string)$order_info['email'])
                ->setFirstname((string)$order_info['firstname'])
                ->setLastname((string)$order_info['lastname'])
                ->setAddress(trim((string)$order_info['payment_address_1'] . ' ' . (string)$order_info['payment_address_2']))
                ->setZipCode((string)$order_info['payment_postcode'])
                ->setCity((string)$order_info['payment_city'])
                ->setUid((string)($order_info['customer_id'] ?? $order_id));

            if (method_exists($customer, 'setPhone')) {
                $phone = (string)($order_info['telephone'] ?? '');
                if ($phone !== '') {
                    $customer->setPhone(str_replace('+', '00', $phone));
                }
            }

            if (method_exists($customer, 'setCountry')) {
                $country = (string)($order_info['payment_iso_code_3'] ?? $order_info['payment_iso_code_2'] ?? '');
                if ($country !== '') {
                    $customer->setCountry($country);
                }
            }

            $catalog = $this->getBaseUrl();
            $notify_url = $catalog . 'index.php?route=extension/payment/easytransac/notify';
            $return_url = $catalog . 'index.php?route=extension/payment/easytransac/success&order_id=' . $order_id;
            $cancel_url = $catalog . 'index.php?route=extension/payment/easytransac/cancel&order_id=' . $order_id;
            $lang = strtolower(substr((string)$this->config->get('config_language'), 0, 2)) === 'fr' ? 'FRE' : 'ENG';

            $transaction = (new \EasyTransac\Entities\DropinSessionTransaction())
                ->setAmount($amount)
                ->setClientIP($this->request->server['REMOTE_ADDR'] ?? '127.0.0.1')
                ->setCustomer($customer)
                ->setOrderId((string)$order_id)
                ->setReturnUrl($return_url)
                ->setCancelUrl($cancel_url)
                ->setNotificationUrl($notify_url)
                ->setSecure('yes')
                ->setVersion('OpenCart 3 EasyTransac ' . (string)$this->config->get('payment_easytransac_module_version'))
                ->setDescription('EasyTransac order #' . $order_id)
                ->setLanguage($lang)
                ->setOperationType('payment')
                ->setProviders($this->getDropinProviders());

            if (method_exists($transaction, 'setUserAgent') && !empty($this->request->server['HTTP_USER_AGENT'])) {
                $transaction->setUserAgent($this->request->server['HTTP_USER_AGENT']);
            }

            if ($this->config->get('payment_easytransac_one_click') && (int)($order_info['customer_id'] ?? 0) > 0 && $this->getCartEtModeSafe($cart_products) === 'standard') {
                $transaction->setSaveCard('yes');
            }

            $this->applyProductPaymentMode($transaction, $cart_products);
            $this->log('[dropin] session_request order=' . $order_id . ' amount=' . $amount . ' environment=' . $environment . ' providers=' . implode(',', $this->getDropinProviders()));

            $response = (new \EasyTransac\Requests\DropinSession())->execute($transaction);

            if (!$response || !method_exists($response, 'isSuccess') || !$response->isSuccess()) {
                $sdk_error = $response ? $this->logSdkFailure($order_id, 'dropin', $response) : '';
                $json['data']['message'] = $this->getUserMessageFromSdkError($sdk_error);
                $this->respondJson($json);
                return;
            }

            $session = $response->getContent();
            $token = ($session && method_exists($session, 'getToken')) ? (string)$session->getToken() : '';

            if ($token === '') {
                $json['data']['message'] = $this->text('error_dropin_token', 'EasyTransac did not return a Drop-in session token.');
                $this->respondJson($json);
                return;
            }

            $content = is_object($session) && method_exists($session, 'toArray') ? $session->toArray() : [];
            $request_id = ($session && method_exists($session, 'getRequestId')) ? (string)$session->getRequestId() : (string)($content['RequestId'] ?? '');

            $this->model_extension_payment_easytransac->upsertTransaction([
                'order_id' => $order_id,
                'tid' => (string)($content['Tid'] ?? $content['tid'] ?? ''),
                'request_id' => $request_id,
                'operation_type' => 'payment',
                'payment_method' => 'card',
                'status' => 'dropin_session',
                'amount' => $amount,
                'currency' => (string)($order_info['currency_code'] ?? 'EUR'),
                'payload' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            ]);

            if ((int)($order_info['customer_id'] ?? 0) > 0) {
                $this->model_extension_payment_easytransac->ensureEasytransacCustomerForOrder($order_info);
            }

            $json = [
                'success' => true,
                'data' => [
                    'token' => $token,
                    'requestId' => $request_id,
                    'orderId' => $order_id,
                    'returnUrl' => $return_url,
                    'environment' => $environment,
                    'scriptUrl' => $this->getDropinScriptUrl(),
                    'providers' => $this->getDropinProviders()
                ]
            ];
        } catch (\Throwable $e) {
            $this->log('[dropin] exception=' . $e->getMessage());
            $json['data']['message'] = $this->getUserMessageFromSdkError($e->getMessage());
        }

        $this->respondJson($json);
    }

    private function normalizeEasytransacPayload(array $payload, ?string $raw_body = null): array {
        $normalized = $payload;

        if (!$normalized && is_string($raw_body) && trim($raw_body) !== '') {
            $decoded = json_decode($raw_body, true);

            if (is_array($decoded)) {
                $normalized = $decoded;
            }
        }

        if (isset($normalized['Result']) && is_array($normalized['Result'])) {
            $result = $normalized['Result'];

            if (!empty($normalized['Signature']) && empty($result['Signature'])) {
                $result['Signature'] = $normalized['Signature'];
            }

            if (array_key_exists('Code', $normalized) && !array_key_exists('Code', $result)) {
                $result['Code'] = $normalized['Code'];
            }

            $normalized = $result;
        }

        $canonical_keys = [
            'tid' => 'Tid',
            'status' => 'Status',
            'signature' => 'Signature',
            'order_id' => 'OrderId',
            'orderid' => 'OrderId',
            'message' => 'Message',
            'request_id' => 'RequestId',
            'requestid' => 'RequestId',
            'operation_type' => 'OperationType',
            'operationtype' => 'OperationType',
            'payment_method' => 'PaymentMethod',
            'paymentmethod' => 'PaymentMethod',
            'amount' => 'Amount',
            'currency' => 'Currency',
            'alias' => 'Alias',
            'card_number' => 'CardNumber',
            'cardnumber' => 'CardNumber',
            'amount_refund' => 'AmountRefund',
            'amountrefund' => 'AmountRefund',
        ];

        foreach ($normalized as $key => $value) {
            $lookup = strtolower((string)$key);

            if (isset($canonical_keys[$lookup])) {
                $canonical_key = $canonical_keys[$lookup];

                if (!array_key_exists($canonical_key, $normalized)) {
                    $normalized[$canonical_key] = $value;
                }

                if ((string)$key !== $canonical_key && array_key_exists($canonical_key, $normalized)) {
                    unset($normalized[$key]);
                }
            }
        }

        return is_array($normalized) ? $normalized : [];
    }

    private function getMethodByOperationType(string $operation_type, array $payload = []): string {
        $operation_type = $this->normalizeOperationType($operation_type);

        if ($operation_type === 'debit') {
            return 'sepa';
        }

        if ($operation_type === 'paybybank') {
            return 'pbb';
        }

        $payment_method = strtolower(trim((string)($payload['PaymentMethod'] ?? $payload['payment_method'] ?? '')));

        if (in_array($payment_method, ['sepa', 'debit'], true)) {
            return 'sepa';
        }

        if (in_array($payment_method, ['pbb', 'paybybank', 'pay by bank'], true)) {
            return 'pbb';
        }

        return 'card';
    }

    private function getNotificationClientId(array $payload): string {
        foreach (['ClientId', 'client_id', 'Id', 'id'] as $key) {
            if (!empty($payload[$key])) {
                return trim((string)$payload[$key]);
            }
        }

        if (!empty($payload['Client']) && is_array($payload['Client'])) {
            foreach (['Id', 'id', 'ClientId', 'client_id'] as $key) {
                if (!empty($payload['Client'][$key])) {
                    return trim((string)$payload['Client'][$key]);
                }
            }
        }

        return '';
    }

    private function getPayloadAmountCents(array $payload): int {
        $raw_amount = $payload['Amount'] ?? $payload['amount'] ?? null;

        if ($raw_amount === null || $raw_amount === '') {
            return 0;
        }

        $amount = (float)str_replace(',', '.', (string)$raw_amount);

        return (int)round($amount * 100);
    }

    private function getPayloadRefundAmountCents(array $payload): int {
        $raw_amount = $payload['AmountRefund'] ?? $payload['amount_refund'] ?? $payload['amountrefund'] ?? null;

        if ($raw_amount === null || $raw_amount === '') {
            return 0;
        }

        $amount = (float)str_replace(',', '.', (string)$raw_amount);

        return (int)round($amount * 100);
    }

    private function notificationAmountMatchesOrder(array $order_info, int $amount): bool {
        if ($amount <= 0 || empty($order_info['total'])) {
            return false;
        }

        $order_amount = (int)round(((float)$order_info['total']) * 100);

        return $order_amount === $amount;
    }

    private function notificationCurrencyMatchesOrder(array $order_info, string $currency): bool {
        $order_currency = strtoupper(trim((string)($order_info['currency_code'] ?? '')));
        $currency = strtoupper(trim($currency));

        return $order_currency === '' || $currency === '' || $order_currency === $currency;
    }

    private function getDoneTransactionAmountCents($done_transaction, int $fallback_amount): int {
        if (!is_object($done_transaction) || !method_exists($done_transaction, 'getAmount')) {
            return $fallback_amount;
        }

        $amount = $done_transaction->getAmount();

        if ($amount === null || $amount === '') {
            return $fallback_amount;
        }

        return (int)round(((float)$amount) * 100);
    }

    private function mapOperationType(string $method): string {
        return match ($method) {
            'sepa' => 'debit',
            'pbb' => 'paybybank',
            default => 'payment',
        };
    }

    private function normalizeStatus(string $status): string {
        return strtolower(trim($status));
    }

    private function normalizeOperationType(string $operation_type): string {
        return strtolower(trim($operation_type));
    }

    private function isApprovedStatus(string $status): bool {
        return in_array($this->normalizeStatus($status), ['captured', 'success', 'paid', 'approved'], true);
    }

    private function isFailedStatus(string $status): bool {
        return in_array($this->normalizeStatus($status), ['failed', 'cancelled', 'canceled', 'refused', 'error'], true);
    }

    private function isPendingStatus(string $status): bool {
        return in_array($this->normalizeStatus($status), ['pending', 'created', 'done', 'processing', 'redirected', 'authorized'], true);
    }

    private function shouldDisplaySuccess(string $status, string $operation_type = ''): bool {
        $status = $this->normalizeStatus($status);
        $operation_type = $this->normalizeOperationType($operation_type);

        if ($this->isFailedStatus($status)) {
            return false;
        }

        if ($this->isApprovedStatus($status)) {
            return true;
        }

        if ($operation_type === 'debit' || $operation_type === 'paybybank') {
            return in_array($status, ['pending', 'done', 'processing', 'created', 'redirected', 'authorized'], true);
        }

        return in_array($status, ['pending', 'done', 'redirected', 'authorized'], true);
    }

    private function clearCheckoutSession(bool $clear_cart = false): void {
        $session_keys = [
            'order_id',
            'payment_method',
            'payment_methods',
            'shipping_method',
            'shipping_methods',
            'comment',
            'agree',
            'coupon',
            'reward'
        ];

        foreach ($session_keys as $session_key) {
            unset($this->session->data[$session_key]);
        }

        if ($clear_cart) {
            try {
                $this->cart->clear();
            } catch (\Throwable $e) {
                $this->log('[session] cart clear exception=' . $e->getMessage());
            }
        }

        unset($this->session->data['easytransac_method']);
        unset($this->session->data['easytransac_failed_order_id']);
    }

    private function buildFailureData(int $order_id, array $transaction = [], string $fallback_message = ''): array {
        $this->load->language('extension/payment/easytransac');
        $this->load->model('checkout/order');

        $payload = [];
        if (!empty($transaction['payload'])) {
            $decoded = json_decode((string)$transaction['payload'], true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $products = $this->getOrderProducts($order_id);

        return [
            'heading_title' => $this->language->get('heading_failed_title'),
            'text_message' => $fallback_message ?: $this->language->get('text_payment_failed_default'),
            'text_return_to_cart' => $this->language->get('button_return_to_cart'),
            'text_continue' => $this->language->get('button_continue_shopping'),
            'text_cart_cleared' => '',
            'order_id' => $order_id,
            'transaction_status' => $transaction['status'] ?? ($payload['Status'] ?? ''),
            'transaction_tid' => $transaction['tid'] ?? ($payload['Tid'] ?? ''),
            'transaction_method' => $transaction['payment_method'] ?? ($payload['PaymentMethod'] ?? ''),
            'transaction_amount' => !empty($transaction['amount']) ? number_format(((int)$transaction['amount']) / 100, 2, '.', ' ') : '',
            'transaction_currency' => $transaction['currency'] ?? ($payload['Currency'] ?? ''),
            'transaction_message' => $payload['Message'] ?? $fallback_message,
            'products' => $products,
            'cart' => $this->url->link('checkout/cart'),
            'continue' => $this->url->link('common/home'),
            'header' => $this->load->controller('common/header'),
            'footer' => $this->load->controller('common/footer'),
            'column_left' => $this->load->controller('common/column_left'),
            'column_right' => $this->load->controller('common/column_right'),
            'content_top' => $this->load->controller('common/content_top'),
            'content_bottom' => $this->load->controller('common/content_bottom')
        ];
    }

    private function buildSuccessData(int $order_id, array $transaction = []): array {
        $this->load->language('extension/payment/easytransac');
        $this->load->model('checkout/order');

        $order_info = $this->model_checkout_order->getOrder($order_id);

        $payload = [];
        if (!empty($transaction['payload'])) {
            $decoded = json_decode((string)$transaction['payload'], true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $products = $this->getOrderProducts($order_id);

        $method_code = strtolower((string)($this->session->data['easytransac_method'] ?? ''));
        if (!$method_code) {
            $operation_type = $this->normalizeOperationType((string)($transaction['operation_type'] ?? ($payload['OperationType'] ?? '')));
            if ($operation_type === 'debit') {
                $method_code = 'sepa';
            } elseif ($operation_type === 'paybybank') {
                $method_code = 'pbb';
            }

            $raw_method = strtolower((string)($transaction['payment_method'] ?? ($payload['PaymentMethod'] ?? '')));
            if (!$method_code && in_array($raw_method, ['page', 'payment', 'card', 'credit card', 'creditcard'], true)) {
                $method_code = 'card';
            } elseif (!$method_code && in_array($raw_method, ['debit', 'sepa'], true)) {
                $method_code = 'sepa';
            } elseif (!$method_code && in_array($raw_method, ['paybybank', 'pbb', 'instant transfer'], true)) {
                $method_code = 'pbb';
            }
        }

        $method_display = $this->getMethodDisplayData($method_code);
        $amount = !empty($transaction['amount'])
            ? number_format(((int)$transaction['amount']) / 100, 2, '.', ' ')
            : (!empty($order_info['total']) ? number_format((float)$order_info['total'], 2, '.', ' ') : '');

        $status = $this->normalizeStatus((string)($transaction['status'] ?? ($payload['Status'] ?? '')));
        $operation_type = $this->normalizeOperationType((string)($transaction['operation_type'] ?? ($payload['OperationType'] ?? '')));
        $success_message = $this->language->get('text_payment_success_message');

        if ($operation_type === 'debit' || $operation_type === 'paybybank' || ($status && !$this->isApprovedStatus($status))) {
            $success_message = $this->language->get('text_payment_pending_message');
        }

        return [
            'heading_title' => $this->language->get('heading_success_title'),
            'text_message' => $success_message,
            'text_order_details' => $this->language->get('text_order_details'),
            'text_products' => $this->language->get('text_products'),
            'text_order_reference' => $this->language->get('text_order_reference'),
            'text_payment_status_label' => $this->language->get('text_payment_status_label'),
            'text_payment_method_label' => $this->language->get('text_payment_method_label'),
            'text_transaction_reference' => $this->language->get('text_transaction_reference'),
            'text_total_paid' => $this->language->get('text_total_paid'),
            'text_view_orders' => $this->language->get('button_view_orders'),
            'text_continue' => $this->language->get('button_continue_shopping'),
            'order_id' => $order_id,
            'order_reference' => $order_info['order_id'] ?? $order_id,
            'transaction_status' => $transaction['status'] ?? ($payload['Status'] ?? ''),
            'transaction_tid' => $transaction['tid'] ?? ($payload['Tid'] ?? ''),
            'transaction_method' => $method_display['label'] ?? ($transaction['payment_method'] ?? ($payload['PaymentMethod'] ?? '')),
            'transaction_method_icon' => $method_display['icon'] ?? '',
            'transaction_amount' => $amount,
            'transaction_currency' => $transaction['currency'] ?? ($payload['Currency'] ?? ($order_info['currency_code'] ?? 'EUR')),
            'products' => $products,
            'continue' => $this->url->link('common/home'),
            'orders' => $this->url->link('account/order'),
            'header' => $this->load->controller('common/header'),
            'footer' => $this->load->controller('common/footer'),
            'column_left' => $this->load->controller('common/column_left'),
            'column_right' => $this->load->controller('common/column_right'),
            'content_top' => $this->load->controller('common/content_top'),
            'content_bottom' => $this->load->controller('common/content_bottom')
        ];
    }

    public function index(): string {
        try {
            $this->load->language('extension/payment/easytransac');
            $this->load->model('extension/payment/easytransac');

            if (!isset($this->session->data['payment_method'])) {
                return '';
            }

            $cart_products = $this->cart->getProducts();
            $recurring_validation = $this->getRecurringValidation($cart_products);
            $cart_mode = $this->getCartEtModeSafe($cart_products);
            $available_methods = $this->getAvailableMethodCodesSafe($cart_products);

            $data['payment_easytransac_description'] = $this->config->get('payment_easytransac_description');
            $data['methods'] = [];
            $data['confirm_url'] = $this->url->link('extension/payment/easytransac/confirm');
            $data['validate_url'] = $this->url->link('extension/payment/easytransac/validate');
            $data['list_cards_url'] = $this->url->link('extension/payment/easytransac/listCards');
            $data['one_click_url'] = $this->url->link('extension/payment/easytransac/oneClick');
            $data['dropin_session_url'] = $this->url->link('extension/payment/easytransac/dropinSession');
            $data['dropin_enabled'] = $this->isCardDropinEnabled();
            $data['dropin_script_url'] = $this->getDropinScriptUrl();
            $data['dropin_environment'] = $this->getDropinEnvironment();
            $dropin_providers = $this->getDropinProviders();
            $data['dropin_providers'] = json_encode($dropin_providers);
            $data['dropin_wallet_notice_enabled'] = count($dropin_providers) > 1;
            $data['text_dropin_wallet_notice'] = $this->text('text_dropin_wallet_notice', 'Apple Pay et Google Pay peuvent ne pas apparaitre si votre appareil, votre navigateur ou le domaine marchand ne sont pas compatibles.');
            $data['button_confirm'] = $this->text('button_confirm', 'Confirm order');
            $data['button_oneclick_pay'] = $this->text('button_oneclick_pay', 'Pay with saved card');
            $data['button_oneclick_other'] = $this->text('button_oneclick_other', 'Use another card');
            $data['text_loading'] = $this->text('text_loading', 'Loading...');
            $data['text_oneclick_title'] = $this->text('text_oneclick_title', 'Saved card');
            $data['text_oneclick_choose'] = $this->text('text_oneclick_choose', 'Choose a saved card');
            $data['text_oneclick_empty'] = $this->text('text_oneclick_empty', 'No saved card is available.');
            $data['recurring_error'] = $recurring_validation['message'];
            $data['recurring_notice'] = in_array($cart_mode, ['multiple', 'rebill'], true)
                ? $this->buildCheckoutNoticeSafe($cart_products)
                : '';
            $data['text_secure_note'] = $this->text('text_secure_note', 'Secure payment via EasyTransac.');
            $data['text_no_available_methods'] = $this->text('text_no_available_methods', 'No EasyTransac payment method is currently available for this cart.');
            $data['error_no_method'] = $this->text('error_no_method', 'Please choose a payment method.');
            $data['error_generic'] = $this->text('error_generic', 'An unexpected error occurred. Please try again.');
            $data['one_click_enabled'] = !$data['dropin_enabled']
                && (bool)$this->config->get('payment_easytransac_one_click')
                && $this->customer->isLogged()
                && in_array('card', $available_methods, true)
                && $cart_mode === 'standard';

            if (in_array('card', $available_methods, true)) {
                $display = $this->getMethodDisplayData('card');
                $data['methods'][] = ['code' => 'card', 'label' => $display['label'], 'icon' => $display['icon']];
            }
            if (in_array('sepa', $available_methods, true)) {
                $display = $this->getMethodDisplayData('sepa');
                $data['methods'][] = ['code' => 'sepa', 'label' => $display['label'], 'icon' => $display['icon']];
            }
            if (in_array('pbb', $available_methods, true)) {
                $display = $this->getMethodDisplayData('pbb');
                $data['methods'][] = ['code' => 'pbb', 'label' => $display['label'], 'icon' => $display['icon']];
            }

            $selected_method = $this->session->data['easytransac_method'] ?? '';
            if (!$selected_method || !in_array($selected_method, $available_methods, true)) {
                $selected_method = $available_methods[0] ?? '';
            }
            $data['selected_method'] = $selected_method;

            return $this->load->view('extension/payment/easytransac', $data);
        } catch (\Throwable $e) {
            $this->log('[index] exception=' . $e->getMessage() . ' file=' . $e->getFile() . ':' . $e->getLine());

            return '<div class="alert alert-danger">' . $this->text('error_generic', 'An unexpected error occurred. Please try again.') . '</div>';
        }
    }

    public function validate(): void {
        $buffer_level = ob_get_level();
        $this->load->language('extension/payment/easytransac');

        try {
            $this->load->model('extension/payment/easytransac');

            $cart_products = $this->cart->getProducts();
            $recurring_validation = $this->getRecurringValidation($cart_products);
            $cart_valid = $recurring_validation['valid'];
            $cart_mode = $this->getCartEtModeSafe($cart_products);

            $json = [
                'error' => $recurring_validation['message'],
                'notice' => in_array($cart_mode, ['multiple', 'rebill'], true)
                    ? $this->buildCheckoutNoticeSafe($cart_products)
                    : '',
                'valid' => $cart_valid,
            ];
        } catch (\Throwable $e) {
            $this->log('[validate] exception=' . $e->getMessage() . ' file=' . $e->getFile() . ':' . $e->getLine());
            $json = [
                'error' => '',
                'notice' => '',
                'valid' => true
            ];
        }

        $this->respondJson($json, $buffer_level, 'validate');
    }

    public function listCards(): void {
        $this->load->language('extension/payment/easytransac');
        $this->load->model('extension/payment/easytransac');

        $json = [
            'status' => 0,
            'packet' => []
        ];

        if (!$this->customer->isLogged() || !$this->config->get('payment_easytransac_one_click') || !$this->config->get('payment_easytransac_enable_card')) {
            $this->respondJson($json);
            return;
        }

        $api_key = $this->getApiKey('card');
        $easytransac_customer = $this->model_extension_payment_easytransac->getEasytransacCustomerByCustomerId((int)$this->customer->getId());
        $client_id = trim((string)($easytransac_customer['client_id'] ?? ''));

        if ($api_key === '' || $client_id === '') {
            $this->log('[oneclick:listcards] skipped reason=' . ($api_key === '' ? 'missing_api_key' : 'missing_client_id') . ' customer=' . (int)$this->customer->getId());
            $this->respondJson($json);
            return;
        }

        try {
            $this->sdkBootstrap();
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

            $customer = (new \EasyTransac\Entities\Customer())->setClientId($client_id);
            $response = (new \EasyTransac\Requests\CreditCardsList())->execute($customer);

            if ($response->isSuccess()) {
                $content = $response->getContent();

                if ($content && method_exists($content, 'getCreditCards')) {
                    foreach ((array)$content->getCreditCards() as $card) {
                        if (!is_object($card)) {
                            continue;
                        }

                        $alias = method_exists($card, 'getAlias') ? (string)$card->getAlias() : '';

                        if ($alias === '') {
                            continue;
                        }

                        $year = method_exists($card, 'getYear') ? (string)$card->getYear() : '';

                        $json['packet'][] = [
                            'Alias' => $alias,
                            'CardNumber' => method_exists($card, 'getNumber') ? (string)$card->getNumber() : '',
                            'CardYear' => $year !== '' ? substr($year, -2) : '',
                            'CardMonth' => method_exists($card, 'getMonth') ? (string)$card->getMonth() : '',
                        ];
                    }
                }

                $json['status'] = !empty($json['packet']) ? 1 : 0;
            } else {
                $this->log('[oneclick:listcards] sdk_error=' . $response->getErrorMessage());
            }
        } catch (\Throwable $e) {
            $this->log('[oneclick:listcards] exception=' . $e->getMessage());
        }

        $this->respondJson($json);
    }

    public function oneClick(): void {
        $this->load->language('extension/payment/easytransac');
        $this->load->model('checkout/order');
        $this->load->model('extension/payment/easytransac');

        $json = [];
        $order_id = (int)($this->request->get['order_id'] ?? ($this->session->data['order_id'] ?? 0));
        $alias = trim(strip_tags((string)($this->request->post['Alias'] ?? $this->request->post['alias'] ?? '')));

        if (!$this->customer->isLogged() || !$this->config->get('payment_easytransac_one_click') || !$this->config->get('payment_easytransac_enable_card')) {
            $json['error']['warning'] = $this->text('error_oneclick_unavailable', 'Saved-card payment is not available.');
            $this->respondJson($json);
            return;
        }

        if ($alias === '') {
            $json['error']['warning'] = $this->text('error_oneclick_alias', 'Please choose a saved card.');
            $this->respondJson($json);
            return;
        }

        $order_info = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];

        if (!$order_info || (int)($order_info['customer_id'] ?? 0) !== (int)$this->customer->getId()) {
            $json['error']['warning'] = $this->text('error_order', 'Unable to load the order.');
            $this->respondJson($json);
            return;
        }

        $cart_products = $this->cart->getProducts();
        $recurring_validation = $this->getRecurringValidation($cart_products);
        $cart_mode = $this->getCartEtModeSafe($cart_products);

        if (!$recurring_validation['valid'] || $cart_mode !== 'standard') {
            $json['error']['warning'] = $recurring_validation['message'] ?: $this->text('error_oneclick_recurring', 'Saved-card payment is not available for instalments or subscriptions.');
            $this->respondJson($json);
            return;
        }

        $api_key = $this->getApiKey('card');
        $easytransac_customer = $this->model_extension_payment_easytransac->getEasytransacCustomerByCustomerId((int)$this->customer->getId());
        $client_id = trim((string)($easytransac_customer['client_id'] ?? ''));

        if ($api_key === '' || $client_id === '') {
            $json['error']['warning'] = $this->text('error_oneclick_unavailable', 'Saved-card payment is not available.');
            $this->log('[oneclick] rejected reason=' . ($api_key === '' ? 'missing_api_key' : 'missing_client_id') . ' order=' . $order_id . ' customer=' . (int)$this->customer->getId());
            $this->respondJson($json);
            return;
        }

        $amount = (int)round(((float)$order_info['total']) * 100);
        $return_url = $this->getBaseUrl() . 'index.php?route=extension/payment/easytransac/success&order_id=' . $order_id;
        $failed_url = $this->url->link('extension/payment/easytransac/failed', 'order_id=' . $order_id);

        try {
            $this->sdkBootstrap();
            \EasyTransac\Core\Services::getInstance()->setDebug((bool)$this->config->get('payment_easytransac_debug'));
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

            $transaction = (new \EasyTransac\Entities\OneClickTransaction())
                ->setAlias($alias)
                ->setAmount($amount)
                ->setOrderId((string)$order_id)
                ->setUid((string)($order_info['customer_id'] ?? $order_id))
                ->setClientId($client_id)
                ->setSecure('yes')
                ->setReturnUrl($return_url)
                ->setDescription('EasyTransac one-click order #' . $order_id)
                ->setLanguage(substr((string)$this->config->get('config_language'), 0, 2));

            $response = (new \EasyTransac\Requests\OneClickPayment())->execute($transaction);

            if (!$response->isSuccess()) {
                $sdk_error = $this->logSdkFailure($order_id, 'oneclick', $response);
                $json['error']['warning'] = $this->getUserMessageFromSdkError($sdk_error);
                $this->respondJson($json);
                return;
            }

            $done_transaction = $response->getContent();
            $content = is_object($done_transaction) && method_exists($done_transaction, 'toArray') ? $done_transaction->toArray() : [];
            $status = $this->normalizeStatus(is_object($done_transaction) && method_exists($done_transaction, 'getStatus') ? (string)$done_transaction->getStatus() : (string)($content['Status'] ?? 'pending'));
            $tid = is_object($done_transaction) && method_exists($done_transaction, 'getTid') ? (string)$done_transaction->getTid() : (string)($content['Tid'] ?? '');
            $request_id = is_object($done_transaction) && method_exists($done_transaction, 'getRequestId') ? (string)$done_transaction->getRequestId() : (string)($content['RequestId'] ?? '');
            $response_amount = $this->getDoneTransactionAmountCents($done_transaction, $amount);
            $secure_url = is_object($done_transaction) && method_exists($done_transaction, 'getSecureUrl') ? (string)$done_transaction->getSecureUrl() : (string)($content['3DSecureUrl'] ?? '');

            if ($this->isApprovedStatus($status) && $response_amount !== $amount) {
                $this->log('[oneclick] amount_mismatch order=' . $order_id . ' tid=' . $tid . ' paid_amount=' . $response_amount . ' order_amount=' . $amount);
                $status = 'failed';
                $content['Message'] = trim((string)($content['Message'] ?? '') . ' EasyTransac one-click amount mismatch.');
            }

            $this->model_extension_payment_easytransac->upsertTransaction([
                'order_id' => $order_id,
                'tid' => $tid,
                'request_id' => $request_id,
                'operation_type' => 'payment',
                'payment_method' => 'oneclick',
                'status' => $secure_url !== '' ? 'pending' : $status,
                'amount' => $response_amount,
                'currency' => (string)($order_info['currency_code'] ?? 'EUR'),
                'payload' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            ]);

            if ($secure_url !== '') {
                $pending_status_id = (int)$this->config->get('payment_easytransac_order_status_id');
                if ($pending_status_id) {
                    $this->addOrderHistory($order_id, $pending_status_id, 'EasyTransac one-click: 3D Secure redirect.', true);
                }
                $this->addTransactionActivity($order_id, 'EasyTransac one-click: 3D Secure redirect.', $tid, $response_amount, 'pending', (string)($order_info['currency_code'] ?? 'EUR'), $content);
                $json['redirect'] = $secure_url;
                $this->respondJson($json);
                return;
            }

            $order_status_id = (int)$this->config->get('payment_easytransac_failed_status_id');
            if ($this->isApprovedStatus($status)) {
                $order_status_id = (int)$this->config->get('payment_easytransac_approved_status_id');
            } elseif ($this->isPendingStatus($status)) {
                $order_status_id = (int)$this->config->get('payment_easytransac_order_status_id');
            }

            $message = (string)($content['Message'] ?? ('EasyTransac one-click: ' . $status));
            if ($order_status_id) {
                $this->addOrderHistory($order_id, $order_status_id, 'EasyTransac one-click: ' . $status . ($message ? ' - ' . $message : ''), true);
            }

            $this->addTransactionActivity($order_id, $message, $tid, $response_amount, $status, (string)($order_info['currency_code'] ?? 'EUR'), $content);

            if ($this->shouldDisplaySuccess($status, 'payment')) {
                $json['redirect'] = $return_url;
            } else {
                $this->session->data['easytransac_failed_order_id'] = $order_id;
                $json['redirect'] = $failed_url;
            }
        } catch (\Throwable $e) {
            $this->log('[oneclick] order=' . $order_id . ' exception=' . $e->getMessage());
            $json['error']['warning'] = $this->getUserMessageFromSdkError($e->getMessage());
        }

        $this->respondJson($json);
    }

    public function confirm(): void {
        $this->load->language('extension/payment/easytransac');
        $json = [];
        $buffer_level = ob_get_level();

        ob_start();

        try {
        $order_id = (int)($this->request->get['order_id'] ?? ($this->session->data['order_id'] ?? 0));

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/easytransac');

        $order_info = $this->model_checkout_order->getOrder($order_id);

        if (!$order_info) {
            $json['error']['warning'] = $this->text('error_order', 'Unable to load the order.');
        }

        $cart_products = $this->cart->getProducts();
        $recurring_validation = $this->getRecurringValidation($cart_products);
        if (!$recurring_validation['valid']) {
            $json['error']['warning'] = $recurring_validation['message'];
            $this->respondJson($json, $buffer_level, 'confirm');
            return;
        }

        $cart_mode = $this->getCartEtModeSafe($cart_products);
        $available_methods = $this->getAvailableMethodCodesSafe($cart_products);

        $method = $this->getSelectedMethod();
        $this->session->data['easytransac_method'] = $method;

        if (!$method) {
            $json['error']['warning'] = $this->text('error_no_method', 'Please choose a payment method.');
        }

        if ($method && !in_array($method, $available_methods, true)) {
            $json['error']['warning'] = $this->text('error_no_method', 'Please choose a payment method.');
        }

        if ($method === 'card' && $this->isCardDropinEnabled()) {
            $json['error']['warning'] = $this->text('error_dropin_use_form', 'Please use the embedded card payment form.');
        }

        if ($method === 'pbb' && in_array($cart_mode, ['multiple', 'rebill', 'mixed'], true)) {
            $json['error']['warning'] = $this->text('error_pbb_not_available_recurring', 'Instant transfer (Pay by Bank) is not available for EasyTransac instalments or subscriptions. Please choose card or SEPA direct debit.');
        }

        $api_key = $this->getApiKey($method);
        if (!$api_key) {
            $json['error']['warning'] = $this->text('error_no_api_key', 'Payment configuration is incomplete. Please contact the merchant.');
        }

        if ($json) {
            $this->respondJson($json, $buffer_level, 'confirm');
            return;
        }

        $this->sdkBootstrap();

        \EasyTransac\Core\Services::getInstance()->setDebug((bool)$this->config->get('payment_easytransac_debug'));
        \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

        $operation_type = $this->mapOperationType($method);
        $amount = (int)round(((float)$order_info['total']) * 100);

        $customer = (new \EasyTransac\Entities\Customer())
            ->setEmail((string)$order_info['email'])
            ->setFirstname((string)$order_info['firstname'])
            ->setLastname((string)$order_info['lastname'])
            ->setAddress(trim((string)$order_info['payment_address_1'] . ' ' . (string)$order_info['payment_address_2']))
            ->setZipCode((string)$order_info['payment_postcode'])
            ->setCity((string)$order_info['payment_city'])
            ->setUid((string)($order_info['customer_id'] ?? $order_id));

        $catalog = $this->getBaseUrl();
        $notify_url = $catalog . 'index.php?route=extension/payment/easytransac/notify';
        $return_url = $catalog . 'index.php?route=extension/payment/easytransac/success&order_id=' . $order_id;
        $cancel_url = $catalog . 'index.php?route=extension/payment/easytransac/cancel&order_id=' . $order_id;

        $this->log('[confirm] order=' . $order_id . ' method=' . $method . ' return_url=' . $return_url . ' cancel_url=' . $cancel_url . ' notify_url=' . $notify_url);

        try {
            if ($method === 'pbb') {
                $entity = (new \EasyTransac\Entities\PayByBank())
                    ->setAmount($amount)
                    ->setClientIp($this->request->server['REMOTE_ADDR'] ?? '127.0.0.1')
                    ->setCustomer($customer)
                    ->setOrderId((string)$order_id)
                    ->setDescription('EasyTransac order #' . $order_id)
                    ->setLanguage(substr((string)$this->config->get('config_language'), 0, 2))
                    ->setReturnUrl($return_url);

                $request = new \EasyTransac\Requests\PayByBank();
                $response = $request->execute($entity);
            } else {
                $transaction = (new \EasyTransac\Entities\PaymentPageTransaction())
                    ->setAmount($amount)
                    ->setClientIP($this->request->server['REMOTE_ADDR'] ?? '127.0.0.1')
                    ->setCustomer($customer)
                    ->setOrderId((string)$order_id)
                    ->setOperationType($operation_type)
                    ->setReturnUrl($return_url)
                    ->setCancelUrl($cancel_url)
                    ->setSecure('yes')
                    ->setDescription('EasyTransac order #' . $order_id)
                    ->setLanguage(substr((string)$this->config->get('config_language'), 0, 2));

                if ($method === 'card' && $cart_mode === 'standard' && $this->config->get('payment_easytransac_one_click') && (int)($order_info['customer_id'] ?? 0) > 0) {
                    $transaction->setSaveCard('yes');
                    $this->log('[confirm] SaveCard enabled for customer=' . (int)$order_info['customer_id'] . ' order=' . $order_id);
                }

                $this->applyProductPaymentMode($transaction, $cart_products);

                $request = new \EasyTransac\Requests\PaymentPage();
                $response = $request->execute($transaction);
            }

            if ($response->isSuccess()) {
                $content_object = $response->getContent();
                $content = method_exists($content_object, 'toArray') ? $content_object->toArray() : [];
                $redirect = '';

                foreach (['getPageUrl', 'getRedirectUrl', 'getMandateUrl', 'getSecureUrl'] as $getter) {
                    if (method_exists($content_object, $getter)) {
                        $candidate = (string)$content_object->{$getter}();

                        if ($candidate !== '') {
                            $redirect = $candidate;
                            break;
                        }
                    }
                }

                if (!$redirect) {
                    $redirect = (string)($content['PageUrl'] ?? $content['RedirectUrl'] ?? $content['MandateUrl'] ?? $content['3DSecureUrl'] ?? $content['Url'] ?? $content['url'] ?? '');
                }

                $this->model_extension_payment_easytransac->upsertTransaction([
                    'order_id' => $order_id,
                    'tid' => (string)($content['Tid'] ?? $content['tid'] ?? ''),
                    'request_id' => (string)($content['RequestId'] ?? $content['requestId'] ?? ''),
                    'operation_type' => $operation_type,
                    'payment_method' => $method,
                    'status' => 'redirected',
                    'amount' => $amount,
                    'currency' => (string)($order_info['currency_code'] ?? 'EUR'),
                    'payload' => json_encode($content)
                ]);

                if ((int)($order_info['customer_id'] ?? 0) > 0) {
                    $this->model_extension_payment_easytransac->ensureEasytransacCustomerForOrder($order_info);
                }

                $this->logScheduleEvent(
                    $order_id,
                    (int)($order_info['cart_id'] ?? 0),
                    $cart_products,
                    $content,
                    'redirected'
                );

                $pending_status_id = (int)$this->config->get('payment_easytransac_order_status_id');
                if ($pending_status_id) {
                    $this->addOrderHistory($order_id, $pending_status_id, 'EasyTransac: customer redirected to hosted payment page.', true);
                }

                $this->addTransactionActivity(
                    $order_id,
                    'Customer redirected to hosted payment page.',
                    (string)($content['Tid'] ?? $content['tid'] ?? ''),
                    $amount,
                    'redirected',
                    (string)($order_info['currency_code'] ?? 'EUR'),
                    $content
                );

                if ($redirect) {
                    $json['redirect'] = $redirect;
                } else {
                    $json['error']['warning'] = 'EasyTransac response did not provide a redirect URL.';
                }
            } else {
                $sdk_error = $this->logSdkFailure($order_id, $method, $response);
                $json['error']['warning'] = $this->getUserMessageFromSdkError($sdk_error);
            }
        } catch (\Throwable $e) {
            $this->log('[confirm] order=' . $order_id . ' exception=' . $e->getMessage());
            $json['error']['warning'] = $this->getUserMessageFromSdkError($e->getMessage());
        }

        } catch (\Throwable $e) {
            $this->log('[confirm] fatal=' . $e->getMessage() . ' file=' . $e->getFile() . ':' . $e->getLine());
            $json['error']['warning'] = $this->getUserMessageFromSdkError($e->getMessage());
        }

        $this->respondJson($json, $buffer_level, 'confirm');
    }


    private function refreshPaymentStatusFromApi(int $order_id, array $transaction): array {
        if ($order_id <= 0) {
            return $transaction;
        }

        $current_status = $this->normalizeStatus((string)($transaction['status'] ?? ''));

        if ($current_status !== '' && $current_status !== 'dropin_session' && !$this->isPendingStatus($current_status)) {
            return $transaction;
        }

        $api_key = $this->getApiKey('card');

        if ($api_key === '') {
            $this->log('[success] payment_status skipped reason=missing_api_key order=' . $order_id);
            return $transaction;
        }

        try {
            $this->sdkBootstrap();
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

            $entity = (new \EasyTransac\Entities\PaymentStatus())
                ->setOrderId((string)$order_id)
                ->setLanguage(substr((string)$this->config->get('config_language'), 0, 2));

            if (!empty($transaction['tid'])) {
                $entity->setTid((string)$transaction['tid']);
            } elseif (!empty($transaction['request_id'])) {
                $entity->setRequestId((string)$transaction['request_id']);
            }

            $response = (new \EasyTransac\Requests\PaymentStatus())->execute($entity);

            if (!$response || !method_exists($response, 'isSuccess') || !$response->isSuccess()) {
                $message = $response && method_exists($response, 'getErrorMessage') ? (string)$response->getErrorMessage() : '';
                $this->log('[success] payment_status failed order=' . $order_id . ($message !== '' ? ' message=' . $message : ''));
                return $transaction;
            }

            $content_object = $response->getContent();
            $content = is_object($content_object) && method_exists($content_object, 'toArray') ? $content_object->toArray() : [];

            if (!$content && is_object($content_object)) {
                foreach (['Tid' => 'getTid', 'RequestId' => 'getRequestId', 'OperationType' => 'getOperationType', 'PaymentMethod' => 'getPaymentMethod', 'Status' => 'getStatus', 'Amount' => 'getAmount'] as $key => $getter) {
                    if (method_exists($content_object, $getter)) {
                        $value = $content_object->{$getter}();
                        if ($value !== null && $value !== '') {
                            $content[$key] = $value;
                        }
                    }
                }
            }

            $tid = trim((string)($content['Tid'] ?? ($content['tid'] ?? ($transaction['tid'] ?? ''))));
            $status = $this->normalizeStatus((string)($content['Status'] ?? ($content['status'] ?? '')));

            if ($tid === '' && $status === '') {
                $this->log('[success] payment_status empty order=' . $order_id);
                return $transaction;
            }

            $amount = (int)($transaction['amount'] ?? 0);
            $raw_amount = $content['Amount'] ?? ($content['amount'] ?? null);
            if ($raw_amount !== null && $raw_amount !== '') {
                $amount = (int)round(((float)str_replace(',', '.', (string)$raw_amount)) * 100);
            }

            $operation_type = $this->normalizeOperationType((string)($content['OperationType'] ?? ($content['operation_type'] ?? ($transaction['operation_type'] ?? 'payment'))));
            $payment_method = strtolower(trim((string)($content['PaymentMethod'] ?? ($content['payment_method'] ?? ($transaction['payment_method'] ?? 'card')))));
            $currency = (string)($content['Currency'] ?? ($content['currency'] ?? ($transaction['currency'] ?? 'EUR')));

            $this->model_extension_payment_easytransac->upsertTransaction([
                'order_id' => $order_id,
                'tid' => $tid,
                'request_id' => (string)($content['RequestId'] ?? ($content['request_id'] ?? ($transaction['request_id'] ?? ''))),
                'operation_type' => $operation_type !== '' ? $operation_type : 'payment',
                'payment_method' => $payment_method !== '' ? $payment_method : 'card',
                'status' => $status !== '' ? $status : $current_status,
                'amount' => $amount,
                'currency' => $currency,
                'payload' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            ]);

            $order_products = $this->getOrderProducts($order_id);

            $order_info = $this->model_checkout_order->getOrder($order_id);
            $this->logScheduleEvent($order_id, (int)($order_info['cart_id'] ?? 0), is_array($order_products) ? $order_products : [], $content, $status);
            $this->log('[success] payment_status refreshed order=' . $order_id . ' status=' . ($status !== '' ? $status : 'empty') . ' tid=' . ($tid !== '' ? $tid : 'empty'));

            return $this->model_extension_payment_easytransac->getLatestTransactionByOrderId($order_id);
        } catch (\Throwable $e) {
            $this->log('[success] payment_status exception order=' . $order_id . ' error=' . $e->getMessage());
            return $transaction;
        }
    }

    private function cancelEasytransacScheduleByTid(string $tid, string $api_key): void {
        $tid = trim($tid);

        if ($tid === '' || $api_key === '') {
            return;
        }

        try {
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

            $entity = (new \EasyTransac\Entities\Cancellation())->setTid($tid);
            $request = new \EasyTransac\Requests\Cancellation();
            $response = $request->execute($entity);

            $this->log('[rebill] cancellation_sent tid=' . $tid . ' success=' . (method_exists($response, 'isSuccess') && $response->isSuccess() ? 'yes' : 'no'));
        } catch (\Throwable $e) {
            $this->log('[rebill] cancellation_failed tid=' . $tid . ' error=' . $e->getMessage());
        }
    }

    public function notify(): void {
        $this->load->model('checkout/order');
        $this->load->model('extension/payment/easytransac');
        $this->sdkBootstrap();

        $raw_body = file_get_contents('php://input');
        $payload = $this->normalizeEasytransacPayload($this->request->post, $raw_body);
        $operation_type = $this->normalizeOperationType((string)($payload['OperationType'] ?? $payload['operation_type'] ?? 'payment'));
        $method = $this->getMethodByOperationType($operation_type, $payload);
        $api_key = $this->getApiKey($method);

        if ($payload === [] || $api_key === '') {
            $this->log('[notify] rejected reason=' . ($payload === [] ? 'empty_payload' : 'missing_api_key') . ' operation=' . $operation_type . ' method=' . $method);
            $this->response->addHeader('HTTP/1.1 400 Bad Request');
            $this->response->setOutput('KO');
            return;
        }

        try {
            \EasyTransac\Core\PaymentNotification::getContent($payload, $api_key);
        } catch (\Throwable $e) {
            $this->log('[notify] rejected reason=invalid_signature operation=' . $operation_type . ' method=' . $method . ' error=' . $e->getMessage());
            $this->response->addHeader('HTTP/1.1 400 Bad Request');
            $this->response->setOutput('KO');
            return;
        }

        $status = $this->normalizeStatus((string)($payload['Status'] ?? $payload['status'] ?? 'pending'));
        $order_id = (int)($payload['OrderId'] ?? $payload['order_id'] ?? 0);
        $message = (string)($payload['Message'] ?? $payload['message'] ?? '');
        $tid = (string)($payload['Tid'] ?? $payload['tid'] ?? '');
        $request_id = (string)($payload['RequestId'] ?? $payload['request_id'] ?? '');
        $payment_method = (string)($payload['PaymentMethod'] ?? $payload['payment_method'] ?? $method);
        $amount = $this->getPayloadAmountCents($payload);
        $refund_amount = $this->getPayloadRefundAmountCents($payload);
        $currency = (string)($payload['Currency'] ?? $payload['currency'] ?? 'EUR');
        $order_info = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];

        if (!$order_info) {
            $this->log('[notify] rejected reason=unknown_order order=' . $order_id . ' status=' . $status . ' tid=' . $tid);
            $this->response->addHeader('HTTP/1.1 400 Bad Request');
            $this->response->setOutput('KO');
            return;
        }

        $order_products = $this->getOrderProducts($order_id);
        $schedule_context = $this->getScheduleContext($order_products, $payload, $order_id);
        $schedule_status = $schedule_context['enabled'] ? $this->getScheduleStatus($payload, $schedule_context['mode'], $status) : '';
        $is_multiple_schedule = $schedule_context['mode'] === 'multiple';
        $is_rebill_schedule = $schedule_context['mode'] === 'rebill';
        $is_refund_notification = $status === 'refunded' || $refund_amount > 0;

        if ($this->isApprovedStatus($status) && !$is_multiple_schedule) {
            $amount_matches = $this->notificationAmountMatchesOrder($order_info, $amount);
            $currency_matches = $this->notificationCurrencyMatchesOrder($order_info, $currency);

            if (!$amount_matches) {
                $message = trim(
                    ($message !== '' ? $message . ' - ' : '')
                    . 'EasyTransac notification mismatch: amount'
                );
                $this->log(
                    '[notify] mismatch order=' . $order_id
                    . ' tid=' . $tid
                    . ' paid_amount=' . $amount
                    . ' order_amount=' . (int)round(((float)$order_info['total']) * 100)
                    . ' paid_currency=' . $currency
                    . ' order_currency=' . (string)($order_info['currency_code'] ?? '')
                );
                $status = 'failed';
            } elseif (!$currency_matches) {
                $this->log(
                    '[notify] currency_warning order=' . $order_id
                    . ' tid=' . $tid
                    . ' paid_currency=' . $currency
                    . ' order_currency=' . (string)($order_info['currency_code'] ?? '')
                    . ' amount=' . $amount
                );
            }
        }

        // Enrich easytransac_customer after a successful payment.
        if ($order_id && $this->isApprovedStatus($status) && !empty($order_info['customer_id'])) {
            $customer_id = (int)$order_info['customer_id'];

            $client_id = $this->getNotificationClientId($payload);
            $alias = (string)($payload['Alias'] ?? '');
            $card_number = (string)($payload['CardNumber'] ?? '');

            if ($customer_id > 0 && ($client_id !== '' || $alias !== '' || $card_number !== '')) {
                $this->model_extension_payment_easytransac->updateEasytransacCustomer(
                    $customer_id,
                    [
                        'client_id' => $client_id,
                        'alias' => $alias,
                        'card_number' => $card_number
                    ]
                );
                $this->log('[notify] customer_saved customer=' . $customer_id . ' client_id=' . ($client_id !== '' ? $client_id : 'null') . ' alias=' . ($alias !== '' ? $alias : 'null'));
            } else {
                $this->log('[notify] customer_save_skipped customer=' . $customer_id . ' reason=missing_client_payload');
            }
        }

        $this->log('[notify] order=' . $order_id . ' status=' . $status . ' tid=' . $tid . ' payload=' . json_encode($payload));

        if ($is_refund_notification && $refund_amount > 0) {
            $refund_message = $message !== '' ? $message : 'EasyTransac refund notification';

            $this->model_extension_payment_easytransac->insertRefundIfMissing([
                'order_id' => $order_id,
                'tid' => $tid,
                'amount' => $refund_amount,
                'currency' => $currency,
                'status' => 'success',
                'message' => $refund_message,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            ]);

            $this->addTransactionActivity($order_id, $refund_message, $tid, $refund_amount, 'refunded', $currency, $payload);
        }

        $this->model_extension_payment_easytransac->upsertTransaction([
            'order_id' => $order_id,
            'tid' => $tid,
            'request_id' => $request_id,
            'operation_type' => $operation_type,
            'payment_method' => $payment_method,
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'payload' => json_encode($payload)
        ]);

        $this->logScheduleEvent(
            $order_id,
            (int)($order_info['cart_id'] ?? 0),
            $order_products,
            $payload,
            $status
        );

        $order_status_id = (int)$this->config->get('payment_easytransac_failed_status_id');
        if ($is_refund_notification) {
            $remaining_refundable = $this->model_extension_payment_easytransac->getRemainingRefundableCents($order_info);
            $order_status_id = $remaining_refundable <= 1 ? (int)$this->config->get('payment_easytransac_refunded_status_id') : 0;
        } elseif ($this->isApprovedStatus($status)) {
            $order_status_id = (int)$this->config->get('payment_easytransac_approved_status_id');
        } elseif ($this->isPendingStatus($status)) {
            $order_status_id = (int)$this->config->get('payment_easytransac_order_status_id');
        } elseif (in_array($status, ['cancelled', 'canceled'], true)) {
            $order_status_id = (int)$this->config->get('payment_easytransac_canceled_status_id');
        }

        if ($is_multiple_schedule && $this->isApprovedStatus($status) && $schedule_status !== 'done') {
            $order_status_id = (int)$this->config->get('payment_easytransac_order_status_id');
        }

        if ($order_id && $order_status_id) {
            $this->addOrderHistory($order_id, $order_status_id, 'EasyTransac notification: ' . $status . ($message ? ' - ' . $message : ''), true);
        }

        if (!$is_refund_notification) {
            $activity_message = $message !== '' ? $message : ('EasyTransac notification: ' . $status);
            $this->addTransactionActivity($order_id, $activity_message, $tid, $amount > 0 ? $amount : null, $status, $currency, $payload);
        }

        if ($is_multiple_schedule && $this->isApprovedStatus($status) && $schedule_status === 'done') {
            $this->addTransactionActivity($order_id, 'Payment in instalments completed', $tid, null, 'captured', $currency, $payload);
        }

        if ($is_rebill_schedule) {
            $rebill_count = (int)$this->getPayloadValue($payload, ['RebillCount', 'rebill_count'], 0);
            $duration = (int)($schedule_context['duration'] ?? 0);

            if ($rebill_count > 0 && ($this->isApprovedStatus($status) || in_array($schedule_status, ['cancelled', 'canceled'], true))) {
                $this->model_extension_payment_easytransac->updateNativeSubscriptionProgress(
                    $order_id,
                    $rebill_count,
                    $duration,
                    in_array($schedule_status, ['cancelled', 'canceled'], true) ? $schedule_status : $status
                );
            }

            if ($duration > 0 && $rebill_count >= $duration && $this->isApprovedStatus($status)) {
                $original_tid = trim((string)$this->getPayloadValue($payload, ['OriginalPaymentTid', 'original_payment_tid', 'original_tid'], ''));
                $cancel_tid = $original_tid !== '' ? $original_tid : $tid;

                $this->addTransactionActivity($order_id, 'EasyTransac Rebill duration reached; cancellation requested.', $cancel_tid, null, 'expired', $currency, $payload);
                $this->cancelEasytransacScheduleByTid($cancel_tid, $api_key);
            }
        }

        $this->response->setOutput('OK');
    }

    public function success(): void {
        $this->load->language('extension/payment/easytransac');

        $order_id = (int)($this->request->get['order_id'] ?? ($this->session->data['order_id'] ?? 0));

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/easytransac');

        $transaction = $order_id ? $this->model_extension_payment_easytransac->getLatestTransactionByOrderId($order_id) : [];
        if ($order_id) {
            $transaction = $this->refreshPaymentStatusFromApi($order_id, $transaction);
        }
        $status = $this->normalizeStatus((string)($transaction['status'] ?? ''));
        $operation_type = $this->normalizeOperationType((string)($transaction['operation_type'] ?? ''));

        $this->log('[success] order=' . $order_id . ' status=' . $status . ' operation=' . $operation_type);

        if ($order_id && $this->shouldDisplaySuccess($status, $operation_type)) {
            $approved_status_id = (int)$this->config->get('payment_easytransac_approved_status_id');
            if ($approved_status_id) {
                $this->addOrderHistory($order_id, $approved_status_id, 'EasyTransac: payment confirmed on return page.', true);
            }

            $this->clearCheckoutSession(true);

            $data = $this->buildSuccessData($order_id, $transaction);
            $this->response->setOutput($this->load->view('extension/payment/easytransac_success', $data));
            return;
        }

        if ($order_id && !$this->isFailedStatus($status)) {
            $this->log('[success] order=' . $order_id . ' status=' . ($status !== '' ? $status : 'empty') . ' treated_as_pending');
            $this->clearCheckoutSession(true);

            $pending_transaction = $transaction;
            if (!$pending_transaction) {
                $pending_transaction = [
                    'order_id' => $order_id,
                    'status' => 'pending',
                    'operation_type' => 'payment',
                    'payment_method' => $this->session->data['easytransac_method'] ?? 'card',
                    'amount' => 0,
                    'currency' => ''
                ];
            } elseif (empty($pending_transaction['status'])) {
                $pending_transaction['status'] = 'pending';
            }

            $data = $this->buildSuccessData($order_id, $pending_transaction);
            $this->response->setOutput($this->load->view('extension/payment/easytransac_success', $data));
            return;
        }

        $failed_status_id = (int)$this->config->get('payment_easytransac_failed_status_id');
        if ($order_id && $failed_status_id && $this->isFailedStatus($status)) {
            $this->addOrderHistory($order_id, $failed_status_id, 'EasyTransac: customer returned with failed payment.', true);
        }

        $this->session->data['easytransac_failed_order_id'] = $order_id;

        if ($order_id) {
            $this->response->redirect($this->url->link('extension/payment/easytransac/failed', 'order_id=' . $order_id));
            return;
        }

        $data = $this->buildFailureData($order_id, $transaction, $this->language->get('text_payment_not_approved'));
        $this->response->setOutput($this->load->view('extension/payment/easytransac_failed', $data));
    }

    public function failed(): void {
        $this->load->language('extension/payment/easytransac');

        $order_id = (int)($this->request->get['order_id'] ?? ($this->session->data['easytransac_failed_order_id'] ?? 0));

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/easytransac');

        $transaction = $order_id ? $this->model_extension_payment_easytransac->getLatestTransactionByOrderId($order_id) : [];
        $status = $this->normalizeStatus((string)($transaction['status'] ?? 'failed'));

        $this->log('[failed] order=' . $order_id . ' status=' . $status);

        $this->restoreCartFromOrder($order_id);
        $this->clearCheckoutSession(false);
        unset($this->session->data['easytransac_failed_order_id']);

        $fallback_message = $this->language->get('text_payment_failed_default');
        if ($status === 'cancelled' || $status === 'canceled') {
            $fallback_message = $this->language->get('text_payment_cancelled');
        } elseif ($status && $status !== 'failed') {
            $fallback_message = $this->language->get('text_payment_not_approved');
        }

        $data = $this->buildFailureData($order_id, $transaction, $fallback_message);
        $this->response->setOutput($this->load->view('extension/payment/easytransac_failed', $data));
    }

    public function cancel(): void {
        $this->load->language('extension/payment/easytransac');

        $order_id = (int)($this->request->get['order_id'] ?? ($this->session->data['order_id'] ?? 0));

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/easytransac');

        if ($order_id) {
            $transaction = $this->model_extension_payment_easytransac->getLatestTransactionByOrderId($order_id);
            $payload = [];
            if (!empty($transaction['payload'])) {
                $payload = json_decode((string)$transaction['payload'], true) ?: [];
            }

            $this->model_extension_payment_easytransac->upsertTransaction([
                'order_id' => $order_id,
                'tid' => $transaction['tid'] ?? '',
                'request_id' => $transaction['request_id'] ?? '',
                'operation_type' => $transaction['operation_type'] ?? '',
                'payment_method' => $transaction['payment_method'] ?? '',
                'status' => 'cancelled',
                'amount' => (int)($transaction['amount'] ?? 0),
                'currency' => $transaction['currency'] ?? 'EUR',
                'payload' => json_encode($payload)
            ]);

            $canceled_status_id = (int)$this->config->get('payment_easytransac_canceled_status_id');
            if ($canceled_status_id) {
                $this->addOrderHistory($order_id, $canceled_status_id, 'EasyTransac: payment cancelled by customer.', true);
            }

            $this->addTransactionActivity(
                $order_id,
                'Customer canceled the payment.',
                (string)($transaction['tid'] ?? ''),
                !empty($transaction['amount']) ? (int)$transaction['amount'] : null,
                'cancelled',
                (string)($transaction['currency'] ?? 'EUR'),
                $payload
            );

            $this->log('[cancel] order=' . $order_id . ' status=cancelled');
            $this->restoreCartFromOrder($order_id);
            $this->session->data['error'] = $this->language->get('text_payment_cancelled');
            $this->response->redirect($this->url->link('checkout/cart'));
            return;
        }

        $this->response->redirect($this->url->link('checkout/cart'));
    }
}
