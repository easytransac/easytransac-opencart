<?php

namespace EasyTransac\OpenCart;

/**
 * Payment attempts of orders and the transactions they produced.
 */
final class PaymentStore
{
    private const MAX_EVENTS = 100;

    /** @var object OpenCart database */
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public static function schema(): array
    {
        $p = DB_PREFIX;

        return [
            "CREATE TABLE IF NOT EXISTS `{$p}easytransac_payment` (
                `order_id` INT UNSIGNED NOT NULL,
                `operation_type` VARCHAR(16) NOT NULL,
                `plan` VARCHAR(32) NOT NULL DEFAULT 'single',
                `amount_cents` INT UNSIGNED NOT NULL,
                `expected_cents` INT UNSIGNED NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `request_id` VARCHAR(64) NULL,
                `tid` VARCHAR(64) NULL,
                `status` VARCHAR(16) NOT NULL DEFAULT 'awaiting',
                `refunded_cents` INT UNSIGNED NOT NULL DEFAULT 0,
                `charges` INT UNSIGNED NOT NULL DEFAULT 0,
                `plan_stopped` TINYINT(1) NOT NULL DEFAULT 0,
                `events` TEXT NULL,
                `date_added` DATETIME NOT NULL,
                `date_modified` DATETIME NOT NULL,
                PRIMARY KEY (`order_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}easytransac_customer` (
                `customer_id` INT UNSIGNED NOT NULL,
                `client_id` VARCHAR(64) NOT NULL,
                PRIMARY KEY (`customer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }

    /**
     * Tables of extension 1.x: customer ids are dropped (they could belong to another customer), the order => transaction table is kept for old orders.
     */
    public function migrate(): void
    {
        $p = DB_PREFIX;
        // Detected from the table, not from the settings: they are gone when 1.x was uninstalled before the update.
        $legacy = $this->db->query("SHOW TABLES LIKE '{$p}easytransac_customer'")->num_rows
            && $this->db->query("SHOW COLUMNS FROM `{$p}easytransac_customer` LIKE 'easytransac_customer_id'")->num_rows;
        if ($legacy) {
            $this->db->query("DROP TABLE `{$p}easytransac_customer`");
        }
        foreach (self::schema() as $sql) {
            $this->db->query($sql);
        }
    }

    public function get(int $orderId): ?array
    {
        $row = $this->db->query('SELECT * FROM `' . DB_PREFIX . 'easytransac_payment` WHERE `order_id` = ' . $orderId)->row;

        return $row ?: null;
    }

    public function start(int $orderId, string $operationType, string $plan, int $amountCents, int $expectedCents, string $currency): void
    {
        $existing = $this->get($orderId);
        if ($existing !== null && in_array($existing['status'], ['paid', 'pending', 'refunded'], true)) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $values = [
            'operation_type' => $operationType, 'plan' => $plan, 'amount_cents' => $amountCents, 'expected_cents' => $expectedCents,
            'currency' => $currency, 'request_id' => null, 'tid' => null, 'status' => 'awaiting', 'date_modified' => $now,
        ];
        if ($existing === null) {
            $values += ['order_id' => $orderId, 'events' => '[]', 'date_added' => $now];
            $this->db->query('INSERT INTO `' . DB_PREFIX . 'easytransac_payment` SET ' . $this->assignments($values));
        } else {
            $this->update($orderId, $values);
        }
    }

    public function update(int $orderId, array $fields): void
    {
        $fields['date_modified'] = date('Y-m-d H:i:s');
        $this->db->query('UPDATE `' . DB_PREFIX . 'easytransac_payment` SET ' . $this->assignments($fields) . ' WHERE `order_id` = ' . $orderId);
    }

    /** Row for an order paid with extension 1.x, created on its first event */
    public function adopt(int $orderId, int $amountCents, string $currency, string $status): array
    {
        $legacy = $this->db->query("SHOW TABLES LIKE '" . $this->db->escape(DB_PREFIX . 'easytransac_transaction') . "'")->num_rows
            ? $this->db->query('SELECT `tid` FROM `' . DB_PREFIX . 'easytransac_transaction` WHERE `order_id` = ' . $orderId . ' ORDER BY 1 DESC LIMIT 1')->row
            : [];
        $now = date('Y-m-d H:i:s');
        $this->db->query('INSERT IGNORE INTO `' . DB_PREFIX . 'easytransac_payment` SET ' . $this->assignments([
            'order_id' => $orderId, 'operation_type' => 'payment', 'plan' => 'single', 'amount_cents' => $amountCents, 'expected_cents' => $amountCents,
            'currency' => $currency, 'tid' => $legacy['tid'] ?? null, 'status' => $status, 'events' => '[]', 'date_added' => $now, 'date_modified' => $now,
        ]));

        return $this->get($orderId);
    }

    public function wasApplied(int $orderId, string $key): bool
    {
        $row = $this->get($orderId);

        return $row !== null && in_array($key, json_decode((string) $row['events'], true) ?: [], true);
    }

    public function markApplied(int $orderId, string $key): void
    {
        $events = json_decode((string) ($this->get($orderId)['events'] ?? '[]'), true) ?: [];
        $events[] = $key;
        $this->update($orderId, ['events' => json_encode(array_slice($events, -self::MAX_EVENTS))]);
    }

    public function lock(string $name): bool
    {
        $row = $this->db->query("SELECT GET_LOCK('" . 'et_' . md5(DB_DATABASE . DB_PREFIX . $name) . "', 10) AS l")->row;

        return (int) ($row['l'] ?? 0) === 1;
    }

    public function unlock(string $name): void
    {
        $this->db->query("SELECT RELEASE_LOCK('" . 'et_' . md5(DB_DATABASE . DB_PREFIX . $name) . "')");
    }

    public function clientId(int $customerId): ?string
    {
        $row = $this->db->query('SELECT `client_id` FROM `' . DB_PREFIX . 'easytransac_customer` WHERE `customer_id` = ' . $customerId)->row;

        return $row['client_id'] ?? null;
    }

    public function saveClientId(int $customerId, string $clientId): void
    {
        $this->db->query('REPLACE INTO `' . DB_PREFIX . 'easytransac_customer` SET `customer_id` = ' . $customerId . ", `client_id` = '" . $this->db->escape($clientId) . "'");
    }

    private function assignments(array $values): string
    {
        $out = [];
        foreach ($values as $k => $v) {
            if ($v === null) {
                $out[] = '`' . $k . '` = NULL';
            } elseif (is_int($v)) {
                $out[] = '`' . $k . '` = ' . $v;
            } else {
                $out[] = '`' . $k . "` = '" . $this->db->escape((string) $v) . "'";
            }
        }

        return implode(', ', $out);
    }
}
