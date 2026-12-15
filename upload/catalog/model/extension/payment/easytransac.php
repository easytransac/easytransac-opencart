<?php
require_once DIR_SYSTEM . 'library/easytransac/autoload.php';

use EasyTransac\OpenCart3\Platform;

/**
 * Payment method of the checkout: the options (card, instalments, SEPA, Pay by Bank) are chosen in the confirm step.
 */
class ModelExtensionPaymentEasytransac extends Model {
	public function getMethod($address, $total) {
		$this->load->language('extension/payment/easytransac');

		if ($this->cart->hasRecurringProducts()) {
			return array();
		}

		$currency = isset($this->session->data['currency']) ? $this->session->data['currency'] : $this->config->get('config_currency');
		$amount = (float)$this->currency->format($total, $currency, '', false);

		if (!(new Platform($this->registry, false))->flow()->options($currency, $amount)) {
			return array();
		}

		return array(
			'code'       => Platform::CODE,
			'title'      => $this->language->get('text_title'),
			'terms'      => '',
			'sort_order' => $this->config->get('payment_easytransac_sort_order')
		);
	}
}
