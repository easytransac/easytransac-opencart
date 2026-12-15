<?php
require_once DIR_SYSTEM . 'library/easytransac/autoload.php';

use EasyTransac\OpenCart\Flow;
use EasyTransac\OpenCart3\Platform;

/**
 * Checkout, customer return and notifications of EasyTransac.
 */
class ControllerExtensionPaymentEasytransac extends Controller {
	/**
	 * Confirm block of the checkout: choice of the payment option.
	 */
	public function index() {
		$this->load->language('extension/payment/easytransac');

		$platform = new Platform($this->registry, false);
		$this->load->model('checkout/order');
		$order = $this->model_checkout_order->getOrder($this->session->data['order_id']);
		$total = round((float)$order['total'] * (float)$order['currency_value'], 2);

		$data['options'] = array();

		foreach ($platform->flow()->options($order['currency_code'], $total) as $code => $option) {
			$logos = array('sepa' => 'sepa', 'pbb' => 'bank');
			$item = array('logo' => 'catalog/view/theme/default/image/payment/easytransac/' . (isset($logos[$code]) ? $logos[$code] : 'card') . '.svg', 'code' => $code, 'name' => $option['installments'] ? sprintf($this->language->get('text_installments'), $option['installments']) : $this->language->get('text_' . $code), 'info' => '');

			if ($option['installments']) {
				$schedule = Flow::schedule($total, $option['installments']);
				$item['info'] = sprintf($this->language->get('text_schedule'), $this->currency->format((float)$schedule['first'], $order['currency_code'], 1.0), $option['installments'] - 1, $this->currency->format((float)$schedule['next'], $order['currency_code'], 1.0));
			} else {
				$item['info'] = $this->language->get('text_info_' . $code);
			}

			$data['options'][] = $item;
		}

		$data['cards'] = $this->customer->isLogged() ? $platform->flow()->savedCards((int)$this->customer->getId()) : array();
		$data['confirm'] = $this->link(Platform::ROUTE . '/confirm', '');

		return $this->load->view('extension/payment/easytransac', $data);
	}

