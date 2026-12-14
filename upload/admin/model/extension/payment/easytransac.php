<?php
class ModelExtensionPaymentEasytransac extends Model {
    private function hasColumn(string $table, string $column): bool {
        $query = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . $table . "` LIKE '" . $this->db->escape($column) . "'");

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

    private function ensureProductTable(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "easytransac_product` (
            `easytransac_product_id` INT(11) NOT NULL AUTO_INCREMENT,
            `product_id` INT(11) NOT NULL,
            `et_mode` VARCHAR(32) NOT NULL DEFAULT 'standard',
            `mp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
            `mp_mode` VARCHAR(32) NOT NULL DEFAULT 'daily',
            `mp_value` INT(11) NOT NULL DEFAULT 2,
            `mp_repeat` INT(11) NOT NULL DEFAULT 0,
            `date_added` DATETIME NOT NULL,
            `date_modified` DATETIME NOT NULL,
            PRIMARY KEY (`easytransac_product_id`),
            UNIQUE KEY `product_id` (`product_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function ensureSettingsBackupTable(): void {
        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "easytransac_setting_backup` (
            `easytransac_setting_backup_id` INT(11) NOT NULL AUTO_INCREMENT,
            `settings_json` MEDIUMTEXT NULL,
            `date_added` DATETIME NOT NULL,
            `date_modified` DATETIME NOT NULL,
            PRIMARY KEY (`easytransac_setting_backup_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function install(): void {
        $this->upgrade();
    }

    public function upgrade(): void {
        $this->ensureTransactionTable();
        $this->ensureCustomerTable();
        $this->ensureScheduleTable();
        $this->ensureMessageTable();
        $this->ensureRefundTable();
        $this->ensureProductTable();
        $this->ensureSettingsBackupTable();
    }

    public function backupSettings(array $settings): void {
        $this->ensureSettingsBackupTable();

        $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $exists = $this->db->query("SELECT `easytransac_setting_backup_id` FROM `" . DB_PREFIX . "easytransac_setting_backup` ORDER BY `easytransac_setting_backup_id` ASC LIMIT 1");

        if (!empty($exists->row['easytransac_setting_backup_id'])) {
            $this->db->query("UPDATE `" . DB_PREFIX . "easytransac_setting_backup` SET `settings_json` = '" . $this->db->escape((string)$json) . "', `date_modified` = NOW() WHERE `easytransac_setting_backup_id` = '" . (int)$exists->row['easytransac_setting_backup_id'] . "'");
        } else {
            $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_setting_backup` SET `settings_json` = '" . $this->db->escape((string)$json) . "', `date_added` = NOW(), `date_modified` = NOW()");
        }
    }

    public function getBackupSettings(): array {
        $this->ensureSettingsBackupTable();

        $query = $this->db->query("SELECT `settings_json` FROM `" . DB_PREFIX . "easytransac_setting_backup` ORDER BY `easytransac_setting_backup_id` ASC LIMIT 1");

        if (empty($query->row['settings_json'])) {
            return [];
        }

        $settings = json_decode((string)$query->row['settings_json'], true);

        return is_array($settings) ? $settings : [];
    }

    public function uninstall(): void {
        $this->ensureSettingsBackupTable();
    }

    public function getSchedulesByOrderId(int $order_id): array {
        $this->ensureScheduleTable();

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_schedule` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `date_added` ASC, `easytransac_schedule_id` ASC");

        return $query->rows ?: [];
    }

    public function getMessagesByOrderId(int $order_id): array {
        $this->ensureMessageTable();

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_message` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `date_added` DESC, `easytransac_message_id` DESC");

        return $query->rows ?: [];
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

    public function getLatestTransactionByOrderId(int $order_id): array {
        $this->ensureTransactionTable();

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_transaction` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `easytransac_transaction_id` DESC LIMIT 1");

        return $query->row ?: [];
    }

    public function getRefundableTransactionByOrderId(int $order_id): array {
        $this->ensureTransactionTable();
        $this->ensureScheduleTable();

        $approved = ["'captured'", "'success'", "'paid'", "'approved'", "'done'", "'succeeded'"];
        $methods = ["'card'", "'oneclick'", "'creditcard'", "'credit card'", "'credit_card'", "'cb'", "'carte'", "'carte bancaire'", "'visa'", "'mastercard'", "'master card'", "'master-card'", "'googlepay'", "'google pay'", "'applepay'", "'apple pay'", "'page'", "'api'"];
        $excluded_methods = ["'sepa'", "'debit'", "'directdebit'", "'direct debit'", "'pbb'", "'paybybank'", "'pay by bank'", "'bank'"];
        $excluded_operations = ["'debit'", "'paybybank'", "'pbb'", "'rebill'"];

        // Refund is available for standard EasyTransac captured payments made by card,
        // Google Pay or Apple Pay. EasyTransac can store card payments as
        // PaymentMethod=Api for Drop-in or PaymentMethod=Page for hosted page.
        // Never expose refund for Pay By Bank, SEPA, or rebill/multiplepay orders,
        // even if the recurring schedule was later cancelled.
        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_transaction` t
            WHERE t.`order_id` = '" . (int)$order_id . "'
              AND t.`tid` IS NOT NULL
              AND t.`tid` != ''
              AND (t.`operation_type` IS NULL OR t.`operation_type` = '' OR LOWER(t.`operation_type`) NOT IN (" . implode(',', $excluded_operations) . "))
              AND LOWER(t.`payment_method`) IN (" . implode(',', $methods) . ")
              AND LOWER(t.`payment_method`) NOT IN (" . implode(',', $excluded_methods) . ")
              AND LOWER(t.`status`) IN (" . implode(',', $approved) . ")
              AND NOT EXISTS (
                  SELECT 1 FROM `" . DB_PREFIX . "easytransac_schedule` s
                  WHERE s.`order_id` = t.`order_id`
                    AND LOWER(s.`mode`) IN ('rebill', 'multiple')
              )
            ORDER BY t.`easytransac_transaction_id` DESC
            LIMIT 1");

        return $query->row ?: [];
    }

    public function insertRefund(array $data): void {
        $this->ensureRefundTable();

        $order_id = (int)($data['order_id'] ?? 0);
        $amount = (int)($data['amount'] ?? 0);
        $status = trim((string)($data['status'] ?? ''));

        if ($order_id <= 0 || $amount <= 0 || $status === '') {
            return;
        }

        $tid = $this->db->escape((string)($data['tid'] ?? ''));
        $currency = $this->db->escape((string)($data['currency'] ?? 'EUR'));
        $status = $this->db->escape($status);
        $message = $this->db->escape(strip_tags((string)($data['message'] ?? '')));
        $payload = $this->db->escape((string)($data['payload'] ?? ''));

        $tid_sql = $tid !== '' ? "'" . $tid . "'" : "NULL";
        $currency_sql = $currency !== '' ? "'" . $currency . "'" : "NULL";
        $message_sql = $message !== '' ? "'" . $message . "'" : "NULL";
        $payload_sql = $payload !== '' ? "'" . $payload . "'" : "NULL";

        $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_refund` SET `order_id` = '" . $order_id . "', `tid` = " . $tid_sql . ", `amount` = '" . $amount . "', `currency` = " . $currency_sql . ", `status` = '" . $status . "', `message` = " . $message_sql . ", `payload` = " . $payload_sql . ", `date_added` = NOW()");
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

    public function getRefundsByOrderId(int $order_id): array {
        $this->ensureRefundTable();

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_refund` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `date_added` DESC, `easytransac_refund_id` DESC");

        return $query->rows ?: [];
    }


    public function getCancelableScheduleByOrderId(int $order_id): array {
        $this->ensureScheduleTable();
        $this->ensureTransactionTable();

        $query = $this->db->query("SELECT s.*, (
                SELECT LOWER(t2.`payment_method`) FROM `" . DB_PREFIX . "easytransac_transaction` t2
                WHERE t2.`order_id` = s.`order_id`
                  AND t2.`tid` IS NOT NULL
                  AND t2.`tid` != ''
                  AND LOWER(t2.`operation_type`) = 'payment'
                  AND LOWER(t2.`payment_method`) NOT IN ('pbb', 'paybybank', 'pay by bank', 'bank')
                  AND LOWER(t2.`status`) IN ('captured', 'success', 'paid', 'approved', 'done')
                ORDER BY t2.`easytransac_transaction_id` DESC
                LIMIT 1
            ) AS `payment_method` FROM `" . DB_PREFIX . "easytransac_schedule` s
            WHERE s.`order_id` = '" . (int)$order_id . "'
              AND s.`tid` IS NOT NULL
              AND s.`tid` != ''
              AND LOWER(s.`mode`) IN ('rebill', 'multiple')
              AND (s.`status` IS NULL OR LOWER(s.`status`) NOT IN ('cancelled', 'canceled', 'cancel', 'terminated', 'ended'))
              AND EXISTS (
                  SELECT 1 FROM `" . DB_PREFIX . "easytransac_transaction` t
                  WHERE t.`order_id` = s.`order_id`
                    AND t.`tid` IS NOT NULL
                    AND t.`tid` != ''
                    AND LOWER(t.`operation_type`) = 'payment'
                    AND LOWER(t.`payment_method`) NOT IN ('pbb', 'paybybank', 'pay by bank', 'bank')
                    AND LOWER(t.`status`) IN ('captured', 'success', 'paid', 'approved', 'done')
              )
            ORDER BY s.`easytransac_schedule_id` DESC
            LIMIT 1");

        return $query->row ?: [];
    }

    public function updateScheduleStatus(int $easytransac_schedule_id, string $status, string $status_element = ''): void {
        $this->ensureScheduleTable();

        if ($easytransac_schedule_id <= 0 || trim($status) === '') {
            return;
        }

        $status = $this->db->escape(trim($status));
        $status_element = $this->db->escape(trim($status_element));
        $status_element_sql = $status_element !== '' ? "'" . $status_element . "'" : "NULL";

        $this->db->query("UPDATE `" . DB_PREFIX . "easytransac_schedule` SET `status` = '" . $status . "', `status_element` = " . $status_element_sql . ", `date_modified` = NOW() WHERE `easytransac_schedule_id` = '" . (int)$easytransac_schedule_id . "'");
    }

}
