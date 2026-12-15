<?php
require_once DIR_SYSTEM . 'library/easytransac/autoload.php';

use EasyTransac\Commerce\Support\Money;
use EasyTransac\OpenCart\PaymentStore;
use EasyTransac\OpenCart\Settings;
use EasyTransac\OpenCart3\Platform;

/**
 * Settings, installation and order panel of EasyTransac.
 */
class ControllerExtensionPaymentEasytransac extends Controller {
	const VERSION = '2.0.0';

	private $keys = array('card_key', 'sepa_key', 'pbb_key');
	private $flags = array('status', 'enable_card', 'enable_sepa', 'enable_pbb', 'apple_pay', 'google_pay', 'one_click', 'trust_proxy', 'debug');
	private $error = array();

	public function index() {
		$this->load->language('extension/payment/easytransac');
		$this->document->setTitle($this->language->get('heading_title'));
		$this->load->model('setting/setting');

		if ($this->user->hasPermission('modify', Platform::ROUTE)) {
			$this->upgrade();
		}

		if ($this->request->server['REQUEST_METHOD'] == 'POST' && $this->validate()) {
			$this->model_setting_setting->editSetting('payment_easytransac', $this->values());
			$this->session->data['success'] = $this->language->get('text_success');
			$this->response->redirect($this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment', true));
		}

		$token = 'user_token=' . $this->session->data['user_token'];
		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)),
			array('text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment', true)),
			array('text' => $this->language->get('heading_title'), 'href' => $this->link(Platform::ROUTE, $token)),
		);
		$data['action'] = $this->link(Platform::ROUTE, $token);
		$data['cancel'] = $this->url->link('marketplace/extension', $token . '&type=payment', true);
		$data['error'] = $this->error;

		$settings = (new Platform($this->registry, true))->settings();

		foreach (Settings::DEFAULTS as $key => $default) {
			if (!in_array($key, $this->keys) && $key !== 'secret') {
				$data['payment_easytransac_' . $key] = isset($this->request->post['payment_easytransac_' . $key]) ? $this->request->post['payment_easytransac_' . $key] : $settings->get($key);
			}
		}

		foreach ($this->keys as $key) {
			$value = (string)$settings->get($key);
			$data['saved_' . $key] = $value !== '' ? '…' . substr($value, -4) : '';
		}

		$data['installment_counts'] = $settings->installmentCounts();
		$data['notify_url'] = HTTPS_CATALOG . 'index.php?route=' . Platform::ROUTE . '/notify';
		$data['version'] = self::VERSION;

		$this->load->model('localisation/order_status');
		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/payment/easytransac', $data));
	}

	private function validate() {
		if (!$this->user->hasPermission('modify', Platform::ROUTE)) {
			$this->error['warning'] = $this->language->get('error_permission');
		}

		foreach ($this->keys as $key) {
			$value = trim(isset($this->request->post['payment_easytransac_' . $key]) ? (string)$this->request->post['payment_easytransac_' . $key] : '');
			if ($value !== '' && !preg_match('/^[A-Za-z0-9_\-]{8,128}$/', $value)) {
				$this->error[$key] = $this->language->get('error_key');
			}
		}

		$min = str_replace(',', '.', trim(isset($this->request->post['payment_easytransac_installments_min']) ? (string)$this->request->post['payment_easytransac_installments_min'] : ''));
		if (!is_numeric($min) || (float)$min < 50) {
			$this->error['installments_min'] = $this->language->get('error_installments_min');
		}

		$currency = strtoupper(trim(isset($this->request->post['payment_easytransac_account_currency']) ? (string)$this->request->post['payment_easytransac_account_currency'] : ''));
		if (!preg_match('/^[A-Z]{3}$/', $currency)) {
			$this->error['account_currency'] = $this->language->get('error_currency');
		}

		if ($this->error && empty($this->error['warning'])) {
			$this->error['warning'] = $this->language->get('error_warning');
		}

		return !$this->error;
	}

	private function values() {
		$post = $this->request->post;
		$current = (new Platform($this->registry, true))->settings();
		$values = array();

		foreach (Settings::DEFAULTS as $key => $default) {
			$name = 'payment_easytransac_' . $key;
			if (in_array($key, $this->flags)) {
				$values[$name] = empty($post[$name]) ? 0 : 1;
			} else {
				$values[$name] = isset($post[$name]) ? $post[$name] : $current->get($key);
			}
		}

		// Keys are never sent back to the browser: an empty field keeps the saved key.
		foreach ($this->keys as $key) {
			$value = trim(isset($post['payment_easytransac_' . $key]) ? (string)$post['payment_easytransac_' . $key] : '');
			$values['payment_easytransac_' . $key] = $value !== '' ? $value : $current->get($key);
		}

		$counts = array_intersect(array_map('intval', isset($post['payment_easytransac_installments']) ? (array)$post['payment_easytransac_installments'] : array()), array(2, 3, 4));
		$values['payment_easytransac_installments'] = implode(',', $counts);
		$values['payment_easytransac_account_currency'] = strtoupper(trim((string)$values['payment_easytransac_account_currency']));
		$values['payment_easytransac_environment'] = $values['payment_easytransac_environment'] === 'sandbox' ? 'sandbox' : 'production';
		$values['payment_easytransac_integration'] = $values['payment_easytransac_integration'] === 'dropin' ? 'dropin' : 'redirect';
		$values['payment_easytransac_secret'] = (string)$current->get('secret') ?: bin2hex(random_bytes(16));
		$values['payment_easytransac_version'] = self::VERSION;

		return $values;
	}

	/**
	 * EasyTransac panel of the order page.
	 */
	public function order() {
		$this->load->language('extension/payment/easytransac');

		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$summary = (new Platform($this->registry, true))->flow()->summary($order_id);

		if ($summary === null) {
			return '';
		}

		$data['et'] = $summary;
		$data['action'] = $this->link(Platform::ROUTE . '/action', 'user_token=' . $this->session->data['user_token'] . '&order_id=' . $order_id);
		$data['history'] = $this->db->query("SELECT `comment`, `date_added` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . $order_id . "' AND `comment` LIKE 'EasyTransac%' ORDER BY `order_history_id` DESC LIMIT 30")->rows;

		return $this->load->view('extension/payment/easytransac_order', $data);
	}

	/**
	 * Refund, schedule stop or status refresh from the order panel (JSON).
	 */
	public function action() {
		$this->load->language('extension/payment/easytransac');

		$json = array();
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;

		if (!$this->user->hasPermission('modify', Platform::ROUTE) || !$this->user->hasPermission('modify', 'sale/order') || $this->request->server['REQUEST_METHOD'] !== 'POST') {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$flow = (new Platform($this->registry, true))->flow();
			$error = null;
			$action = isset($this->request->post['easytransac_action']) ? $this->request->post['easytransac_action'] : '';

			if ($action === 'refund') {
				$amount = str_replace(',', '.', trim(isset($this->request->post['amount']) ? (string)$this->request->post['amount'] : ''));
				$error = preg_match('/^\d+(\.\d{1,2})?$/', $amount) ? $flow->refund($order_id, Money::toCents($amount)) : $this->language->get('error_amount');
			} elseif ($action === 'stop') {
				$error = $flow->stopPlan($order_id);
			} elseif ($action === 'refresh') {
				$error = (new Platform($this->registry, true))->sync($order_id);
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

	public function install() {
		if ($this->user->hasPermission('modify', 'extension/extension/payment')) {
			$this->upgrade();
		}
	}

	/**
	 * Schema, settings migration from 1.x and removal of the 1.x files. Idempotent: also run from the settings page,
	 * since uploading a new version over an installed one does not call install().
	 */
	private function upgrade() {
		$this->load->model('setting/setting');
		$old = $this->model_setting_setting->getSetting('payment_easytransac');

		if (isset($old['payment_easytransac_version']) && $old['payment_easytransac_version'] === self::VERSION) {
			return;
		}

		(new PaymentStore($this->db))->migrate();

		if ($old && !isset($old['payment_easytransac_card_key'])) {
			$values = Settings::migrate($old);
		} else {
			$values = array();
			foreach (Settings::DEFAULTS as $key => $default) {
				$values['payment_easytransac_' . $key] = isset($old['payment_easytransac_' . $key]) ? $old['payment_easytransac_' . $key] : $default;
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
		foreach (array('easytransac_oc3_order_info_after', 'easytransac_oc3_product_add_after', 'easytransac_oc3_product_delete_before', 'easytransac_oc3_product_edit_after', 'easytransac_oc3_product_form_after') as $code) {
			$this->model_setting_event->deleteEventByCode($code);
		}

		$catalog = DIR_CATALOG;
		$files = array(
			DIR_APPLICATION . 'controller/extension/event/easytransac_order.php',
			DIR_APPLICATION . 'controller/extension/event/easytransac_product.php',
			DIR_APPLICATION . 'model/extension/payment/easytransac.php',
			DIR_APPLICATION . 'model/extension/payment/easytransac_product.php',
			DIR_APPLICATION . 'language/en-gb/extension/payment/easytransac_product.php',
			DIR_APPLICATION . 'language/fr-fr/extension/payment/easytransac_product.php',
			DIR_APPLICATION . 'view/template/extension/payment/easytransac_order_blocks.twig',
			DIR_APPLICATION . 'view/template/extension/payment/easytransac_product_tab.twig',
			DIR_APPLICATION . 'view/template/extension/payment/easytransac_schedule.twig',
			$catalog . 'view/theme/default/template/extension/payment/easytransac_failed.twig',
			$catalog . 'view/theme/default/template/extension/payment/easytransac_success.twig',
			$catalog . 'view/theme/default/image/payment/easytransac/cb.svg',
			$catalog . 'view/theme/default/image/payment/easytransac/paybybank.svg',
		);
		foreach ($files as $file) {
			if (is_file($file)) {
				@unlink($file);
			}
		}
		$this->removeTree(DIR_SYSTEM . 'library/easytransac/EasyTransac');
	}

	private function removeTree($dir) {
		if (!is_dir($dir) || is_link($dir)) {
			return;
		}
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
			$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($dir);
	}

	public function uninstall() {
		if (!$this->user->hasPermission('modify', 'extension/extension/payment')) {
			return;
		}
		// Payment tables are kept: they link orders to their transactions.
		$this->load->model('setting/setting');
		$this->model_setting_setting->deleteSetting('payment_easytransac');
	}

	/**
	 * OpenCart 3 links are HTML-escaped: URLs sent to EasyTransac or used in scripts need the raw form.
	 */
	private function link($route, $args = '') {
		return str_replace('&amp;', '&', $this->url->link($route, $args, true));
	}
}
