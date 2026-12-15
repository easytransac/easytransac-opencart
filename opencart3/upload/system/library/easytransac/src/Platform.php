<?php

namespace EasyTransac\OpenCart3;

use EasyTransac\Commerce\Support\Log;
use EasyTransac\OpenCart\Backend;
use EasyTransac\OpenCart\Flow;
use EasyTransac\OpenCart\Settings;

/**
 * OpenCart 3 side of the shared logic, for the catalog and the admin.
 */
final class Platform implements Backend
{
    public const CODE = 'easytransac';
    public const ROUTE = 'extension/payment/easytransac';

    /** @var \Registry */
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
        $logger = new \Log('easytransac.log');

        return new Log(function (string $level, string $message) use ($logger) {
            $logger->write(strtoupper($level) . ' ' . $message);
        }, $this->settings()->flag('debug'));
    }

    public function order(int $orderId): ?array
    {
        $db = $this->db();
        $order = $db->query('SELECT * FROM `' . DB_PREFIX . 'order` WHERE `order_id` = ' . $orderId)->row;
        if (!$order) {
            return null;
        }
        // An order whose payment started here is still found if another method was chosen afterwards: a late payment is flagged.
        $started = (bool) $db->query('SELECT 1 FROM `' . DB_PREFIX . 'easytransac_payment` WHERE `order_id` = ' . $orderId)->num_rows;
        if ($order['payment_code'] !== self::CODE && !$started) {
            return null;
        }
        $countries = $db->query('SELECT `country_id`, `iso_code_2` FROM `' . DB_PREFIX . 'country` WHERE `country_id` IN (' . (int) $order['payment_country_id'] . ', ' . (int) $order['shipping_country_id'] . ')')->rows;
        $iso = array_column($countries, 'iso_code_2', 'country_id');
        $order['payment_iso_code_2'] = $iso[$order['payment_country_id']] ?? '';
        $order['shipping_iso_code_2'] = $iso[$order['shipping_country_id']] ?? '';

        return $order;
    }

    public function addHistory(int $orderId, int $statusId, string $comment, bool $notify = false): void
    {
        if (!$this->admin) {
            $this->registry->get('load')->model('checkout/order');
            $this->registry->get('model_checkout_order')->addOrderHistory($orderId, $statusId, $comment, $notify);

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
        $catalog = defined('EASYTRANSAC_CATALOG_URL') ? EASYTRANSAC_CATALOG_URL : (defined('HTTPS_CATALOG') ? HTTPS_CATALOG : HTTP_CATALOG);

        return Flow::requestSync($catalog, self::ROUTE . '/sync', $orderId, (string) $this->settings()->get('secret'));
    }

    public function orderKey(int $orderId): string
    {
        return Flow::orderKey($orderId, (string) $this->settings()->get('secret'));
    }
}
