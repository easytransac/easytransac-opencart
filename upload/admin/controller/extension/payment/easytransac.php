<?php
class ControllerExtensionPaymentEasytransac extends Controller {
    private const MODULE_VERSION = '1.0.48';

    private function getDefaultSettings(): array {
        return [
            'payment_easytransac_status' => 0,
            'payment_easytransac_title' => '',
            'payment_easytransac_geo_zone_id' => 0,
            'payment_easytransac_sort_order' => 0,
            'payment_easytransac_debug' => 0,
            'payment_easytransac_enable_card' => 0,
            'payment_easytransac_enable_sepa' => 0,
            'payment_easytransac_enable_pbb' => 0,
            'payment_easytransac_one_click' => 0,
            'payment_easytransac_card_integration' => 'dropin',
            'payment_easytransac_card_environment' => 'production',
            'payment_easytransac_apple_pay' => 0,
            'payment_easytransac_google_pay' => 0,
            'payment_easytransac_card_api_key_live' => '',
            'payment_easytransac_sepa_api_key_live' => '',
            'payment_easytransac_pbb_api_key_live' => '',
            'payment_easytransac_order_status_id' => 1,
            'payment_easytransac_approved_status_id' => 2,
            'payment_easytransac_failed_status_id' => 10,
            'payment_easytransac_canceled_status_id' => 7,
            'payment_easytransac_refunded_status_id' => 11,
            'payment_easytransac_module_version' => self::MODULE_VERSION
        ];
    }

    private function getSessionSameSiteOptions(): array {
        return [
            '' => $this->language->get('text_session_samesite_default'),
            'Strict' => 'Strict',
            'Lax' => 'Lax',
            'None' => 'None'
        ];
    }

    private function normalizeSessionSameSite(string $value): string {
        $value = strtolower(trim($value));

        if ($value === 'strict') {
            return 'Strict';
        }

        if ($value === 'none') {
            return 'None';
        }

        if ($value === 'lax') {
            return 'Lax';
        }

        return '';
    }

    private function saveGlobalSessionSameSite(string $value): void {
        $this->load->model('setting/setting');

        $value = $this->normalizeSessionSameSite($value);
        $settings = $this->model_setting_setting->getSetting('config');
        $settings['config_session_samesite'] = $value;

        if ($value === 'None') {
            $settings['config_secure'] = 1;
        }

        $this->model_setting_setting->editSetting('config', $settings);
    }

    private function upgradeModule(): void {
        $this->load->model('extension/payment/easytransac');
        $this->model_extension_payment_easytransac->upgrade();

        $this->load->model('setting/setting');

        $settings = $this->model_setting_setting->getSetting('payment_easytransac');

        if (!$settings) {
            $backup_settings = $this->model_extension_payment_easytransac->getBackupSettings();

            if ($backup_settings) {
                $settings = $backup_settings;
            }
        }

        $settings = array_merge($this->getDefaultSettings(), $settings ?: []);
        $settings['payment_easytransac_module_version'] = self::MODULE_VERSION;

        $this->model_setting_setting->editSetting('payment_easytransac', $settings);
        $this->registerEvents();
        $this->registerPermissions();
    }

