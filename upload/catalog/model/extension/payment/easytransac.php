<?php
class ModelExtensionPaymentEasytransac extends Model {
    private function hasColumn(string $table, string $column): bool {
        $query = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . $table . "` LIKE '" . $this->db->escape($column) . "'");

        return (bool)$query->num_rows;
    }

    private function hasTable(string $table): bool {
        $query = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . $table) . "'");

        return (bool)$query->num_rows;
    }

    private function addColumnIfMissing(string $table, string $column, string $definition): void {
        if (!$this->hasColumn($table, $column)) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . $table . "` ADD `" . $column . "` " . $definition);
        }
    }

    private function hasIndex(string $table, string $index): bool {
        $query = $this->db->query("SHOW INDEX FROM `" . DB_PREFIX . $table . "` WHERE `Key_name` = '" . $this->db->escape($index) . "'");

        return (bool)$query->num_rows;
    }

    private function addIndexIfMissing(string $table, string $index, string $columns): void {
        if (!$this->hasIndex($table, $index)) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . $table . "` ADD KEY `" . $index . "` (" . $columns . ")");
        }
    }

    private function ensureTransactionTable(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "easytransac_transaction` (
            `easytransac_transaction_id` INT(11) NOT NULL AUTO_INCREMENT,
            `order_id` INT(11) NOT NULL,
            `tid` VARCHAR(64) DEFAULT NULL,
            `request_id` VARCHAR(64) DEFAULT NULL,
            `operation_type` VARCHAR(32) DEFAULT NULL,
            `payment_method` VARCHAR(32) DEFAULT NULL,
            `status` VARCHAR(64) DEFAULT NULL,
            `amount` INT(11) DEFAULT NULL,
            `currency` VARCHAR(8) DEFAULT NULL,
            `payload` MEDIUMTEXT NULL,
            `date_added` DATETIME NOT NULL,
            `date_modified` DATETIME NOT NULL,
            PRIMARY KEY (`easytransac_transaction_id`),
            KEY `order_id` (`order_id`),
            KEY `tid` (`tid`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function ensureCustomerTable(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "easytransac_customer` (
            `easytransac_customer_id` INT(11) NOT NULL AUTO_INCREMENT,
            `customer_id` INT(11) NOT NULL,
            `client_id` VARCHAR(64) DEFAULT NULL,
            `alias` VARCHAR(64) DEFAULT NULL,
            `card_number` VARCHAR(64) DEFAULT NULL,
            `date_added` DATETIME NOT NULL,
            `date_modified` DATETIME NOT NULL,
            PRIMARY KEY (`easytransac_customer_id`),
            UNIQUE KEY `customer_id` (`customer_id`),
            KEY `client_id` (`client_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function ensureMessageTable(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "easytransac_message` (
            `easytransac_message_id` INT(11) NOT NULL AUTO_INCREMENT,
            `order_id` INT(11) NOT NULL,
            `tid` VARCHAR(64) DEFAULT NULL,
            `message` VARCHAR(255) NOT NULL,
            `status` VARCHAR(32) DEFAULT NULL,
            `amount` INT(11) DEFAULT NULL,
            `currency` VARCHAR(8) DEFAULT NULL,
            `payload` MEDIUMTEXT NULL,
            `date_added` DATETIME NOT NULL,
            PRIMARY KEY (`easytransac_message_id`),
            KEY `order_id` (`order_id`),
            KEY `tid` (`tid`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function ensureRefundTable(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "easytransac_refund` (
            `easytransac_refund_id` INT(11) NOT NULL AUTO_INCREMENT,
            `order_id` INT(11) NOT NULL,
            `tid` VARCHAR(64) DEFAULT NULL,
            `amount` INT(11) NOT NULL,
            `currency` VARCHAR(8) DEFAULT NULL,
            `status` VARCHAR(32) NOT NULL,
            `message` VARCHAR(255) DEFAULT NULL,
            `payload` MEDIUMTEXT NULL,
            `date_added` DATETIME NOT NULL,
            PRIMARY KEY (`easytransac_refund_id`),
            KEY `order_id` (`order_id`),
            KEY `status` (`status`),
            KEY `tid` (`tid`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function ensureScheduleTable(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "easytransac_schedule` (
            `easytransac_schedule_id` INT(11) NOT NULL AUTO_INCREMENT,
            `order_id` INT(11) NOT NULL,
            `cart_id` INT(11) DEFAULT NULL,
            `tid` VARCHAR(64) DEFAULT NULL,
            `original_tid` VARCHAR(64) DEFAULT NULL,
            `mode` VARCHAR(32) DEFAULT NULL,
            `period` VARCHAR(32) DEFAULT NULL,
            `value` INT(11) DEFAULT NULL,
            `status` VARCHAR(32) DEFAULT NULL,
            `status_element` VARCHAR(32) DEFAULT NULL,
            `amount` INT(11) DEFAULT NULL,
            `instalment_count` INT(11) DEFAULT NULL,
            `instalment_repeat` INT(11) DEFAULT NULL,
            `payload` MEDIUMTEXT NULL,
            `date_added` DATETIME NOT NULL,
            `date_modified` DATETIME NOT NULL,
            PRIMARY KEY (`easytransac_schedule_id`),
            KEY `order_id` (`order_id`),
            KEY `tid` (`tid`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->addColumnIfMissing('easytransac_schedule', 'status_element', "VARCHAR(32) DEFAULT NULL AFTER `status`");
        $this->addColumnIfMissing('easytransac_schedule', 'amount', "INT(11) DEFAULT NULL AFTER `status_element`");
        $this->addColumnIfMissing('easytransac_schedule', 'instalment_count', "INT(11) DEFAULT NULL AFTER `amount`");
        $this->addColumnIfMissing('easytransac_schedule', 'instalment_repeat', "INT(11) DEFAULT NULL AFTER `instalment_count`");
        $this->addIndexIfMissing('easytransac_schedule', 'tid', "`tid`");
    }

    private function text(string $key, string $fallback): string {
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

    private function getCartProducts(array $products = []): array {
        if ($products) {
            return $products;
        }

        if (isset($this->cart) && method_exists($this->cart, 'getProducts')) {
            $products = $this->cart->getProducts();

            return is_array($products) ? $products : [];
        }

        return [];
    }

    private function getLogsDir(): string {
        return DIR_LOGS . 'easytransac/';
    }

    private function getModuleLogFile(): string {
        return $this->getLogsDir() . 'easytransac.txt';
    }

    private function getMethodLabel(string $type): string {
        $map = [
            'card' => $this->language->get('text_card'),
            'sepa' => $this->language->get('text_sepa'),
            'pbb'  => $this->language->get('text_pbb')
        ];

        return $map[$type] ?? ucfirst($type);
    }

    private function normalizeNativeSubscriptionPlanDefaults(): void {
        if (!$this->hasTable('subscription_plan')) {
            return;
        }

        try {
            foreach (['trial_frequency', 'frequency'] as $column) {
                if ($this->hasColumn('subscription_plan', $column)) {
                    $this->db->query("UPDATE `" . DB_PREFIX . "subscription_plan` SET `" . $column . "` = '' WHERE `" . $column . "` IS NULL");
                }
            }
        } catch (\Throwable $e) {
            $this->log('[subscription] normalize_defaults_failed=' . $e->getMessage());
        }
    }

    private function normalizeNativeSubscriptionProductPrices(): void {
        if (!$this->hasTable('product_subscription') || !$this->hasTable('product')) {
            return;
        }

        try {
            if ($this->hasColumn('product_subscription', 'price') && $this->hasColumn('product', 'price')) {
                $this->db->query("UPDATE `" . DB_PREFIX . "product_subscription` ps INNER JOIN `" . DB_PREFIX . "product` p ON p.`product_id` = ps.`product_id` SET ps.`price` = p.`price` WHERE (ps.`price` IS NULL OR ps.`price` = '0' OR ps.`price` = '0.0000') AND p.`price` > 0");
            }
        } catch (\Throwable $e) {
            $this->log('[subscription] normalize_prices_failed=' . $e->getMessage());
        }
    }

    private function normalizeNativeSubscriptionDefaults(): void {
        $this->normalizeNativeSubscriptionPlanDefaults();
        $this->normalizeNativeSubscriptionProductPrices();
    }

    private function hasNativeSubscription(array $product): bool {
        return (
            !empty($product['subscription']) && is_array($product['subscription'])
        ) || (
            !empty($product['recurring']) && is_array($product['recurring'])
        );
    }

    private function mapNativeSubscriptionFrequency(string $frequency, int $cycle): string {
        $frequency = strtolower(trim($frequency));
        $cycle = max(1, $cycle);

        if ($frequency === 'day' && $cycle === 1) {
            return 'daily';
        }

        if ($frequency === 'week' && $cycle === 1) {
            return 'weekly';
        }

        if ($frequency === 'month') {
            return match ($cycle) {
                1 => 'monthly',
                2 => 'bimonthly',
                3 => 'quarterly',
                6 => 'biannual',
                12 => 'yearly',
                default => '',
            };
        }

        if ($frequency === 'year' && $cycle === 1) {
            return 'yearly';
        }

        return '';
    }

    private function buildNativeSubscriptionContext(array $subscription): array {
        if (!$subscription) {
            return [];
        }

        $frequency = (string)($subscription['frequency'] ?? '');
        $cycle = (int)($subscription['cycle'] ?? 0);
        $recurrence = $this->mapNativeSubscriptionFrequency($frequency, $cycle);
        $trial_status = (int)($subscription['trial_status'] ?? 0);
        $trial_duration = (int)($subscription['trial_duration'] ?? 0);

        return [
            'source' => 'opencart_subscription',
            'et_mode' => 'rebill',
            'rebill_period' => $recurrence,
            'subscription_plan_id' => (int)($subscription['subscription_plan_id'] ?? 0),
            'frequency' => $frequency,
            'cycle' => $cycle,
            'duration' => (int)($subscription['duration'] ?? 0),
            'price' => (float)($subscription['price'] ?? 0),
            'tax' => (float)($subscription['tax'] ?? 0),
            'trial_status' => $trial_status,
            'trial_price' => (float)($subscription['trial_price'] ?? 0),
            'trial_duration' => $trial_duration,
            'valid' => $recurrence !== '' && !$trial_status && $trial_duration <= 0,
            'unsupported_frequency' => $recurrence === '',
            'unsupported_trial' => $trial_status || $trial_duration > 0,
        ];
    }

    public function getNativeSubscriptionContext(array $product): array {
        if (!$this->hasNativeSubscription($product)) {
            return [];
        }

        if (!empty($product['subscription']) && is_array($product['subscription'])) {
            return $this->buildNativeSubscriptionContext($product['subscription']);
        }

        return $this->buildNativeSubscriptionContext($product['recurring']);
    }

    public function getOrderNativeSubscriptionContext(int $order_id): array {
        if ($order_id <= 0) {
            return [];
        }

        if (!$this->hasTable('order_subscription')) {
            $this->log('[subscription] context_skipped reason=missing_order_subscription_table order=' . $order_id);

            return [];
        }

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_subscription` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `order_subscription_id` ASC LIMIT 1");

        return $query->num_rows ? $this->buildNativeSubscriptionContext($query->row) : [];
    }

    private function getSubscriptionStatusIdByNames(array $names): int {
        $escaped = [];

        foreach ($names as $name) {
            $name = strtolower(trim((string)$name));

            if ($name !== '') {
                $escaped[] = "'" . $this->db->escape($name) . "'";
            }
        }

        if (!$escaped) {
            return 0;
        }

        if (!$this->hasTable('subscription_status')) {
            return 0;
        }

        $query = $this->db->query("SELECT `subscription_status_id` FROM `" . DB_PREFIX . "subscription_status` WHERE LOWER(`name`) IN (" . implode(',', $escaped) . ") ORDER BY `subscription_status_id` ASC LIMIT 1");

        return $query->num_rows ? (int)$query->row['subscription_status_id'] : 0;
    }

    public function updateNativeSubscriptionProgress(int $order_id, int $rebill_count, int $duration, string $status): void {
        if ($order_id <= 0 || $rebill_count <= 0) {
            return;
        }

        if (!$this->hasTable('subscription')) {
            $this->log('[subscription] progress_skipped reason=missing_subscription_table order=' . $order_id . ' rebill_count=' . $rebill_count);

            return;
        }

        $subscription = $this->db->query("SELECT * FROM `" . DB_PREFIX . "subscription` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `subscription_id` ASC LIMIT 1");

        if (!$subscription->num_rows) {
            $this->log('[subscription] progress_skipped reason=no_subscription order=' . $order_id . ' rebill_count=' . $rebill_count);
            return;
        }

        $subscription_id = (int)$subscription->row['subscription_id'];
        $updates = [];

        if ($duration > 0) {
            $remaining = max(0, $duration - $rebill_count);
            $updates[] = "`remaining` = '" . (int)$remaining . "'";
        }

        if ($duration > 0 && $rebill_count >= $duration) {
            $expired_status_id = $this->getSubscriptionStatusIdByNames(['expired', 'expire', 'termine', 'terminé']);

            if ($expired_status_id > 0) {
                $updates[] = "`subscription_status_id` = '" . (int)$expired_status_id . "'";
            }
        } elseif (in_array($status, ['cancelled', 'canceled'], true)) {
            $cancelled_status_id = $this->getSubscriptionStatusIdByNames(['cancelled', 'canceled', 'annule', 'annulé']);

            if ($cancelled_status_id > 0) {
                $updates[] = "`subscription_status_id` = '" . (int)$cancelled_status_id . "'";
            }
        }

        if (!$updates) {
            return;
        }

        $updates[] = "`date_modified` = NOW()";

        $this->db->query("UPDATE `" . DB_PREFIX . "subscription` SET " . implode(', ', $updates) . " WHERE `subscription_id` = '" . (int)$subscription_id . "'");
        $this->log('[subscription] progress_updated order=' . $order_id . ' subscription=' . $subscription_id . ' rebill_count=' . $rebill_count . ' duration=' . $duration . ' status=' . $status);
    }

    public function getProductSettings(int $product_id): array {
        $defaults = [
            'product_id' => $product_id,
            'et_mode' => 'standard',
            'mp_enabled' => 0,
            'mp_mode' => 'daily',
            'mp_value' => 2,
            'mp_repeat' => 0
        ];

        if (!$this->hasTable('easytransac_product')) {
            return $defaults;
        }

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_product` WHERE `product_id` = '" . (int)$product_id . "' LIMIT 1");

        if ($query->num_rows) {
            return $query->row;
        }

        return $defaults;
    }

    public function getCartEtMode(array $products = []): string {
        $this->normalizeNativeSubscriptionDefaults();

        $products = $this->getCartProducts($products);

        if (!$products) {
            return 'standard';
        }

        $has_multiple = false;
        $has_rebill = false;

        foreach ($products as $product) {
            if ($this->hasNativeSubscription($product)) {
                $has_rebill = true;
            }

            $product_id = (int)($product['product_id'] ?? 0);

            if ($product_id <= 0) {
                continue;
            }

            $settings = $this->getProductSettings($product_id);

            if (($settings['et_mode'] ?? 'standard') === 'multiple' && !empty($settings['mp_enabled'])) {
                $has_multiple = true;
            }

            if (($settings['et_mode'] ?? 'standard') === 'rebill') {
                $has_rebill = true;
            }
        }

        if ($has_multiple && $has_rebill) {
            return 'mixed';
        }

        if ($has_multiple) {
            return 'multiple';
        }

        if ($has_rebill) {
            return 'rebill';
        }

        return 'standard';
    }

    public function getRecurringCartValidation(array $products = []): array {
        $this->load->language('extension/payment/easytransac');
        $this->normalizeNativeSubscriptionDefaults();

        $products = $this->getCartProducts($products);
        $result = [
            'valid' => true,
            'reason' => 'none',
            'message' => ''
        ];

        if (!$products) {
            return $result;
        }

        $recurring_quantity = 0;
        $recurring_line_items = 0;
        $recurring_quantity_gt_one = false;
        $non_recurring_line_items = 0;
        $recurring_product_ids = [];
        $line_item_count = 0;
        $total_quantity = 0;
        $cart_debug = [];

        foreach ($products as $product) {
            $quantity = (int)($product['quantity'] ?? 0);

            if ($quantity <= 0) {
                continue;
            }

            $line_item_count++;
            $total_quantity += $quantity;

            $product_id = (int)($product['product_id'] ?? 0);
            $settings = $this->getProductSettings($product_id);
            $is_recurring = false;
            $native_subscription = $this->getNativeSubscriptionContext($product);
            $mode = (string)($settings['et_mode'] ?? 'standard');
            $mp_enabled = (int)($settings['mp_enabled'] ?? 0);

            if ($native_subscription) {
                $is_recurring = true;
                $mode = 'rebill';
            } elseif ($mode !== '') {
                if ($mode === 'rebill') {
                    $is_recurring = true;
                } elseif ($mode === 'multiple' && $mp_enabled) {
                    $is_recurring = true;
                }
            }

            $cart_debug[] = 'product_id=' . $product_id
                . ', quantity=' . $quantity
                . ', mode=' . $mode
                . ', mp_enabled=' . $mp_enabled
                . ', native_subscription=' . ($native_subscription ? 'yes' : 'no')
                . ', recurring=' . ($is_recurring ? 'yes' : 'no');

            if ($native_subscription && !empty($native_subscription['unsupported_trial'])) {
                $result = [
                    'valid' => false,
                    'reason' => 'unsupported_trial',
                    'message' => $this->text(
                        'error_subscription_trial_not_supported',
                        'Subscription trial periods are not supported with EasyTransac Rebill.'
                    )
                ];
                $this->log('[recurring] valid=no reason=unsupported_trial product_id=' . $product_id);

                return $result;
            }

            if ($native_subscription && !empty($native_subscription['unsupported_frequency'])) {
                $result = [
                    'valid' => false,
                    'reason' => 'unsupported_frequency',
                    'message' => $this->text(
                        'error_subscription_frequency_not_supported',
                        'This subscription frequency is not supported by EasyTransac Rebill.'
                    )
                ];
                $this->log('[recurring] valid=no reason=unsupported_frequency product_id=' . $product_id . ' frequency=' . ($native_subscription['frequency'] ?? '') . ' cycle=' . ($native_subscription['cycle'] ?? ''));

                return $result;
            }

            if ($is_recurring) {
                $recurring_quantity += $quantity;
                $recurring_line_items++;
                $recurring_product_ids[$product_id] = true;

                if ($quantity > 1) {
                    $recurring_quantity_gt_one = true;
                }
            } else {
                $non_recurring_line_items++;
            }
        }

        if ($recurring_quantity === 0) {
            $this->log('[recurring] valid=yes reason=no_recurring_product details=' . implode(' | ', $cart_debug));

            return $result;
        }

        if ($non_recurring_line_items > 0) {
            $result = [
                'valid' => false,
                'reason' => 'with_other_items',
                'message' => $this->text(
                    'error_recurring_cart_with_other_items',
                    'Subscription or instalment EasyTransac products must be purchased alone, without other items in the cart.'
                )
            ];
            $this->log('[recurring] valid=no reason=recurring_with_other_items recurring_count=' . $recurring_line_items . ' recurring_products=' . count($recurring_product_ids) . ' line_count=' . $line_item_count . ' non_recurring_line_items=' . $non_recurring_line_items . ' total_quantity=' . $total_quantity . ' details=' . implode(' | ', $cart_debug));

            return $result;
        }

        if (count($recurring_product_ids) > 1) {
            $result = [
                'valid' => false,
                'reason' => 'multiple_products',
                'message' => $this->text(
                    'error_recurring_cart_multiple_products',
                    'Only one subscription or instalment product can be purchased per order.'
                )
            ];
            $this->log('[recurring] valid=no reason=multiple_recurring_products recurring_count=' . $recurring_line_items . ' recurring_products=' . count($recurring_product_ids) . ' line_count=' . $line_item_count . ' total_quantity=' . $total_quantity . ' details=' . implode(' | ', $cart_debug));

            return $result;
        }

        if ($recurring_quantity_gt_one || $recurring_quantity > 1 || $total_quantity > 1) {
            $result = [
                'valid' => false,
                'reason' => 'invalid_quantity',
                'message' => $this->text(
                    'error_recurring_cart_quantity',
                    'The quantity of a subscription or instalment product must be equal to 1.'
                )
            ];
            $this->log('[recurring] valid=no reason=invalid_quantity recurring_quantity=' . $recurring_quantity . ' recurring_products=' . count($recurring_product_ids) . ' total_quantity=' . $total_quantity . ' details=' . implode(' | ', $cart_debug));

            return $result;
        }

        $this->log('[recurring] valid=yes reason=single_recurring_product recurring_quantity=' . $recurring_quantity . ' details=' . implode(' | ', $cart_debug));

        return $result;
    }

    public function checkRecurringCart(array $products = [], ?string &$error_message = null): bool {
        // OpenCart model proxies can drop by-reference output params, so the
        // controller should prefer getRecurringCartValidation().
        $result = $this->getRecurringCartValidation($products);
        $error_message = (string)($result['message'] ?? '');

        return (bool)($result['valid'] ?? true);
    }

    public function buildCheckoutNotice(array $products = []): string {
        $this->load->language('extension/payment/easytransac');
        $this->normalizeNativeSubscriptionDefaults();

        $products = $this->getCartProducts($products);

        foreach ($products as $product) {
            $native_subscription = $this->getNativeSubscriptionContext($product);

            if ($native_subscription && !empty($native_subscription['rebill_period'])) {
                return match ((string)$native_subscription['rebill_period']) {
                    'daily' => $this->language->get('text_checkout_notice_rebill_daily'),
                    'weekly' => $this->language->get('text_checkout_notice_rebill_weekly'),
                    'monthly' => $this->language->get('text_checkout_notice_rebill_monthly'),
                    'bimonthly' => $this->language->get('text_checkout_notice_rebill_bimonthly'),
                    'quarterly' => $this->language->get('text_checkout_notice_rebill_quarterly'),
                    'biannual' => $this->language->get('text_checkout_notice_rebill_biannual'),
                    'yearly' => $this->language->get('text_checkout_notice_rebill_yearly'),
                    default => '',
                };
            }

            $product_id = (int)($product['product_id'] ?? 0);

            if ($product_id <= 0) {
                continue;
            }

            $settings = $this->getProductSettings($product_id);
            $mode = (string)($settings['et_mode'] ?? 'standard');

            if ($mode === 'multiple' && !empty($settings['mp_enabled'])) {
                $value = (int)($settings['mp_value'] ?? 0);

                if (($settings['mp_mode'] ?? 'daily') === 'monthly' && $value > 0) {
                    return sprintf($this->language->get('text_checkout_notice_multiple_months'), $value);
                }

                if ($value > 0) {
                    return sprintf($this->language->get('text_checkout_notice_multiple_days'), $value);
                }
            }

            if ($mode === 'rebill') {
                $period = (string)($settings['rebill_period'] ?? '');

                return match ($period) {
                    'daily' => $this->language->get('text_checkout_notice_rebill_daily'),
                    'weekly' => $this->language->get('text_checkout_notice_rebill_weekly'),
                    'monthly' => $this->language->get('text_checkout_notice_rebill_monthly'),
                    'bimonthly' => $this->language->get('text_checkout_notice_rebill_bimonthly'),
                    'quarterly' => $this->language->get('text_checkout_notice_rebill_quarterly'),
                    'biannual' => $this->language->get('text_checkout_notice_rebill_biannual'),
                    'yearly' => $this->language->get('text_checkout_notice_rebill_yearly'),
                    default => '',
                };
            }
        }

        return '';
    }

    public function getAvailableMethodCodes(array $products = []): array {
        $codes = [];
        $cart_mode = $this->getCartEtMode($products);

        if ($this->config->get('payment_easytransac_enable_card')) {
            $codes[] = 'card';
        }

        if ($this->config->get('payment_easytransac_enable_sepa')) {
            $codes[] = 'sepa';
        }

        if ($this->config->get('payment_easytransac_enable_pbb') && !in_array($cart_mode, ['multiple', 'rebill', 'mixed'], true)) {
            $codes[] = 'pbb';
        }

        return $codes;
    }

    public function getMethods(array $address = []): array {
        $this->load->language('extension/payment/easytransac');
        $this->normalizeNativeSubscriptionDefaults();

        $method_data = [];
        $geo_zone_id = (int)$this->config->get('payment_easytransac_geo_zone_id');

        $enabled_method_codes = $this->getAvailableMethodCodes();
        $enabled_methods = [];

        foreach ($enabled_method_codes as $enabled_method_code) {
            $enabled_methods[] = $this->getMethodLabel($enabled_method_code);
        }

        if (!$enabled_methods) {
            return $method_data;
        }

        if ($geo_zone_id) {
            $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE `geo_zone_id` = '" . (int)$geo_zone_id . "' AND `country_id` = '" . (int)$address['country_id'] . "' AND (`zone_id` = '" . (int)$address['zone_id'] . "' OR `zone_id` = '0')");
            if (!$query->num_rows) {
                return $method_data;
            }
        }

        $name = $this->language->get('text_title');
        if ($enabled_methods) {
            $name .= ' - ' . implode(' / ', $enabled_methods);
        }

        return [
            'code'       => 'easytransac',
            'name'       => $name,
            'option'     => [
                'easytransac' => [
                    'code' => 'easytransac.easytransac',
                    'name' => $name
                ]
            ],
            'sort_order' => 0
        ];
    }


    public function getMethod($address, $total = 0): array {
        $methods = $this->getMethods(is_array($address) ? $address : []);

        if (!$methods) {
            return [];
        }

        return [
            'code'       => 'easytransac',
            'title'      => $methods['name'] ?? $this->language->get('text_title'),
            'terms'      => '',
            'recurring'  => true,
            'sort_order' => (int)($methods['sort_order'] ?? 0)
        ];
    }

    public function recurringPayments(): bool {
        return true;
    }

    public function log(string $message): void {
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

    public function upsertTransaction(array $data): void {
        $this->ensureTransactionTable();

        $order_id = (int)($data['order_id'] ?? 0);
        $tid = $this->db->escape((string)($data['tid'] ?? ''));
        $request_id = $this->db->escape((string)($data['request_id'] ?? ''));
        $operation_type = $this->db->escape((string)($data['operation_type'] ?? ''));
        $payment_method = $this->db->escape((string)($data['payment_method'] ?? ''));
        $status = $this->db->escape((string)($data['status'] ?? ''));
        $amount = (int)($data['amount'] ?? 0);
        $currency = $this->db->escape((string)($data['currency'] ?? 'EUR'));
        $payload = $this->db->escape((string)($data['payload'] ?? ''));

        $existing = $this->db->query("SELECT `easytransac_transaction_id` FROM `" . DB_PREFIX . "easytransac_transaction` WHERE `order_id` = '" . $order_id . "' ORDER BY `easytransac_transaction_id` DESC LIMIT 1");

        if ($existing->num_rows) {
            $this->db->query("UPDATE `" . DB_PREFIX . "easytransac_transaction` SET `tid` = '" . $tid . "', `request_id` = '" . $request_id . "', `operation_type` = '" . $operation_type . "', `payment_method` = '" . $payment_method . "', `status` = '" . $status . "', `amount` = '" . $amount . "', `currency` = '" . $currency . "', `payload` = '" . $payload . "', `date_modified` = NOW() WHERE `easytransac_transaction_id` = '" . (int)$existing->row['easytransac_transaction_id'] . "'");
        } else {
            $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_transaction` SET `order_id` = '" . $order_id . "', `tid` = '" . $tid . "', `request_id` = '" . $request_id . "', `operation_type` = '" . $operation_type . "', `payment_method` = '" . $payment_method . "', `status` = '" . $status . "', `amount` = '" . $amount . "', `currency` = '" . $currency . "', `payload` = '" . $payload . "', `date_added` = NOW(), `date_modified` = NOW()");
        }
    }

    public function getLatestTransactionByOrderId(int $order_id): array {
        if (!$this->hasTable('easytransac_transaction')) {
            return [];
        }

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_transaction` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `easytransac_transaction_id` DESC LIMIT 1");

        return $query->row ?: [];
    }

    public function getEasytransacCustomerByCustomerId(int $customer_id): array {
        if ($customer_id <= 0) {
            return [];
        }

        if (!$this->hasTable('easytransac_customer')) {
            return [];
        }

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_customer` WHERE `customer_id` = '" . (int)$customer_id . "' LIMIT 1");

        return $query->row ?: [];
    }

    public function addEasytransacCustomer(array $data): int {
        $this->ensureCustomerTable();

        $customer_id = (int)($data['customer_id'] ?? 0);

        if ($customer_id <= 0) {
            return 0;
        }

        $existing = $this->getEasytransacCustomerByCustomerId($customer_id);

        if ($existing) {
            return (int)($existing['easytransac_customer_id'] ?? 0);
        }

        $client_id = $this->db->escape((string)($data['client_id'] ?? ''));
        $alias = $this->db->escape((string)($data['alias'] ?? ''));
        $card_number = $this->db->escape((string)($data['card_number'] ?? ''));

        $client_id_sql = $client_id !== '' ? "'" . $client_id . "'" : "NULL";
        $alias_sql = $alias !== '' ? "'" . $alias . "'" : "NULL";
        $card_number_sql = $card_number !== '' ? "'" . $card_number . "'" : "NULL";

        $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_customer` SET `customer_id` = '" . $customer_id . "', `client_id` = " . $client_id_sql . ", `alias` = " . $alias_sql . ", `card_number` = " . $card_number_sql . ", `date_added` = NOW(), `date_modified` = NOW()");

        return (int)$this->db->getLastId();
    }

    public function ensureEasytransacCustomerForOrder(array $order_info): void {
        $customer_id = (int)($order_info['customer_id'] ?? 0);

        if ($customer_id <= 0) {
            return;
        }

        $this->addEasytransacCustomer([
            'customer_id' => $customer_id,
            'client_id' => '',
            'alias' => '',
            'card_number' => ''
        ]);
    }


    public function addTransactionMessage(array $data): void {
        $this->ensureMessageTable();

        $order_id = (int)($data['order_id'] ?? 0);
        $message = trim((string)($data['message'] ?? ''));

        if ($order_id <= 0 || $message === '') {
            return;
        }

        if (function_exists('mb_strlen') && mb_strlen($message, 'UTF-8') > 255) {
            $message = mb_substr($message, 0, 255, 'UTF-8');
        } elseif (strlen($message) > 255) {
            $message = substr($message, 0, 255);
        }

        $tid = $this->db->escape((string)($data['tid'] ?? ''));
        $status = $this->db->escape((string)($data['status'] ?? ''));
        $amount = isset($data['amount']) && $data['amount'] !== null ? (int)$data['amount'] : null;
        $currency = $this->db->escape((string)($data['currency'] ?? ''));
        $payload = $this->db->escape((string)($data['payload'] ?? ''));
        $message = $this->db->escape(strip_tags($message));

        $amount_sql = $amount !== null ? "'" . $amount . "'" : "NULL";
        $tid_sql = $tid !== '' ? "'" . $tid . "'" : "NULL";
        $status_sql = $status !== '' ? "'" . $status . "'" : "NULL";
        $currency_sql = $currency !== '' ? "'" . $currency . "'" : "NULL";
        $payload_sql = $payload !== '' ? "'" . $payload . "'" : "NULL";

        $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_message` SET `order_id` = '" . $order_id . "', `tid` = " . $tid_sql . ", `message` = '" . $message . "', `status` = " . $status_sql . ", `amount` = " . $amount_sql . ", `currency` = " . $currency_sql . ", `payload` = " . $payload_sql . ", `date_added` = NOW()");
    }

    public function getMessagesByOrderId(int $order_id): array {
        $this->ensureMessageTable();

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_message` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `date_added` DESC, `easytransac_message_id` DESC");

        return $query->rows ?: [];
    }

    public function insertRefundIfMissing(array $data): void {
        $this->ensureRefundTable();

        $order_id = (int)($data['order_id'] ?? 0);
        $amount = (int)($data['amount'] ?? 0);
        $status = trim((string)($data['status'] ?? ''));

        if ($order_id <= 0 || $amount <= 0 || $status === '') {
            return;
        }

        $tid_raw = (string)($data['tid'] ?? '');
        $tid = $this->db->escape($tid_raw);
        $status_escaped = $this->db->escape($status);
        $duplicate = $this->db->query("SELECT `easytransac_refund_id` FROM `" . DB_PREFIX . "easytransac_refund` WHERE `order_id` = '" . $order_id . "' AND `amount` = '" . $amount . "' AND `status` = '" . $status_escaped . "' AND (`tid` = '" . $tid . "' OR (`tid` IS NULL AND '" . $tid . "' = '')) LIMIT 1");

        if ($duplicate->num_rows) {
            return;
        }

        $currency = $this->db->escape((string)($data['currency'] ?? 'EUR'));
        $message = $this->db->escape(strip_tags((string)($data['message'] ?? '')));
        $payload = $this->db->escape((string)($data['payload'] ?? ''));
        $tid_sql = $tid !== '' ? "'" . $tid . "'" : "NULL";
        $currency_sql = $currency !== '' ? "'" . $currency . "'" : "NULL";
        $message_sql = $message !== '' ? "'" . $message . "'" : "NULL";
        $payload_sql = $payload !== '' ? "'" . $payload . "'" : "NULL";

        $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_refund` SET `order_id` = '" . $order_id . "', `tid` = " . $tid_sql . ", `amount` = '" . $amount . "', `currency` = " . $currency_sql . ", `status` = '" . $status_escaped . "', `message` = " . $message_sql . ", `payload` = " . $payload_sql . ", `date_added` = NOW()");
    }

    public function getTotalRefundedCentsByOrderId(int $order_id): int {
        $this->ensureRefundTable();

        $query = $this->db->query("SELECT COALESCE(SUM(`amount`), 0) AS `total` FROM `" . DB_PREFIX . "easytransac_refund` WHERE `order_id` = '" . (int)$order_id . "' AND `status` = 'success'");

        return (int)($query->row['total'] ?? 0);
    }

    public function getRemainingRefundableCents(array $order_info): int {
        $order_id = (int)($order_info['order_id'] ?? 0);

        if ($order_id <= 0) {
            return 0;
        }

        $order_total = (int)round(((float)($order_info['total'] ?? 0)) * 100);
        $already_refunded = $this->getTotalRefundedCentsByOrderId($order_id);

        return max(0, $order_total - $already_refunded);
    }

    public function upsertSchedule(array $data): void {
        $this->ensureScheduleTable();

        $order_id = (int)($data['order_id'] ?? 0);
        $cart_id = isset($data['cart_id']) ? (int)$data['cart_id'] : null;
        $tid = trim((string)($data['tid'] ?? ''));

        if ($order_id <= 0 || $tid === '') {
            return;
        }

        $original_tid = $this->db->escape((string)($data['original_tid'] ?? ''));
        $mode = $this->db->escape((string)($data['mode'] ?? ''));
        $period = $this->db->escape((string)($data['period'] ?? ''));
        $status = $this->db->escape((string)($data['status'] ?? ''));
        $status_element = $this->db->escape((string)($data['status_element'] ?? ''));
        $payload = $this->db->escape((string)($data['payload'] ?? ''));
        $value = isset($data['value']) && $data['value'] !== null ? (int)$data['value'] : null;
        $amount = isset($data['amount']) && $data['amount'] !== null ? (int)$data['amount'] : null;
        $instalment_count = isset($data['instalment_count']) && $data['instalment_count'] !== null ? (int)$data['instalment_count'] : null;
        $instalment_repeat = isset($data['instalment_repeat']) && $data['instalment_repeat'] !== null ? (int)$data['instalment_repeat'] : null;
        $escaped_tid = $this->db->escape($tid);
        $cart_sql = $cart_id !== null ? "'" . (int)$cart_id . "'" : "NULL";
        $value_sql = $value !== null ? "'" . (int)$value . "'" : "NULL";
        $amount_sql = $amount !== null ? "'" . (int)$amount . "'" : "NULL";
        $instalment_count_sql = $instalment_count !== null ? "'" . (int)$instalment_count . "'" : "NULL";
        $instalment_repeat_sql = $instalment_repeat !== null ? "'" . (int)$instalment_repeat . "'" : "NULL";
        $original_tid_sql = $original_tid !== '' ? "'" . $original_tid . "'" : "NULL";
        $period_sql = $period !== '' ? "'" . $period . "'" : "NULL";
        $status_sql = $status !== '' ? "'" . $status . "'" : "NULL";
        $status_element_sql = $status_element !== '' ? "'" . $status_element . "'" : "NULL";
        $mode_sql = $mode !== '' ? "'" . $mode . "'" : "NULL";
        $payload_sql = $payload !== '' ? "'" . $payload . "'" : "NULL";

        $existing = $this->db->query("SELECT `easytransac_schedule_id` FROM `" . DB_PREFIX . "easytransac_schedule` WHERE `tid` = '" . $escaped_tid . "' ORDER BY `easytransac_schedule_id` DESC LIMIT 1");

        if ($existing->num_rows) {
            $this->db->query("UPDATE `" . DB_PREFIX . "easytransac_schedule` SET `order_id` = '" . $order_id . "', `cart_id` = " . $cart_sql . ", `original_tid` = " . $original_tid_sql . ", `mode` = " . $mode_sql . ", `period` = " . $period_sql . ", `value` = " . $value_sql . ", `status` = " . $status_sql . ", `status_element` = " . $status_element_sql . ", `amount` = " . $amount_sql . ", `instalment_count` = " . $instalment_count_sql . ", `instalment_repeat` = " . $instalment_repeat_sql . ", `payload` = " . $payload_sql . ", `date_modified` = NOW() WHERE `easytransac_schedule_id` = '" . (int)$existing->row['easytransac_schedule_id'] . "'");
        } else {
            $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_schedule` SET `order_id` = '" . $order_id . "', `cart_id` = " . $cart_sql . ", `tid` = '" . $escaped_tid . "', `original_tid` = " . $original_tid_sql . ", `mode` = " . $mode_sql . ", `period` = " . $period_sql . ", `value` = " . $value_sql . ", `status` = " . $status_sql . ", `status_element` = " . $status_element_sql . ", `amount` = " . $amount_sql . ", `instalment_count` = " . $instalment_count_sql . ", `instalment_repeat` = " . $instalment_repeat_sql . ", `payload` = " . $payload_sql . ", `date_added` = NOW(), `date_modified` = NOW()");
        }
    }

    public function getSchedulesByOrderId(int $order_id): array {
        $this->ensureScheduleTable();

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_schedule` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `date_added` ASC, `easytransac_schedule_id` ASC");

        return $query->rows ?: [];
    }

	public function updateEasytransacCustomer(int $customer_id, array $data): void {
        if ($customer_id <= 0) {
            return;
        }

        $this->ensureCustomerTable();

        if (!$this->getEasytransacCustomerByCustomerId($customer_id)) {
            $this->addEasytransacCustomer([
                'customer_id' => $customer_id,
                'client_id' => (string)($data['client_id'] ?? ''),
                'alias' => (string)($data['alias'] ?? ''),
                'card_number' => (string)($data['card_number'] ?? '')
            ]);

            return;
        }

	    $updates = [];
	
	    if (array_key_exists('client_id', $data)) {
	        $updates[] = "client_id = '" . $this->db->escape((string)$data['client_id']) . "'";
	    }
	
	    if (array_key_exists('alias', $data)) {
	        $updates[] = "alias = '" . $this->db->escape((string)$data['alias']) . "'";
	    }
	
	    if (array_key_exists('card_number', $data)) {
	        $updates[] = "card_number = '" . $this->db->escape((string)$data['card_number']) . "'";
	    }
	
	    $updates[] = "date_modified = NOW()";
	
	    $this->db->query("
	        UPDATE `" . DB_PREFIX . "easytransac_customer`
	        SET " . implode(', ', $updates) . "
	        WHERE customer_id = '" . (int)$customer_id . "'
	    ");
	}
}
