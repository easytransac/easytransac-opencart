<?php
namespace Opencart\Catalog\Controller\Extension\EasytransacOc4\Payment;

require_once DIR_EXTENSION . 'easytransac_oc4/system/vendor/autoload.php';

use EasyTransac\OpenCart4\Platform;

/**
 * Checkout, customer return and notifications of EasyTransac.
 */
class Easytransac extends \Opencart\System\Engine\Controller {
	/**
	 * Confirm block of the checkout.
	 */
	public function index(): string {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$option = $this->selectedOption();
		$platform = new Platform($this->registry, false);

		$data['language'] = $this->config->get('config_language');
		$data['confirm'] = $this->url->link(Platform::ROUTE . '.confirm', 'language=' . $this->config->get('config_language'));
		$data['option'] = $option;
		$data['cards'] = [];

		if ($option === 'card' && $this->customer->isLogged()) {
			$data['cards'] = $platform->flow()->savedCards((int)$this->customer->getId());
		}

		if (str_starts_with($option, 'installments')) {
			$count = (int)substr($option, 12);
			$order = $platform->order((int)($this->session->data['order_id'] ?? 0));
			$total = $order ? round((float)$order['total'] * (float)$order['currency_value'], 2) : (float)$this->currency->format($this->cart->getTotal(), $this->session->data['currency'], 0.0, false);
			$schedule = \EasyTransac\OpenCart\Flow::schedule($total, $count);
			$data['schedule'] = sprintf($this->language->get('text_schedule'), $this->currency->format((float)$schedule['first'], $this->session->data['currency'], 1.0), $count - 1, $this->currency->format((float)$schedule['next'], $this->session->data['currency'], 1.0));
		} else {
			$data['schedule'] = '';
		}

		$installments = str_starts_with($option, 'installments');
		$data['text_info'] = $this->language->get('text_info_' . ($installments ? 'card' : $option));
		$data['title'] = $installments ? sprintf($this->language->get('text_installments'), (int)substr($option, 12)) : $this->language->get('text_' . $option);
		$logos = ['sepa' => 'sepa', 'pbb' => 'bank'];
		$data['logo'] = 'extension/easytransac_oc4/catalog/view/image/payment/easytransac/' . ($logos[$option] ?? 'card') . '.svg';

		return $this->load->view('extension/easytransac_oc4/payment/easytransac', $data);
	}

