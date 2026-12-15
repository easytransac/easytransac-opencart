<?php
namespace Opencart\Admin\Controller\Extension\EasytransacOc4\Payment;

require_once DIR_EXTENSION . 'easytransac_oc4/system/vendor/autoload.php';

use EasyTransac\Commerce\Support\Money;
use EasyTransac\OpenCart\PaymentStore;
use EasyTransac\OpenCart\Settings;
use EasyTransac\OpenCart4\Platform;

/**
 * Settings, installation and order panel of EasyTransac.
 */
class Easytransac extends \Opencart\System\Engine\Controller {
	private const VERSION = '2.0.0';
	private const KEYS = ['card_key', 'sepa_key', 'pbb_key'];

	public function index(): void {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$this->document->setTitle($this->language->get('heading_title'));

		if ($this->user->hasPermission('modify', 'extension/easytransac_oc4/payment/easytransac')) {
			$this->upgrade();
		}

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(Platform::ROUTE, $token)],
		];

		$data['save'] = $this->url->link(Platform::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');

		$settings = (new Platform($this->registry, true))->settings();

		foreach (Settings::DEFAULTS as $key => $default) {
			if (in_array($key, self::KEYS, true) || $key === 'secret') {
				continue;
			}
			$data['payment_easytransac_' . $key] = $settings->get($key);
		}

		foreach (self::KEYS as $key) {
			$value = (string)$settings->get($key);
			$data['saved_' . $key] = $value !== '' ? '…' . substr($value, -4) : '';
		}

		$data['installment_counts'] = $settings->installmentCounts();
		$data['notify_url'] = HTTP_CATALOG . 'index.php?route=' . Platform::ROUTE . '.notify';
		$data['version'] = self::VERSION;

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/easytransac_oc4/payment/easytransac', $data));
	}

	public function save(): void {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$json = [];

		if (!$this->user->hasPermission('modify', Platform::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$post = $this->request->post;
		$current = (new Platform($this->registry, true))->settings();
		$values = [];

		foreach (Settings::DEFAULTS as $key => $default) {
			$values['payment_easytransac_' . $key] = $post['payment_easytransac_' . $key] ?? (is_int($default) && in_array($key, ['status', 'enable_card', 'enable_sepa', 'enable_pbb', 'apple_pay', 'google_pay', 'one_click', 'trust_proxy', 'debug'], true) ? 0 : $current->get($key));
		}

		// Keys are never sent back to the browser: an empty field keeps the saved key.
		foreach (self::KEYS as $key) {
			$value = trim((string)($post['payment_easytransac_' . $key] ?? ''));
			if ($value === '') {
				$values['payment_easytransac_' . $key] = $current->get($key);
			} elseif (!preg_match('/^[A-Za-z0-9_\-]{8,128}$/', $value)) {
				$json['error']['input-' . $key] = $this->language->get('error_key');
			}
		}

		$counts = array_intersect(array_map('intval', (array)($post['payment_easytransac_installments'] ?? [])), [2, 3, 4]);
		$values['payment_easytransac_installments'] = implode(',', $counts);

		$min = str_replace(',', '.', trim((string)$values['payment_easytransac_installments_min']));
		if (!is_numeric($min) || (float)$min < 50) {
			$json['error']['input-installments-min'] = $this->language->get('error_installments_min');
		}

		$values['payment_easytransac_account_currency'] = strtoupper(trim((string)$values['payment_easytransac_account_currency']));
		if (!preg_match('/^[A-Z]{3}$/', $values['payment_easytransac_account_currency'])) {
			$json['error']['input-account-currency'] = $this->language->get('error_currency');
		}

		$values['payment_easytransac_environment'] = $values['payment_easytransac_environment'] === 'sandbox' ? 'sandbox' : 'production';
		$values['payment_easytransac_integration'] = $values['payment_easytransac_integration'] === 'dropin' ? 'dropin' : 'redirect';
		$values['payment_easytransac_secret'] = (string)$current->get('secret') ?: bin2hex(random_bytes(16));
		$values['payment_easytransac_version'] = self::VERSION;

		if (!$json) {
			$this->load->model('setting/setting');
			$this->model_setting_setting->editSetting('payment_easytransac', $values);
			$json['success'] = $this->language->get('text_success');
		} elseif (empty($json['error']['warning'])) {
			$json['error']['warning'] = $this->language->get('error_warning');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * EasyTransac panel of the order page.
	 */
	public function order(): string {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$order_id = (int)($this->request->get['order_id'] ?? 0);
		$summary = (new Platform($this->registry, true))->flow()->summary($order_id);

		if ($summary === null) {
			return '';
		}

		$data['et'] = $summary;
		$data['order_id'] = $order_id;
		$data['action'] = $this->url->link(Platform::ROUTE . '.action', 'user_token=' . $this->session->data['user_token'] . '&order_id=' . $order_id);

		$history = $this->db->query("SELECT `comment`, `date_added` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . $order_id . "' AND `comment` LIKE 'EasyTransac%' ORDER BY `order_history_id` DESC LIMIT 30");
		$data['history'] = $history->rows;

		return $this->load->view('extension/easytransac_oc4/payment/easytransac_order', $data);
	}

	/**
	 * Refund, schedule stop or status refresh from the order panel (JSON).
	 */
	public function action(): void {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$json = [];
		$order_id = (int)($this->request->get['order_id'] ?? 0);

		if (!$this->user->hasPermission('modify', Platform::ROUTE) || !$this->user->hasPermission('modify', 'sale/order')) {
			$json['error'] = $this->language->get('error_permission');
		} elseif ($this->request->server['REQUEST_METHOD'] !== 'POST') {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$flow = (new Platform($this->registry, true))->flow();
			$error = null;

			switch ($this->request->post['easytransac_action'] ?? '') {
				case 'refund':
					$amount = str_replace(',', '.', trim((string)($this->request->post['amount'] ?? '')));
					$error = preg_match('/^\d+(\.\d{1,2})?$/', $amount) ? $flow->refund($order_id, Money::toCents($amount)) : $this->language->get('error_amount');
					break;
				case 'stop':
					$error = $flow->stopPlan($order_id);
					break;
				case 'refresh':
					$error = (new Platform($this->registry, true))->sync($order_id);
					break;
			}

			if ($error !== null) {
				$json['error'] = $error;
			} else {
				$json['success'] = $this->language->get('text_done');
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/payment')) {
			$this->upgrade();
		}
	}

	/**
	 * Schema, settings migration from 1.x and removal of the 1.x events. Idempotent: also run from the settings page.
	 */
	private function upgrade(): void {
		$this->load->model('setting/setting');
		$old = $this->model_setting_setting->getSetting('payment_easytransac');

		if (($old['payment_easytransac_version'] ?? '') === self::VERSION) {
			return;
		}

		(new PaymentStore($this->db))->migrate();

		if ($old && !isset($old['payment_easytransac_card_key'])) {
			$values = Settings::migrate($old);
		} else {
			$values = [];
			foreach (Settings::DEFAULTS as $key => $default) {
				$values['payment_easytransac_' . $key] = $old['payment_easytransac_' . $key] ?? $default;
			}
		}

		if (empty($values['payment_easytransac_secret'])) {
			$values['payment_easytransac_secret'] = bin2hex(random_bytes(16));
		}

		// Payments to check by hand get their own status, not the one of orders awaiting payment.
		if (empty($values['payment_easytransac_review_status_id']) || $values['payment_easytransac_review_status_id'] == $values['payment_easytransac_pending_status_id']) {
			$values['payment_easytransac_review_status_id'] = (new PaymentStore($this->db))->reviewStatusId();
		}

		$values['payment_easytransac_version'] = self::VERSION;
		$this->model_setting_setting->editSetting('payment_easytransac', $values);

		$this->load->model('setting/event');
		foreach (['easytransac_oc4_order_info_after', 'easytransac_oc4_product_add_after', 'easytransac_oc4_product_delete_before', 'easytransac_oc4_product_edit_after', 'easytransac_oc4_product_form_after'] as $code) {
			$this->model_setting_event->deleteEventByCode($code);
		}
	}

	public function uninstall(): void {
		// Payment tables are kept: they link orders to their transactions.
		if ($this->user->hasPermission('modify', 'extension/payment')) {
			$this->load->model('setting/setting');
			$this->model_setting_setting->deleteSetting('payment_easytransac');
		}
	}
}