    private function registerEvents(): void {
        $this->load->model('setting/event');

        $events = [
            'easytransac_oc3_product_form_after' => [
                'description' => 'EasyTransac product tab injection',
                'trigger' => 'admin/view/catalog/product_form/after',
                'action' => 'extension/event/easytransac_product/injectTab',
                'sort_order' => 1
            ],
            'easytransac_oc3_product_add_after' => [
                'description' => 'EasyTransac product settings save after add',
                'trigger' => 'admin/model/catalog/product/addProduct/after',
                'action' => 'extension/event/easytransac_product/afterAddProduct',
                'sort_order' => 1
            ],
            'easytransac_oc3_product_edit_after' => [
                'description' => 'EasyTransac product settings save after edit',
                'trigger' => 'admin/model/catalog/product/editProduct/after',
                'action' => 'extension/event/easytransac_product/afterEditProduct',
                'sort_order' => 1
            ],
            'easytransac_oc3_product_delete_before' => [
                'description' => 'EasyTransac product settings delete before product delete',
                'trigger' => 'admin/model/catalog/product/deleteProduct/before',
                'action' => 'extension/event/easytransac_product/beforeDeleteProduct',
                'sort_order' => 1
            ],
            'easytransac_oc3_order_info_after' => [
                'description' => 'EasyTransac schedule tab injection on order page',
                'trigger' => 'admin/view/sale/order_info/after',
                'action' => 'extension/event/easytransac_order/injectScheduleTab',
                'sort_order' => 5
            ]
        ];

        foreach ($events as $code => $event) {
            $this->model_setting_event->deleteEventByCode($code);
            $this->model_setting_event->addEvent($code, $event['trigger'], $event['action'], 1, $event['sort_order']);
        }
    }

    private function registerPermissions(): void {
        try {
            $this->load->model('user/user_group');

            $user_group_id = (int)$this->user->getGroupId();
            $routes = [
                'extension/payment/easytransac',
                'extension/payment/easytransac/save',
                'extension/payment/easytransac/refund',
                'extension/payment/easytransac/cancel',
                'extension/event/easytransac_order/refund',
                'extension/payment/easytransac/clearLogs',
                'extension/payment/easytransac/upgrade',
            ];

            foreach ($routes as $route) {
                $this->model_user_user_group->addPermission($user_group_id, 'access', $route);
                $this->model_user_user_group->addPermission($user_group_id, 'modify', $route);
            }
        } catch (\Throwable $e) {
            @file_put_contents(
                $this->getModuleLogFile(),
                date('Y-m-d H:i:s') . ' - [admin] permission_register_failed=' . $e->getMessage() . PHP_EOL . PHP_EOL,
                FILE_APPEND
            );
        }
    }

    private function unregisterEvents(): void {
        $this->load->model('setting/event');

        foreach ([
            'easytransac_oc3_product_form_after',
            'easytransac_oc3_product_add_after',
            'easytransac_oc3_product_edit_after',
            'easytransac_oc3_product_delete_before',
            'easytransac_oc3_order_info_after'
        ] as $code) {
            $this->model_setting_event->deleteEventByCode($code);
        }
    }

    private function getLogsDir(): string {
        return DIR_LOGS . 'easytransac/';
    }

    private function getModuleLogFile(): string {
        return $this->getLogsDir() . 'easytransac.txt';
    }

