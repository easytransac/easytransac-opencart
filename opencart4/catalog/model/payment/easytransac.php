<?php
namespace Opencart\Catalog\Model\Extension\EasytransacOc4\Payment;

require_once DIR_EXTENSION . 'easytransac_oc4/system/vendor/autoload.php';

use EasyTransac\OpenCart\Flow;
use EasyTransac\OpenCart4\Platform;

/**
 * Payment options of the checkout.
 */
class Easytransac extends \Opencart\System\Engine\Model {
	public function getMethods(array $address = []): array {
		$this->load->language('extension/easytransac_oc4/payment/easytransac');

		if ($this->cart->hasSubscription()) {
			return [];
		}

		$currency = (string)($this->session->data['currency'] ?? $this->config->get('config_currency'));
		// Order total with shipping, taxes and discounts, as the payment will be requested
		$this->load->model('checkout/cart');
		$totals = [];
		$taxes = $this->cart->getTaxes();
		$grand = 0.0;
		($this->model_checkout_cart->getTotals)($totals, $taxes, $grand);
		$total = $this->currency->format($grand, $currency, 0.0, false);
		$options = (new Platform($this->registry, false))->flow()->options($currency, (float)$total);

		$option_data = [];

		foreach ($options as $code => $option) {
			if ($option['installments']) {
				$name = sprintf($this->language->get('text_installments'), $option['installments']);
			} else {
				$name = $this->language->get('text_' . $code);
			}

			$option_data[$code] = [
				'code' => Platform::CODE . '.' . $code,
				'name' => $name
			];
		}

		if (!$option_data) {
			return [];
		}

		return [
			'code'       => Platform::CODE,
			'name'       => $this->language->get('heading_title'),
			'option'     => $option_data,
			'sort_order' => $this->config->get('payment_easytransac_sort_order')
		];
	}
}