	/**
	 * Starts the payment of the order of the session (JSON).
	 */
	public function confirm(): void {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$json = [];
		$order_id = (int)($this->session->data['order_id'] ?? 0);
		$platform = new Platform($this->registry, false);
		$order = $order_id ? $platform->order($order_id) : null;

		if (!$order || !str_starts_with($order['payment_code'], Platform::CODE . '.') || (int)$order['customer_id'] !== (int)$this->customer->getId()) {
			$json['error'] = $this->language->get('error_order');
		} elseif ($this->request->server['REQUEST_METHOD'] !== 'POST') {
			$json['error'] = $this->language->get('error_order');
		} else {
			$option = substr($order['payment_code'], strlen(Platform::CODE) + 1);
			$key = $platform->orderKey($order_id);
			$urls = [
				'return' => $this->url->link(Platform::ROUTE . '.success', 'order_id=' . $order_id . '&key=' . $key, true),
				'cancel' => $this->url->link(Platform::ROUTE . '.cancel', 'order_id=' . $order_id . '&key=' . $key, true),
			];
			$card = [];
			if (!empty($this->request->post['alias'])) {
				$card = ['alias' => (string)$this->request->post['alias'], 'cvv' => (string)($this->request->post['cvv'] ?? '')];
			}

			$result = $platform->flow()->start($order, $option, $urls, (string)$this->config->get('config_language'), $card);

			if (isset($result['error'])) {
				$json['error'] = $this->language->get('error_' . $result['error']);
				if ($result['error'] === 'order') {
					// Order already confirmed: the next checkout creates a new one.
					unset($this->session->data['order_id']);
				}
			} elseif (isset($result['dropin'])) {
				$json['redirect'] = $this->url->link(Platform::ROUTE . '.dropin', 'order_id=' . $order_id . '&key=' . $key, true);
				$this->session->data['easytransac_dropin'] = $result['dropin'] + ['order_id' => $order_id];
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
	public function dropin(): void {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$order_id = $this->checkedOrderId();
		$session = $this->session->data['easytransac_dropin'] ?? null;

		if (!$order_id || !$session || (int)$session['order_id'] !== $order_id) {
			$this->response->redirect($this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language'), true));
		}

		$platform = new Platform($this->registry, false);
		$this->document->setTitle($this->language->get('heading_title'));
		$this->document->addScript($session['script']);

		$data['token'] = $session['token'];
		$data['return'] = $this->url->link(Platform::ROUTE . '.success', 'order_id=' . $order_id . '&key=' . $platform->orderKey($order_id), true);
		$data['checkout'] = $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language'), true);
		$data['script'] = 'extension/easytransac_oc4/catalog/view/javascript/dropin.js';
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->setOutput($this->load->view('extension/easytransac_oc4/payment/easytransac_dropin', $data));
	}

	/**
	 * Customer return (payment page, Drop-in, 3DS). The session cookie is not sent by a cross-site POST:
	 * this page then continues with a same-site navigation.
	 */
	public function success(): void {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		$order_id = $this->checkedOrderId();

		if (!$order_id) {
			$this->response->redirect($this->url->link('checkout/cart', 'language=' . $this->config->get('config_language'), true));
		}

		$platform = new Platform($this->registry, false);
		$status = $platform->flow()->confirm($order_id, $this->request->server['REQUEST_METHOD'] === 'POST' ? $_POST : []);
		$attempt = (int)($this->request->get['attempt'] ?? 0);

		if ($status === 'paid' || $status === 'pending') {
			$next = $this->url->link('checkout/success', 'language=' . $this->config->get('config_language'), true);
		} elseif ($status === 'failed') {
			$next = $this->url->link(Platform::ROUTE . '.failed', 'order_id=' . $order_id . '&key=' . $platform->orderKey($order_id), true);
		} elseif ($attempt < 10) {
			$next = $this->url->link(Platform::ROUTE . '.success', 'order_id=' . $order_id . '&key=' . $platform->orderKey($order_id) . '&attempt=' . ($attempt + 1), true);
		} else {
			$next = $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language'), true);
		}

		$data['next'] = $next;
		$data['delay'] = $status === 'waiting' && $attempt < 10 ? 3 : 0;
		$data['message'] = $this->language->get($status === 'waiting' ? ($attempt < 10 ? 'text_waiting' : 'text_not_confirmed') : 'text_redirect');

		$this->response->setOutput($this->load->view('extension/easytransac_oc4/payment/easytransac_redirect', $data));
	}

	/**
	 * Refused payment: back to the checkout with a message.
	 */
	public function failed(): void {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		if ($this->checkedOrderId()) {
			$this->session->data['error'] = $this->language->get('error_refused');
		}

		$this->response->redirect($this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language'), true));
	}

	/**
	 * Customer gave up on the payment page.
	 */
	public function cancel(): void {
		$this->response->redirect($this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language'), true));
	}

	/**
	 * Notifications of EasyTransac (URL of the application in the EasyTransac back office).
	 */
	public function notify(): void {
		if ($this->request->server['REQUEST_METHOD'] !== 'POST') {
			$this->response->addHeader('HTTP/1.1 405 Method Not Allowed');
			$this->response->setOutput('POST only');

			return;
		}

		// Raw values: OpenCart escapes $this->request->post, which would break the signature.
		[$code, $body] = (new Platform($this->registry, false))->flow()->notify($_POST, (string)file_get_contents('php://input'), $_SERVER);

		$texts = [200 => 'OK', 403 => 'Forbidden', 503 => 'Service Unavailable'];
		$this->response->addHeader('HTTP/1.1 ' . $code . ' ' . ($texts[$code] ?? ''));
		$this->response->addHeader('Content-Type: text/plain');
		$this->response->setOutput($body);
	}

	private function selectedOption(): string {
		$code = (string)($this->session->data['payment_method']['code'] ?? '');

		return str_starts_with($code, Platform::CODE . '.') ? substr($code, strlen(Platform::CODE) + 1) : '';
	}

	private function checkedOrderId(): int {
		$order_id = (int)($this->request->get['order_id'] ?? 0);
		$key = (string)($this->request->get['key'] ?? '');

		return $order_id > 0 && hash_equals((new Platform($this->registry, false))->orderKey($order_id), $key) ? $order_id : 0;
	}

	/**
	 * Admin request (signed with the shop secret) to re-read and apply the transaction of an order.
	 */
	public function sync(): void {
		$platform = new Platform($this->registry, false);
		$order_id = (int)($this->request->post['order_id'] ?? 0);
		$valid = $this->request->server['REQUEST_METHOD'] === 'POST' && \EasyTransac\OpenCart\Flow::validSync($order_id, (int)($this->request->post['time'] ?? 0), (string)($this->request->post['signature'] ?? ''), (string)$platform->settings()->get('secret'));

		if ($valid) {
			$platform->sync($order_id);
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($valid ? ['success' => 1] : ['error' => 'forbidden']));
	}
}
