<?php

namespace EasyTransac\OpenCart4;

use EasyTransac\Commerce\Support\Log;
use EasyTransac\OpenCart\Backend;
use EasyTransac\OpenCart\Flow;
use EasyTransac\OpenCart\Settings;

/**
 * OpenCart 4 side of the shared logic, for the catalog and the admin.
 */
final class Platform implements Backend
{
    public const CODE = 'easytransac';
    public const EXTENSION = 'easytransac_oc4';
    public const ROUTE = 'extension/easytransac_oc4/payment/easytransac';

    /** @var \Opencart\System\Engine\Registry */
    private $registry;
    /** @var bool */
    private $admin;

    public function __construct($registry, bool $admin)
    {
        $this->registry = $registry;
        $this->admin = $admin;
    }

    public function settings(): Settings
    {
        $config = $this->registry->get('config');

        return new Settings(function (string $key) use ($config) {
            return $config->get($key);
        });
    }

    public function flow(): Flow
    {
        return new Flow($this, $this->settings(), $this->log());
    }

    public function log(): Log
    {
        $logger = new \Opencart\System\Library\Log('easytransac.log');

        return new Log(function (string $level, string $message) use ($logger) {
            $logger->write(strtoupper($level) . ' ' . $message);
        }, $this->settings()->flag('debug'));
    }

    public function order(int $orderId): ?array
    {
        $db = $this->db();
        $order = $db->query('SELECT o.*, pc.`iso_code_2` AS payment_iso_code_2, sc.`iso_code_2` AS shipping_iso_code_2 FROM `' . DB_PREFIX . 'order` o LEFT JOIN `' . DB_PREFIX . 'country` pc ON (pc.`country_id` = o.`payment_country_id`) LEFT JOIN `' . DB_PREFIX . 'country` sc ON (sc.`country_id` = o.`shipping_country_id`) WHERE o.`order_id` = ' . $orderId)->row;
        if (!$order) {
            return null;
        }
        $method = json_decode((string) $order['payment_method'], true);
        $order['payment_code'] = is_array($method) ? (string) ($method['code'] ?? '') : '';
        // An order whose payment started here is still found if another method was chosen afterwards: a late payment is flagged.
        $started = (bool) $db->query('SELECT 1 FROM `' . DB_PREFIX . 'easytransac_payment` WHERE `order_id` = ' . $orderId)->num_rows;
        if (strpos($order['payment_code'], self::CODE . '.') !== 0 && !$started) {
            return null;
        }

        return $order;
    }

    public function addHistory(int $orderId, int $statusId, string $comment, bool $notify = false): void
    {
        if (!$this->admin) {
            $this->registry->get('load')->model('checkout/order');
            $this->registry->get('model_checkout_order')->addHistory($orderId, $statusId, $comment, $notify);

            return;
        }
        // The admin has no order history model: status and history line only (refunds, schedule stop).
        $db = $this->db();
        $db->query('UPDATE `' . DB_PREFIX . 'order` SET `order_status_id` = ' . $statusId . ', `date_modified` = NOW() WHERE `order_id` = ' . $orderId);
        $db->query('INSERT INTO `' . DB_PREFIX . 'order_history` SET `order_id` = ' . $orderId . ', `order_status_id` = ' . $statusId . ", `notify` = 0, `comment` = '" . $db->escape($comment) . "', `date_added` = NOW()");
    }

    public function setting(string $key)
    {
        return $this->registry->get('config')->get($key);
    }

    public function db()
    {
        return $this->registry->get('db');
    }

    public function sync(int $orderId): ?string
    {
        if (!$this->admin) {
            $this->flow()->refresh($orderId);

            return null;
        }
        // EASYTRANSAC_CATALOG_URL: acceptance tests only, when the shop URL does not resolve from the server itself.
        $catalog = defined('EASYTRANSAC_CATALOG_URL') ? EASYTRANSAC_CATALOG_URL : HTTP_CATALOG;

        return Flow::requestSync($catalog, self::ROUTE . '.sync', $orderId, (string) $this->settings()->get('secret'));
    }

    public function orderKey(int $orderId): string
    {
        return Flow::orderKey($orderId, (string) $this->settings()->get('secret'));
    }
}
