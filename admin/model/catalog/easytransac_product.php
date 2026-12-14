<?php
namespace Opencart\Admin\Model\Extension\EasytransacOc4\Catalog;

class EasytransacProduct extends \Opencart\System\Engine\Model {
    private function clamp(int $value, int $min, int $max): int {
        return max($min, min($max, $value));
    }

    private function extractPrice($value): float {
        if (is_int($value) || is_float($value)) {
            return (float)$value;
        }

        $value = str_replace(["\xc2\xa0", ' '], '', (string)$value);
        $value = str_replace(',', '.', $value);
        $value = preg_replace('/[^0-9.\-]/', '', $value) ?? '';

        if (substr_count($value, '.') > 1) {
            $parts = explode('.', $value);
            $value = array_shift($parts) . '.' . implode('', $parts);
        }

        return is_numeric($value) ? (float)$value : 0.0;
    }

    private function ensureTable(): void {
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

    public function saveProductSettings(int $product_id, array $data): void {
        $this->ensureTable();

        $mode = (string)($data['easytransac_mode'] ?? 'standard');
        if (!in_array($mode, ['standard', 'multiple', 'rebill'], true)) {
            $mode = 'standard';
        }

        $price = $this->extractPrice($data['price'] ?? 0);
        if (in_array($mode, ['multiple', 'rebill'], true) && $price < 100) {
            $mode = 'standard';
        }

        $mp_enabled = ($mode === 'multiple') ? 1 : 0;
        $mp_mode = (string)($data['easytransac_multiple_mode'] ?? 'daily');
        if (!in_array($mp_mode, ['daily', 'monthly'], true)) {
            $mp_mode = 'daily';
        }

        $mp_days_value = (int)($data['easytransac_multiple_days_value'] ?? ($data['easytransac_multiple_value'] ?? 2));
        $mp_months_value = (int)($data['easytransac_multiple_months_value'] ?? ($data['easytransac_multiple_value'] ?? 1));

        if ($mode === 'multiple') {
            if ($mp_mode === 'daily') {
                $mp_value = $this->clamp($mp_days_value ?: 2, 2, 6);
            } else {
                $mp_value = $this->clamp($mp_months_value ?: 1, 1, 3);
            }
        } else {
            $mp_value = 2;
        }

        $mp_repeat = 0;

        $query = $this->db->query("SELECT `easytransac_product_id` FROM `" . DB_PREFIX . "easytransac_product` WHERE `product_id` = '" . (int)$product_id . "'");

        if ($query->num_rows) {
            $this->db->query("UPDATE `" . DB_PREFIX . "easytransac_product` SET `et_mode` = '" . $this->db->escape($mode) . "', `mp_enabled` = '" . (int)$mp_enabled . "', `mp_mode` = '" . $this->db->escape($mp_mode) . "', `mp_value` = '" . (int)$mp_value . "', `mp_repeat` = '" . (int)$mp_repeat . "', `date_modified` = NOW() WHERE `product_id` = '" . (int)$product_id . "'");
        } else {
            $this->db->query("INSERT INTO `" . DB_PREFIX . "easytransac_product` SET `product_id` = '" . (int)$product_id . "', `et_mode` = '" . $this->db->escape($mode) . "', `mp_enabled` = '" . (int)$mp_enabled . "', `mp_mode` = '" . $this->db->escape($mp_mode) . "', `mp_value` = '" . (int)$mp_value . "', `mp_repeat` = '" . (int)$mp_repeat . "', `date_added` = NOW(), `date_modified` = NOW()");
        }
    }

    public function getProductSettings(int $product_id): array {
        $this->ensureTable();

        $query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "easytransac_product` WHERE `product_id` = '" . (int)$product_id . "' LIMIT 1");

        if ($query->num_rows) {
            return $query->row;
        }

        return [
            'product_id'  => $product_id,
            'et_mode'     => 'standard',
            'mp_enabled'  => 0,
            'mp_mode'     => 'daily',
            'mp_value'    => 2,
            'mp_repeat'   => 0,
        ];
    }

    public function deleteProductSettings(int $product_id): void {
        $this->ensureTable();
        $this->db->query("DELETE FROM `" . DB_PREFIX . "easytransac_product` WHERE `product_id` = '" . (int)$product_id . "'");
    }
}