	/**
	 * Starts the payment of the order of the session (JSON).
	 */
	public function confirm() {
		$this->load->language('extension/payment/easytransac');

		$json = array();
		$order_id = isset($this->session->data['order_id']) ? (int)$this->session->data['order_id'] : 0;
		$platform = new Platform($this->registry, false);
		$order = $order_id ? $platform->order($order_id) : null;

		if (!$order || $order['payment_code'] !== Platform::CODE || (int)$order['customer_id'] !== (int)$this->customer->getId() || $this->request->server['REQUEST_METHOD'] !== 'POST') {
			$json['error'] = $this->language->get('error_order');
		} else {
			$key = $platform->orderKey($order_id);
			$urls = array(
				'return' => $this->link(Platform::ROUTE . '/success', 'order_id=' . $order_id . '&key=' . $key),
				'cancel' => $this->link(Platform::ROUTE . '/cancel', 'order_id=' . $order_id . '&key=' . $key),
			);
			$option = isset($this->request->post['option']) ? (string)$this->request->post['option'] : '';
			$card = array();

			if ($option === 'card' && !empty($this->request->post['alias'])) {
				$card = array('alias' => (string)$this->request->post['alias'], 'cvv' => isset($this->request->post['cvv']) ? (string)$this->request->post['cvv'] : '');
			}

			$result = $platform->flow()->start($order, $option, $urls, (string)$this->config->get('config_language'), $card);

			if (isset($result['error'])) {
				$json['error'] = $this->language->get('error_' . $result['error']);
				if ($result['error'] === 'order') {
					unset($this->session->data['order_id']);
				}
			} elseif (isset($result['dropin'])) {
				$this->session->data['easytransac_dropin'] = $result['dropin'] + array('order_id' => $order_id);
				$json['redirect'] = $this->link(Platform::ROUTE . '/dropin', 'order_id=' . $order_id . '&key=' . $key);
			} else {
				$json['redirect'] = $result['redirect'];
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Drop-in page.
	 */
	public function dropin() {
		$this->load->language('extension/payment/easytransac');

		$order_id = $this->checkedOrderId();
		$session = isset($this->session->data['easytransac_dropin']) ? $this->session->data['easytransac_dropin'] : null;

		if (!$order_id || !$session || (int)$session['order_id'] !== $order_id) {
			$this->response->redirect($this->url->link('checkout/checkout', '', true));
		}

		$platform = new Platform($this->registry, false);
		$this->document->setTitle($this->language->get('heading_title'));
		$this->document->addScript($session['script']);

		$data['token'] = $session['token'];
		$data['return'] = $this->link(Platform::ROUTE . '/success', 'order_id=' . $order_id . '&key=' . $platform->orderKey($order_id));
		$data['checkout'] = $this->url->link('checkout/checkout', '', true);
		$data['script'] = 'catalog/view/javascript/easytransac/dropin.js';
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('extension/payment/easytransac_dropin', $data));
	}

	/**
	 * Customer return (payment page, Drop-in, 3DS). The session cookie is not sent by a cross-site POST:
	 * this page then continues with a same-site navigation.
	 */
	public function success() {
		$this->load->language('extension/payment/easytransac');

		$order_id = $this->checkedOrderId();

		if (!$order_id) {
			$this->response->redirect($this->url->link('checkout/cart', '', true));
		}

		$platform = new Platform($this->registry, false);
		$status = $platform->flow()->confirm($order_id, $this->request->server['REQUEST_METHOD'] === 'POST' ? $_POST : array());
		$attempt = isset($this->request->get['attempt']) ? (int)$this->request->get['attempt'] : 0;
		$key = $platform->orderKey($order_id);

		if ($status === 'paid' || $status === 'pending') {
			$next = $this->url->link('checkout/success', '', true);
		} elseif ($status === 'failed') {
			$next = $this->link(Platform::ROUTE . '/failed', 'order_id=' . $order_id . '&key=' . $key);
		} elseif ($attempt < 10) {
			$next = $this->link(Platform::ROUTE . '/success', 'order_id=' . $order_id . '&key=' . $key . '&attempt=' . ($attempt + 1));
		} else {
			$next = $this->url->link('checkout/checkout', '', true);
		}

		$data['heading_title'] = $this->language->get('heading_title');
		$data['next'] = $next;
		$data['delay'] = $status === 'waiting' && $attempt < 10 ? 3 : 0;
		$data['message'] = $this->language->get($status === 'waiting' ? ($attempt < 10 ? 'text_waiting' : 'text_not_confirmed') : 'text_redirect');
		$data['text_continue'] = $this->language->get('text_continue');

		$this->response->setOutput($this->load->view('extension/payment/easytransac_redirect', $data));
	}

	public function failed() {
		$this->load->language('extension/payment/easytransac');

		if ($this->checkedOrderId()) {
			$this->session->data['error'] = $this->language->get('error_refused');
		}

		$this->response->redirect($this->url->link('checkout/checkout', '', true));
	}

	public function cancel() {
		$this->response->redirect($this->url->link('checkout/checkout', '', true));
	}

	/**
	 * Notifications of EasyTransac (URL of the application in the EasyTransac back office).
	 */
	public function notify() {
		if ($this->request->server['REQUEST_METHOD'] !== 'POST') {
			$this->response->addHeader('HTTP/1.1 405 Method Not Allowed');
			$this->response->setOutput('POST only');

			return;
		}

		// Raw values: OpenCart escapes $this->request->post, which would break the signature.
		list($code, $body) = (new Platform($this->registry, false))->flow()->notify($_POST, (string)file_get_contents('php://input'), $_SERVER);

		$texts = array(200 => 'OK', 403 => 'Forbidden', 503 => 'Service Unavailable');
		$this->response->addHeader('HTTP/1.1 ' . $code . ' ' . (isset($texts[$code]) ? $texts[$code] : ''));
		$this->response->addHeader('Content-Type: text/plain');
		$this->response->setOutput($body);
	}

	private function checkedOrderId() {
		$order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;
		$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';

		return $order_id > 0 && hash_equals((new Platform($this->registry, false))->orderKey($order_id), $key) ? $order_id : 0;
	}

	/**
	 * Admin request (signed with the shop secret) to re-read and apply the transaction of an order.
	 */
	public function sync() {
		$platform = new Platform($this->registry, false);
		$order_id = isset($this->request->post['order_id']) ? (int)$this->request->post['order_id'] : 0;
		$valid = $this->request->server['REQUEST_METHOD'] === 'POST' && \EasyTransac\OpenCart\Flow::validSync($order_id, isset($this->request->post['time']) ? (int)$this->request->post['time'] : 0, isset($this->request->post['signature']) ? (string)$this->request->post['signature'] : '', (string)$platform->settings()->get('secret'));

		if ($valid) {
			$platform->sync($order_id);
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($valid ? array('success' => 1) : array('error' => 'forbidden')));
	}

	/**
	 * OpenCart 3 links are HTML-escaped: URLs sent to EasyTransac or used in scripts need the raw form.
	 */
	private function link($route, $args = '') {
		return str_replace('&amp;', '&', $this->url->link($route, $args, true));
	}
}