    private function getSdkLogFile(): string {
        return $this->getLogsDir() . 'easytransac-sdk.txt';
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

    private function getCardApiKey(): string {
        return $this->getApiKeyByPaymentMethod('card');
    }

    private function getApiKeyByPaymentMethod(string $payment_method): string {
        $method = strtolower(trim($payment_method));
        $prefix = $method === 'sepa' ? 'sepa' : 'card';
        $suffix = $this->config->get('payment_easytransac_test_mode') ? 'test' : 'live';
        $key = (string)$this->config->get('payment_easytransac_' . $prefix . '_api_key_' . $suffix);

        if ($key === '' && $suffix === 'test') {
            $key = (string)$this->config->get('payment_easytransac_' . $prefix . '_api_key_live');
        }

        return $key;
    }

    private function getUserToken(): string {
        return (string)($this->request->get['user_token'] ?? $this->request->post['user_token'] ?? $this->session->data['user_token'] ?? '');
    }

    private function getOrderInfoUrl(int $order_id): string {
        return $this->url->link('sale/order/info', 'user_token=' . $this->getUserToken() . '&order_id=' . $order_id);
    }

    private function getLogPreview(string $file): string {
        if (!is_file($file)) {
            return '';
        }

        $content = file_get_contents($file);

        if ($content === false) {
            return '';
        }

        $max_length = 20000;
        if (strlen($content) > $max_length) {
            $content = substr($content, -$max_length);
        }

        return $content;
    }

    public function index(): void {
        $this->load->language('extension/payment/easytransac');

        // Refunds are posted to the base module route on purpose.
        // OpenCart may deny direct method routes when they are not
        // present in the current user group's access list, even for administrators.
        if (($this->request->server['REQUEST_METHOD'] ?? '') === 'POST' && isset($this->request->post['submitEasytransacRefund'])) {
            $this->refund();
            return;
        }

        if (($this->request->server['REQUEST_METHOD'] ?? '') === 'POST' && isset($this->request->post['submitEasytransacCancel'])) {
            $this->cancel();
            return;
        }

        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->upgradeModule();
        }

        $this->document->setTitle($this->language->get('heading_title'));

        $data['breadcrumbs'] = [];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('text_home'),
            'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
        ];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('text_extension'),
            'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment')
        ];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('heading_title'),
            'href' => $this->url->link('extension/payment/easytransac', 'user_token=' . $this->session->data['user_token'])
        ];

        $data['save'] = $this->url->link('extension/payment/easytransac/save', 'user_token=' . $this->session->data['user_token']);
        $data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment');
        $data['upgrade'] = $this->url->link('extension/payment/easytransac/upgrade', 'user_token=' . $this->session->data['user_token']);

        $keys = [
            'payment_easytransac_geo_zone_id',
            'payment_easytransac_debug',
            'payment_easytransac_card_api_key_live',
            'payment_easytransac_sepa_api_key_live',
            'payment_easytransac_pbb_api_key_live',
            'payment_easytransac_enable_card',
            'payment_easytransac_enable_sepa',
            'payment_easytransac_enable_pbb',
            'payment_easytransac_one_click',
            'payment_easytransac_card_integration',
            'payment_easytransac_card_environment',
            'payment_easytransac_apple_pay',
            'payment_easytransac_google_pay',
            'payment_easytransac_order_status_id',
            'payment_easytransac_approved_status_id',
            'payment_easytransac_failed_status_id',
            'payment_easytransac_canceled_status_id',
            'payment_easytransac_refunded_status_id'
        ];

        foreach ($keys as $key) {
            $data[$key] = $this->config->get($key);
        }

        $data['config_session_samesite'] = $this->normalizeSessionSameSite((string)$this->config->get('config_session_samesite'));
        $data['session_samesite_options'] = $this->getSessionSameSiteOptions();
        $data['module_version'] = self::MODULE_VERSION;

        $this->load->model('localisation/geo_zone');
        $data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();
        $this->load->model('localisation/order_status');
        $data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

        $catalog_url = '';
        if (defined('HTTPS_CATALOG') && HTTPS_CATALOG) {
            $catalog_url = HTTPS_CATALOG;
        } elseif (defined('HTTP_CATALOG') && HTTP_CATALOG) {
            $catalog_url = HTTP_CATALOG;
        } elseif ($this->config->get('config_url')) {
            $catalog_url = $this->config->get('config_url');
        }

        $catalog_url = rtrim($catalog_url, '/') . '/';

        $data['notification_url'] = $catalog_url . 'index.php?route=extension/payment/easytransac/notify';

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view('extension/payment/easytransac', $data));
    }

    public function save(): void {
        $this->load->language('extension/payment/easytransac');

        $json = [];

        if (!$this->user->hasPermission('modify', 'extension/payment/easytransac')) {
            $json['error']['warning'] = $this->language->get('error_permission');
        }

        $post = $this->request->post;

        $card_enabled = !empty($post['payment_easytransac_enable_card']);
        $sepa_enabled = !empty($post['payment_easytransac_enable_sepa']);
        $pbb_enabled  = !empty($post['payment_easytransac_enable_pbb']);

        if (!in_array(($post['payment_easytransac_card_integration'] ?? 'dropin'), ['redirect', 'dropin'], true)) {
            $post['payment_easytransac_card_integration'] = 'dropin';
        }

        if (!in_array(($post['payment_easytransac_card_environment'] ?? 'production'), ['production', 'sandbox'], true)) {
            $post['payment_easytransac_card_environment'] = 'production';
        }

        $post['payment_easytransac_apple_pay'] = !empty($post['payment_easytransac_apple_pay']) ? 1 : 0;
        $post['payment_easytransac_google_pay'] = !empty($post['payment_easytransac_google_pay']) ? 1 : 0;
        $config_session_samesite = $this->normalizeSessionSameSite((string)($post['config_session_samesite'] ?? ''));
        unset($post['config_session_samesite']);

        $card_api = trim((string)($post['payment_easytransac_card_api_key_live'] ?? ''));
        $sepa_api = trim((string)($post['payment_easytransac_sepa_api_key_live'] ?? ''));
        $pbb_api  = trim((string)($post['payment_easytransac_pbb_api_key_live'] ?? ''));

        if ($card_enabled && $card_api === '') {
            $json['error']['payment_easytransac_card_api_key_live'] = $this->language->get('error_card_api_key_required');
        }

        if ($sepa_enabled && $sepa_api === '') {
            $json['error']['payment_easytransac_sepa_api_key_live'] = $this->language->get('error_sepa_api_key_required');
        }

        if ($pbb_enabled && $pbb_api === '') {
            $json['error']['payment_easytransac_pbb_api_key_live'] = $this->language->get('error_pbb_api_key_required');
        }

        foreach (['payment_easytransac_order_status_id', 'payment_easytransac_approved_status_id', 'payment_easytransac_failed_status_id', 'payment_easytransac_canceled_status_id', 'payment_easytransac_refunded_status_id'] as $status_key) {
            if (empty($post[$status_key])) {
                $json['error'][$status_key] = $this->language->get('error_order_status_required');
            }
        }

        if (!empty($json['error']) && empty($json['error']['warning'])) {
            $json['error']['warning'] = $this->language->get('error_validation');
        }

        if (!$json) {
            $post['payment_easytransac_status'] = ($card_enabled || $sepa_enabled || $pbb_enabled) ? 1 : 0;
            $post['payment_easytransac_title'] = '';
            $post['payment_easytransac_sort_order'] = 0;

            $this->load->model('setting/setting');
            $existing_settings = $this->model_setting_setting->getSetting('payment_easytransac');
            $post = array_merge($existing_settings ?: [], $post);
            $post['payment_easytransac_module_version'] = self::MODULE_VERSION;
            $this->model_setting_setting->editSetting('payment_easytransac', $post);
            $this->saveGlobalSessionSameSite($config_session_samesite);
            $this->registerEvents();
            $json['success'] = $this->language->get('text_success');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }


    public function cancel(): void {
        $this->load->language('extension/payment/easytransac');

        $order_id = (int)($this->request->post['order_id'] ?? $this->request->get['order_id'] ?? 0);
        $redirect = $order_id > 0 ? $this->getOrderInfoUrl($order_id) : $this->url->link('sale/order', 'user_token=' . $this->getUserToken());

        if (
            !$this->user->hasPermission('modify', 'extension/payment/easytransac')
            && !$this->user->hasPermission('modify', 'extension/payment/easytransac/cancel')
            && !$this->user->hasPermission('modify', 'sale/order')
        ) {
            $this->session->data['easytransac_cancel_error'] = $this->language->get('error_permission');
            $this->response->redirect($redirect);
            return;
        }

        $this->load->model('sale/order');
        $this->load->model('extension/payment/easytransac');

        $order_info = $order_id > 0 ? $this->model_sale_order->getOrder($order_id) : [];

        if (!$order_info) {
            $this->session->data['easytransac_cancel_error'] = $this->language->get('error_easytransac_cancel_order_missing');
            $this->response->redirect($redirect);
            return;
        }

        $canceled_status_id = (int)$this->config->get('payment_easytransac_canceled_status_id');

        if ($canceled_status_id > 0 && (int)($order_info['order_status_id'] ?? 0) === $canceled_status_id) {
            $this->session->data['easytransac_cancel_error'] = $this->language->get('error_easytransac_cancel_not_available');
            $this->response->redirect($redirect);
            return;
        }

        $schedule = $this->model_extension_payment_easytransac->getCancelableScheduleByOrderId($order_id);

        if (!$schedule) {
            $this->session->data['easytransac_cancel_error'] = $this->language->get('error_easytransac_cancel_not_available');
            $this->response->redirect($redirect);
            return;
        }

        $api_key = $this->getApiKeyByPaymentMethod((string)($schedule['payment_method'] ?? 'card'));

        if ($api_key === '') {
            $this->session->data['easytransac_cancel_error'] = $this->language->get('error_easytransac_cancel_api_key');
            $this->response->redirect($redirect);
            return;
        }

        $tid = (string)($schedule['tid'] ?? '');
        $currency = (string)($order_info['currency_code'] ?? 'EUR');
        $amount = isset($schedule['amount']) && $schedule['amount'] !== null ? (int)$schedule['amount'] : null;

        try {
            $this->sdkBootstrap();
            \EasyTransac\Core\Services::getInstance()->setDebug((bool)$this->config->get('payment_easytransac_debug'));
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

            $entity = (new \EasyTransac\Entities\Cancellation())
                ->setTid($tid)
                ->setLanguage(substr((string)$this->config->get('config_language'), 0, 2));

            $response = (new \EasyTransac\Requests\Cancellation())->execute($entity);
            $content = method_exists($response, 'getContent') ? $response->getContent() : null;
            $payload = is_object($content) && method_exists($content, 'toArray') ? $content->toArray() : [];
            $payload_json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            if (!$response || !method_exists($response, 'isSuccess') || !$response->isSuccess()) {
                $message = method_exists($response, 'getErrorMessage') ? (string)$response->getErrorMessage() : $this->language->get('error_easytransac_cancel_failed');

                $this->model_extension_payment_easytransac->addTransactionMessage([
                    'order_id' => $order_id,
                    'tid' => $tid,
                    'message' => $message,
                    'status' => 'cancel_failed',
                    'amount' => $amount,
                    'currency' => $currency,
                    'payload' => $payload_json
                ]);

                $this->session->data['easytransac_cancel_error'] = $message !== '' ? $message : $this->language->get('error_easytransac_cancel_failed');
                $this->response->redirect($redirect);
                return;
            }

            $mode = (string)($schedule['mode'] ?? '');
            $message = sprintf($this->language->get('text_easytransac_cancel_success'), $mode !== '' ? $mode : 'EasyTransac');

            $this->model_extension_payment_easytransac->updateScheduleStatus((int)$schedule['easytransac_schedule_id'], 'cancelled', 'cancelled');
            $this->model_extension_payment_easytransac->addTransactionMessage([
                'order_id' => $order_id,
                'tid' => $tid,
                'message' => $message,
                'status' => 'cancelled',
                'amount' => $amount,
                'currency' => $currency,
                'payload' => $payload_json
            ]);

            if ($canceled_status_id > 0) {
                $comment = 'EasyTransac: ' . $message;

                $this->db->query("
                    UPDATE `" . DB_PREFIX . "order`
                    SET `order_status_id` = '" . (int)$canceled_status_id . "',
                        `date_modified` = NOW()
                    WHERE `order_id` = '" . (int)$order_id . "'
                ");

                $this->db->query("
                    INSERT INTO `" . DB_PREFIX . "order_history`
                    SET `order_id` = '" . (int)$order_id . "',
                        `order_status_id` = '" . (int)$canceled_status_id . "',
                        `notify` = '1',
                        `comment` = '" . $this->db->escape($comment) . "',
                        `date_added` = NOW()
                ");
            }

            $this->session->data['easytransac_cancel_success'] = $message;
        } catch (\Throwable $e) {
            $this->model_extension_payment_easytransac->addTransactionMessage([
                'order_id' => $order_id,
                'tid' => $tid,
                'message' => $e->getMessage(),
                'status' => 'cancel_failed',
                'amount' => $amount,
                'currency' => $currency,
                'payload' => ''
            ]);
            $this->session->data['easytransac_cancel_error'] = $e->getMessage();
        }

        $this->response->redirect($redirect);
    }

    public function refund(): void {
        $this->load->language('extension/payment/easytransac');

        $order_id = (int)($this->request->post['order_id'] ?? $this->request->get['order_id'] ?? 0);
        $redirect = $order_id > 0 ? $this->getOrderInfoUrl($order_id) : $this->url->link('sale/order', 'user_token=' . $this->getUserToken());

        if (
            !$this->user->hasPermission('modify', 'extension/payment/easytransac')
            && !$this->user->hasPermission('modify', 'extension/payment/easytransac/refund')
            && !$this->user->hasPermission('modify', 'sale/order')
        ) {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_permission');
            $this->response->redirect($redirect);
            return;
        }

        $this->load->model('sale/order');
        $this->load->model('extension/payment/easytransac');

        $order_info = $order_id > 0 ? $this->model_sale_order->getOrder($order_id) : [];

        if (!$order_info) {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_order_missing');
            $this->response->redirect($redirect);
            return;
        }

        $refunded_status_id = (int)$this->config->get('payment_easytransac_refunded_status_id');

        if ($refunded_status_id > 0 && (int)($order_info['order_status_id'] ?? 0) === $refunded_status_id) {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_not_available');
            $this->response->redirect($redirect);
            return;
        }

        $transaction = $this->model_extension_payment_easytransac->getRefundableTransactionByOrderId($order_id);

        if (!$transaction) {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_not_available');
            $this->response->redirect($redirect);
            return;
        }

        $amount_raw = str_replace(',', '.', trim((string)($this->request->post['refund_amount'] ?? '')));
        $refund_amount = is_numeric($amount_raw) ? (float)$amount_raw : 0.0;
        $refund_cents = (int)round($refund_amount * 100);
        $remaining_cents = $this->model_extension_payment_easytransac->getRemainingRefundableCents($order_info);
        $currency = (string)($order_info['currency_code'] ?? ($transaction['currency'] ?? 'EUR'));

        if ($refund_cents <= 0) {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_amount_positive');
            $this->response->redirect($redirect);
            return;
        }

        if ($refund_cents > $remaining_cents) {
            $this->session->data['easytransac_refund_error'] = sprintf($this->language->get('error_easytransac_refund_amount_exceeds'), number_format($remaining_cents / 100, 2, '.', ' ') . ' ' . $currency);
            $this->response->redirect($redirect);
            return;
        }

        $api_key = $this->getCardApiKey();

        if ($api_key === '') {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_api_key');
            $this->response->redirect($redirect);
            return;
        }

        $tid = (string)($transaction['tid'] ?? '');

        try {
            $this->sdkBootstrap();
            \EasyTransac\Core\Services::getInstance()->setDebug((bool)$this->config->get('payment_easytransac_debug'));
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

            $entity = (new \EasyTransac\Entities\Refund())
                ->setTid($tid)
                ->setAmount($refund_cents)
                ->setReason('OpenCart refund for order #' . $order_id)
                ->setLanguage(substr((string)$this->config->get('config_language'), 0, 2));

            $response = (new \EasyTransac\Requests\PaymentRefund())->execute($entity);
            $content = method_exists($response, 'getContent') ? $response->getContent() : null;
            $payload = is_object($content) && method_exists($content, 'toArray') ? $content->toArray() : [];

            if (!$response || !method_exists($response, 'isSuccess') || !$response->isSuccess()) {
                $message = method_exists($response, 'getErrorMessage') ? (string)$response->getErrorMessage() : $this->language->get('error_easytransac_refund_failed');
                $this->model_extension_payment_easytransac->insertRefund([
                    'order_id' => $order_id,
                    'tid' => $tid,
                    'amount' => $refund_cents,
                    'currency' => $currency,
                    'status' => 'failed',
                    'message' => $message,
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                ]);
                $this->session->data['easytransac_refund_error'] = $message !== '' ? $message : $this->language->get('error_easytransac_refund_failed');
                $this->response->redirect($redirect);
                return;
            }

            $message = sprintf($this->language->get('text_easytransac_refund_success_amount'), number_format($refund_cents / 100, 2, '.', ' ') . ' ' . $currency);
            $payload_json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            $this->model_extension_payment_easytransac->insertRefund([
                'order_id' => $order_id,
                'tid' => $tid,
                'amount' => $refund_cents,
                'currency' => $currency,
                'status' => 'success',
                'message' => $message,
                'payload' => $payload_json
            ]);

            $this->model_extension_payment_easytransac->addTransactionMessage([
                'order_id' => $order_id,
                'tid' => $tid,
                'message' => $message,
                'status' => 'refunded',
                'amount' => $refund_cents,
                'currency' => $currency,
                'payload' => $payload_json
            ]);

            $remaining_after = $this->model_extension_payment_easytransac->getRemainingRefundableCents($order_info);
            $comment = $message;

            if ($remaining_after <= 1) {
                $refunded_status_id = (int)$this->config->get('payment_easytransac_refunded_status_id');

                if ($refunded_status_id > 0) {
                    $this->db->query("
                        UPDATE `" . DB_PREFIX . "order`
                        SET `order_status_id` = '" . (int)$refunded_status_id . "',
                            `date_modified` = NOW()
                        WHERE `order_id` = '" . (int)$order_id . "'
                    ");

                    $this->db->query("
                        INSERT INTO `" . DB_PREFIX . "order_history`
                        SET `order_id` = '" . (int)$order_id . "',
                            `order_status_id` = '" . (int)$refunded_status_id . "',
                            `notify` = '1',
                            `comment` = '" . $this->db->escape($comment) . "',
                            `date_added` = NOW()
                    ");
                }
            }

            $this->session->data['easytransac_refund_success'] = $message;
        } catch (\Throwable $e) {
            $this->model_extension_payment_easytransac->insertRefund([
                'order_id' => $order_id,
                'tid' => $tid,
                'amount' => $refund_cents,
                'currency' => $currency,
                'status' => 'failed',
                'message' => $e->getMessage(),
                'payload' => ''
            ]);
            $this->session->data['easytransac_refund_error'] = $e->getMessage();
        }

        $this->response->redirect($redirect);
    }

    public function clearLogs(): void {
        $this->load->language('extension/payment/easytransac');
        $json = [];

        if (!$this->user->hasPermission('modify', 'extension/payment/easytransac')) {
            $json['error'] = $this->language->get('error_permission');
        } else {
            @file_put_contents($this->getModuleLogFile(), '');
            @file_put_contents($this->getSdkLogFile(), '');
            $json['success'] = $this->language->get('text_logs_cleared');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    public function install(): void {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->upgradeModule();
        }
    }

    public function upgrade(): void {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->upgradeModule();
        }

        $this->response->redirect($this->url->link('extension/payment/easytransac', 'user_token=' . $this->session->data['user_token']));
    }

    public function uninstall(): void {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->load->model('setting/setting');
            $settings = $this->model_setting_setting->getSetting('payment_easytransac');

            $this->load->model('extension/payment/easytransac');
            $this->model_extension_payment_easytransac->backupSettings($settings);
            $this->model_extension_payment_easytransac->uninstall();

            $this->unregisterEvents();
        }
    }
}
