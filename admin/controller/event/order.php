<?php
namespace Opencart\Admin\Controller\Extension\EasytransacOc4\Event;

class Order extends \Opencart\System\Engine\Controller {
    private function getLogsDir(): string {
        return rtrim(DIR_EXTENSION, '/\\') . '/easytransac_oc4/logs/';
    }

    private function sdkBootstrap(): void {
        require_once DIR_EXTENSION . 'easytransac_oc4/system/library/easytransac/bootstrap.php';
        require_once DIR_EXTENSION . 'easytransac_oc4/system/library/easytransac/EasyTransac/autoload.php';

        $logs_dir = $this->getLogsDir();
        if (!is_dir($logs_dir)) {
            @mkdir($logs_dir, 0775, true);
        }

        \EasyTransac\Core\Logger::getInstance()->setFilePath(rtrim($logs_dir, '/\\') . DIRECTORY_SEPARATOR);
    }

    private function getCardApiKey(): string {
        $suffix = $this->config->get('payment_easytransac_test_mode') ? 'test' : 'live';
        $key = (string)$this->config->get('payment_easytransac_card_api_key_' . $suffix);

        if ($key === '' && $suffix === 'test') {
            $key = (string)$this->config->get('payment_easytransac_card_api_key_live');
        }

        return $key;
    }

    private function injectFallbackScript(string $output, string $section_html): string {
        $script = strtr(<<<'HTML'
<script>
(function() {
  const sectionHtml = __SECTION_HTML__;
  const initFlag = "__easytransacOrderBlocksInit";

  function ensureScheduleSection() {
    if (document.getElementById("easytransac-order-blocks")) {
      return;
    }

    const wrapper = document.createElement("div");
    wrapper.innerHTML = sectionHtml;

    const section = wrapper.firstElementChild;
    const history = document.getElementById("history");

    if (!section) {
      return;
    }

    if (history) {
      const historyCard = history.closest(".card");

      if (historyCard && historyCard.parentNode) {
        historyCard.parentNode.insertBefore(section, historyCard);
        return;
      }

      if (history.parentNode) {
        history.parentNode.insertBefore(section, history);
        return;
      }
    }

    const content = document.getElementById("content");

    if (content) {
      content.appendChild(section);
    }
  }

  if (window[initFlag]) {
    ensureScheduleSection();
    return;
  }

  window[initFlag] = true;

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", ensureScheduleSection);
  } else {
    ensureScheduleSection();
  }
})();
</script>
HTML, [
            '__SECTION_HTML__' => json_encode($section_html),
        ]);

        if (stripos($output, '</body>') !== false) {
            return preg_replace('~</body>~i', $script . '</body>', $output, 1) ?? ($output . $script);
        }

        return $output . $script;
    }

    private function getPeriodLabel(?string $period): string {
        return match ((string)$period) {
            'daily' => $this->language->get('text_easytransac_period_daily'),
            'weekly' => $this->language->get('text_easytransac_period_weekly'),
            'monthly' => $this->language->get('text_easytransac_period_monthly'),
            'bimonthly' => $this->language->get('text_easytransac_period_bimonthly'),
            'quarterly' => $this->language->get('text_easytransac_period_quarterly'),
            'biannual' => $this->language->get('text_easytransac_period_biannual'),
            'yearly' => $this->language->get('text_easytransac_period_yearly'),
            default => $this->language->get('text_easytransac_not_available'),
        };
    }

    private function getModeLabel(?string $mode): string {
        return match ((string)$mode) {
            'multiple' => $this->language->get('text_easytransac_mode_multiple'),
            'rebill' => $this->language->get('text_easytransac_mode_rebill'),
            default => $this->language->get('text_easytransac_mode_standard'),
        };
    }

    private function buildPlanLabel(array $schedule, array $payload): string {
        $value = isset($schedule['value']) ? (int)$schedule['value'] : 0;
        $period = (string)($schedule['period'] ?? '');

        if ($value > 0) {
            if ($period === 'daily') {
                return sprintf($this->language->get('text_easytransac_schedule_days'), $value);
            }

            if ($period === 'monthly') {
                return sprintf($this->language->get('text_easytransac_schedule_months'), $value);
            }

            return sprintf($this->language->get('text_easytransac_schedule_period'), $value, $this->getPeriodLabel($period));
        }

        if ($period !== '') {
            return $this->getPeriodLabel($period);
        }

        return $this->language->get('text_easytransac_not_available');
    }

    private function buildInstalmentLabel(array $schedule, array $payload): string {
        $count = isset($schedule['instalment_count']) ? (int)$schedule['instalment_count'] : 0;
        $repeat = isset($schedule['instalment_repeat']) ? (int)$schedule['instalment_repeat'] : 0;

        if ($count <= 0) {
            $count = isset($payload['MultiplePaymentsCount']) ? (int)$payload['MultiplePaymentsCount'] : 0;
        }

        if ($repeat <= 0) {
            $repeat = isset($payload['MultiplePaymentsRepeat']) ? (int)$payload['MultiplePaymentsRepeat'] : 0;
        }

        if ($count > 0 && $repeat > 0) {
            return $count . '/' . $repeat;
        }

        if ($repeat > 0) {
            return sprintf($this->language->get('text_easytransac_instalment_total'), $repeat);
        }

        return $this->language->get('text_easytransac_not_available');
    }

    private function buildAmountLabel(array $payload, string $currency_code): string {
        $raw_amount = $payload['Amount'] ?? $payload['amount'] ?? null;

        if ($raw_amount === null || $raw_amount === '') {
            return $this->language->get('text_easytransac_not_available');
        }

        $amount = (float)str_replace(',', '.', (string)$raw_amount);

        if (!is_finite($amount)) {
            return $this->language->get('text_easytransac_not_available');
        }

        return number_format($amount, 2, '.', ' ') . ($currency_code !== '' ? ' ' . $currency_code : '');
    }

    private function buildScheduleAmountLabel(array $schedule, array $payload, string $currency_code): string {
        $amount_value = isset($schedule['amount']) && $schedule['amount'] !== null ? (int)$schedule['amount'] : 0;

        if ($amount_value > 0) {
            return number_format($amount_value / 100, 2, '.', ' ') . ($currency_code !== '' ? ' ' . $currency_code : '');
        }

        return $this->buildAmountLabel($payload, $currency_code);
    }

    private function formatCents(int $amount, string $currency_code): string {
        return number_format($amount / 100, 2, '.', ' ') . ($currency_code !== '' ? ' ' . $currency_code : '');
    }

    private function normalizeStatusLabel(?string $status): string {
        $status = strtolower(trim((string)$status));

        return match ($status) {
            'captured', 'approved', 'paid', 'done', 'success', 'succeeded' => 'Success',
            'failed', 'failure', 'error', 'cancelled', 'canceled', 'refused', 'denied' => 'Failure',
            default => trim((string)$status) !== '' ? (string)$status : $this->language->get('text_easytransac_not_available'),
        };
    }

    private function processRefund(int $order_id, array $order_info): array {
        if (empty($this->request->post['submitEasytransacRefund'])) {
            return ['success' => '', 'error' => ''];
        }

        if (
            !$this->user->hasPermission('modify', 'sale/order')
            && !$this->user->hasPermission('modify', 'extension/easytransac_oc4/payment/easytransac')
        ) {
            return ['success' => '', 'error' => $this->language->get('error_permission')];
        }

        $transaction = $this->model_extension_easytransac_oc4_payment_easytransac->getRefundableTransactionByOrderId($order_id);

        if (!$transaction) {
            return ['success' => '', 'error' => $this->language->get('error_easytransac_refund_not_available')];
        }

        $amount_raw = str_replace(',', '.', trim((string)($this->request->post['refund_amount'] ?? '')));
        $refund_amount = is_numeric($amount_raw) ? (float)$amount_raw : 0.0;
        $refund_cents = (int)round($refund_amount * 100);
        $remaining_cents = $this->model_extension_easytransac_oc4_payment_easytransac->getRemainingRefundableCents($order_info);
        $currency = (string)($order_info['currency_code'] ?? ($transaction['currency'] ?? 'EUR'));

        if ($refund_cents <= 0) {
            return ['success' => '', 'error' => $this->language->get('error_easytransac_refund_amount_positive')];
        }

        if ($refund_cents > $remaining_cents) {
            return [
                'success' => '',
                'error' => sprintf($this->language->get('error_easytransac_refund_amount_exceeds'), $this->formatCents($remaining_cents, $currency))
            ];
        }

        $api_key = $this->getCardApiKey();

        if ($api_key === '') {
            return ['success' => '', 'error' => $this->language->get('error_easytransac_refund_api_key')];
        }

        $tid = (string)($transaction['tid'] ?? '');

        try {
            $this->sdkBootstrap();
            \EasyTransac\Core\Services::getInstance()->setDebug((bool)$this->config->get('payment_easytransac_debug'));
            \EasyTransac\Core\Services::getInstance()->provideAPIKey($api_key);

            $entity = (new \EasyTransac\Entities\Refund())
                ->setTid($tid)
                ->setAmount($refund_cents)
                ->setReason('OpenCart refund for order #' . $order_id)
                ->setLanguage(substr((string)$this->config->get('config_language'), 0, 2));

            $response = (new \EasyTransac\Requests\PaymentRefund())->execute($entity);
            $content = method_exists($response, 'getContent') ? $response->getContent() : null;
            $payload = is_object($content) && method_exists($content, 'toArray') ? $content->toArray() : [];
            $payload_json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            if (!$response || !method_exists($response, 'isSuccess') || !$response->isSuccess()) {
                $message = method_exists($response, 'getErrorMessage') ? (string)$response->getErrorMessage() : $this->language->get('error_easytransac_refund_failed');

                $this->model_extension_easytransac_oc4_payment_easytransac->insertRefund([
                    'order_id' => $order_id,
                    'tid' => $tid,
                    'amount' => $refund_cents,
                    'currency' => $currency,
                    'status' => 'failed',
                    'message' => $message,
                    'payload' => $payload_json
                ]);

                return ['success' => '', 'error' => $message !== '' ? $message : $this->language->get('error_easytransac_refund_failed')];
            }

            $message = sprintf($this->language->get('text_easytransac_refund_success_amount'), $this->formatCents($refund_cents, $currency));

            $this->model_extension_easytransac_oc4_payment_easytransac->insertRefund([
                'order_id' => $order_id,
                'tid' => $tid,
                'amount' => $refund_cents,
                'currency' => $currency,
                'status' => 'success',
                'message' => $message,
                'payload' => $payload_json
            ]);

            $this->model_extension_easytransac_oc4_payment_easytransac->addTransactionMessage([
                'order_id' => $order_id,
                'tid' => $tid,
                'message' => $message,
                'status' => 'refunded',
                'amount' => $refund_cents,
                'currency' => $currency,
                'payload' => $payload_json
            ]);

            $remaining_after = $this->model_extension_easytransac_oc4_payment_easytransac->getRemainingRefundableCents($order_info);

            if ($remaining_after <= 1) {
                $refunded_status_id = (int)$this->config->get('payment_easytransac_refunded_status_id');

                if ($refunded_status_id > 0) {
                    $this->db->query("
                        UPDATE `" . DB_PREFIX . "order`
                        SET `order_status_id` = '" . (int)$refunded_status_id . "',
                            `date_modified` = NOW()
                        WHERE `order_id` = '" . (int)$order_id . "'
                    ");

                    $this->db->query("
                        INSERT INTO `" . DB_PREFIX . "order_history`
                        SET `order_id` = '" . (int)$order_id . "',
                            `order_status_id` = '" . (int)$refunded_status_id . "',
                            `notify` = '1',
                            `comment` = '" . $this->db->escape($message) . "',
                            `date_added` = NOW()
                    ");
                }
            }

            return ['success' => $message, 'error' => ''];
        } catch (\Throwable $e) {
            $this->model_extension_easytransac_oc4_payment_easytransac->insertRefund([
                'order_id' => $order_id,
                'tid' => $tid,
                'amount' => $refund_cents,
                'currency' => $currency,
                'status' => 'failed',
                'message' => $e->getMessage(),
                'payload' => ''
            ]);

            return ['success' => '', 'error' => $e->getMessage()];
        }
    }


    public function refund(): void {
        $this->load->language('extension/easytransac_oc4/payment/easytransac');
        $this->load->model('extension/easytransac_oc4/payment/easytransac');
        $this->load->model('sale/order');

        $user_token = (string)($this->request->get['user_token'] ?? $this->session->data['user_token'] ?? '');
        $order_id = isset($this->request->post['order_id']) ? (int)$this->request->post['order_id'] : (int)($this->request->get['order_id'] ?? 0);

        if ($order_id <= 0) {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_order_missing');
            $this->response->redirect($this->url->link('sale/order', 'user_token=' . $user_token));
            return;
        }

        $order_info = $this->model_sale_order->getOrder($order_id);

        if (!$order_info) {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_order_missing');
            $this->response->redirect($this->url->link('sale/order.info', 'user_token=' . $user_token . '&order_id=' . $order_id));
            return;
        }

        if (($this->request->server['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->session->data['easytransac_refund_error'] = $this->language->get('error_easytransac_refund_failed');
            $this->response->redirect($this->url->link('sale/order.info', 'user_token=' . $user_token . '&order_id=' . $order_id));
            return;
        }

        $result = $this->processRefund($order_id, $order_info);

        if (!empty($result['success'])) {
            $this->session->data['easytransac_refund_success'] = $result['success'];
        }

        if (!empty($result['error'])) {
            $this->session->data['easytransac_refund_error'] = $result['error'];
        }

        $this->response->redirect($this->url->link('sale/order.info', 'user_token=' . $user_token . '&order_id=' . $order_id));
    }

    public function injectScheduleTab(&$route, &$data, &$output): void {
        if (!is_string($output) || $output === '' || strpos($output, 'easytransac-order-blocks') !== false) {
            return;
        }

        $order_id = isset($this->request->get['order_id']) ? (int)$this->request->get['order_id'] : 0;

        if ($order_id <= 0) {
            return;
        }

        $this->load->language('extension/easytransac_oc4/payment/easytransac');
        $this->load->model('extension/easytransac_oc4/payment/easytransac');
        $this->load->model('sale/order');

        $order_info = $this->model_sale_order->getOrder($order_id);
        $refund_result = ['success' => (string)($this->session->data['easytransac_refund_success'] ?? ''), 'error' => (string)($this->session->data['easytransac_refund_error'] ?? '')];
        $cancel_result = ['success' => (string)($this->session->data['easytransac_cancel_success'] ?? ''), 'error' => (string)($this->session->data['easytransac_cancel_error'] ?? '')];

        unset($this->session->data['easytransac_refund_success'], $this->session->data['easytransac_refund_error'], $this->session->data['easytransac_cancel_success'], $this->session->data['easytransac_cancel_error']);

        $schedules = $this->model_extension_easytransac_oc4_payment_easytransac->getSchedulesByOrderId($order_id);
        $messages = $this->model_extension_easytransac_oc4_payment_easytransac->getMessagesByOrderId($order_id);
        $currency_code = (string)($order_info['currency_code'] ?? '');
        $refundable_transaction = $this->model_extension_easytransac_oc4_payment_easytransac->getRefundableTransactionByOrderId($order_id);
        $refunds = $this->model_extension_easytransac_oc4_payment_easytransac->getRefundsByOrderId($order_id);
        $cancelable_schedule = $this->model_extension_easytransac_oc4_payment_easytransac->getCancelableScheduleByOrderId($order_id);
        $canceled_status_id = (int)$this->config->get('payment_easytransac_canceled_status_id');
        $refunded_status_id = (int)$this->config->get('payment_easytransac_refunded_status_id');
        $order_status_id = (int)($order_info['order_status_id'] ?? 0);

        if ($canceled_status_id > 0 && $order_status_id === $canceled_status_id) {
            $cancelable_schedule = [];
        }

        if ($refunded_status_id > 0 && $order_status_id === $refunded_status_id) {
            $refundable_transaction = [];
        }

        if (!$schedules && !$messages && !$refundable_transaction && !$refunds && !$cancelable_schedule) {
            return;
        }

        $schedule_rows = [];
        $message_rows = [];
        $refund_rows = [];

        foreach ($schedules as $schedule) {
            $payload = [];

            if (!empty($schedule['payload'])) {
                $decoded = json_decode((string)$schedule['payload'], true);

                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            }

            $schedule_rows[] = [
                'date_added' => $schedule['date_added'] ?? '',
                'tid' => $schedule['tid'] ?? '',
                'original_tid' => $schedule['original_tid'] ?? '',
                'mode' => $this->getModeLabel($schedule['mode'] ?? ''),
                'plan' => $this->buildPlanLabel($schedule, $payload),
                'instalment' => $this->buildInstalmentLabel($schedule, $payload),
                'status' => $schedule['status'] ?? '',
                'status_element' => $schedule['status_element'] ?? '',
                'amount' => $this->buildScheduleAmountLabel($schedule, $payload, $currency_code),
            ];
        }

        foreach ($messages as $message) {
            $amount_label = $this->language->get('text_easytransac_not_available');
            $amount_value = isset($message['amount']) && $message['amount'] !== null ? (int)$message['amount'] : null;
            $message_currency = (string)($message['currency'] ?? $currency_code);

            if ($amount_value !== null && $amount_value > 0) {
                $amount_label = number_format($amount_value / 100, 2, '.', ' ') . ($message_currency !== '' ? ' ' . $message_currency : '');
            }

            $message_rows[] = [
                'date_added' => $message['date_added'] ?? '',
                'message' => $message['message'] ?? '',
                'status' => $this->normalizeStatusLabel($message['status'] ?? ''),
                'amount' => $amount_label,
                'tid' => $message['tid'] ?? '',
            ];
        }

        foreach ($refunds as $refund) {
            $amount_value = isset($refund['amount']) ? (int)$refund['amount'] : 0;

            $refund_rows[] = [
                'date_added' => $refund['date_added'] ?? '',
                'tid' => $refund['tid'] ?? '',
                'amount' => $this->formatCents($amount_value, (string)($refund['currency'] ?? $currency_code)),
                'status' => $this->normalizeStatusLabel($refund['status'] ?? ''),
                'message' => $refund['message'] ?? '',
            ];
        }

        $order_total_cents = (int)round(((float)($order_info['total'] ?? 0)) * 100);
        $total_refunded_cents = $this->model_extension_easytransac_oc4_payment_easytransac->getTotalRefundedCentsByOrderId($order_id);
        $remaining_refundable_cents = $this->model_extension_easytransac_oc4_payment_easytransac->getRemainingRefundableCents($order_info);
        $refund_available = (bool)$refundable_transaction && $remaining_refundable_cents > 0;
        $show_refund_section = (bool)$refundable_transaction || (bool)$refunds || $refund_result['success'] !== '' || $refund_result['error'] !== '';
        $refund_unavailable_message = '';

        if (!$refundable_transaction && $refunds) {
            $refund_unavailable_message = $this->language->get('text_easytransac_refund_no_remaining_transaction');
        } elseif (!$refundable_transaction) {
            $refund_unavailable_message = $this->language->get('text_easytransac_refund_not_available');
        } elseif ($remaining_refundable_cents <= 0) {
            $refund_unavailable_message = $this->language->get('text_easytransac_refund_fully_refunded');
        }

        $user_token = (string)($this->request->get['user_token'] ?? $this->session->data['user_token'] ?? '');
        $order_info_url = $this->url->link('sale/order.info', 'user_token=' . $user_token . '&order_id=' . $order_id);
        $refund_action_url = $this->url->link('extension/easytransac_oc4/payment/easytransac', 'user_token=' . $user_token . '&order_id=' . $order_id);
        $cancel_action_url = $this->url->link('extension/easytransac_oc4/payment/easytransac', 'user_token=' . $user_token . '&order_id=' . $order_id);

        $view_data = [
            'heading_schedule_title' => $this->language->get('text_easytransac_schedule_title'),
            'heading_activity_title' => $this->language->get('text_easytransac_transactions_title'),
            'heading_refund_title' => $this->language->get('text_easytransac_refund_title'),
            'heading_cancel_title' => $this->language->get('text_easytransac_cancel_title'),
            'text_cancel_notice' => $this->language->get('text_easytransac_cancel_notice'),
            'text_activity_badge' => $this->language->get('text_easytransac_order_activity'),
            'text_schedule_empty' => $this->language->get('text_easytransac_schedule_empty'),
            'text_messages_empty' => $this->language->get('text_easytransac_transactions_empty'),
            'text_refund_empty' => $this->language->get('text_easytransac_refund_empty'),
            'text_refund_notice' => $this->language->get('text_easytransac_refund_notice'),
            'text_refund_total_paid' => $this->language->get('text_easytransac_refund_total_paid'),
            'text_refund_total_refunded' => $this->language->get('text_easytransac_refund_total_refunded'),
            'text_refund_remaining' => $this->language->get('text_easytransac_refund_remaining'),
            'text_refund_amount' => $this->language->get('entry_easytransac_refund_amount'),
            'text_refund_unavailable' => $refund_unavailable_message,
            'refund_success_message' => $refund_result['success'] ?? '',
            'refund_error_message' => $refund_result['error'] ?? '',
            'cancel_success_message' => $cancel_result['success'] ?? '',
            'cancel_error_message' => $cancel_result['error'] ?? '',
            'button_refund' => $this->language->get('button_easytransac_refund'),
            'button_refund_confirm' => $this->language->get('text_easytransac_refund_confirm'),
            'button_cancel' => $this->language->get('button_easytransac_cancel'),
            'button_cancel_confirm' => $this->language->get('text_easytransac_cancel_confirm'),
            'column_date' => $this->language->get('column_easytransac_date'),
            'column_tid' => $this->language->get('column_easytransac_tid'),
            'column_original_tid' => $this->language->get('column_easytransac_original_tid'),
            'column_mode' => $this->language->get('column_easytransac_mode'),
            'column_plan' => $this->language->get('column_easytransac_plan'),
            'column_instalment' => $this->language->get('column_easytransac_instalment'),
            'column_status' => $this->language->get('column_easytransac_status'),
            'column_status_element' => $this->language->get('column_easytransac_status_element'),
            'column_amount' => $this->language->get('column_easytransac_amount'),
            'column_message' => $this->language->get('column_easytransac_message'),
            'refund_action' => $refund_action_url,
            'cancel_action' => $cancel_action_url,
            'user_token' => $user_token,
            'order_id' => $order_id,
            'show_refund_section' => $show_refund_section,
            'refund_available' => $refund_available,
            'cancel_available' => (bool)$cancelable_schedule,
            'cancel_tid' => $cancelable_schedule['tid'] ?? '',
            'cancel_mode' => $this->getModeLabel($cancelable_schedule['mode'] ?? ''),
            'refund_tid' => $refundable_transaction['tid'] ?? '',
            'refund_total_paid' => $this->formatCents($order_total_cents, $currency_code),
            'refund_total_refunded' => $this->formatCents($total_refunded_cents, $currency_code),
            'refund_remaining' => $this->formatCents($remaining_refundable_cents, $currency_code),
            'refund_remaining_raw' => number_format($remaining_refundable_cents / 100, 2, '.', ''),
            'refunds' => $refund_rows,
            'schedules' => $schedule_rows,
            'messages' => $message_rows,
        ];

        $section_html = $this->load->view('extension/easytransac_oc4/sale/easytransac_order_blocks', $view_data);

        if (preg_match('~(<div[^>]*id="history"[^>]*>)~i', $output)) {
            $output = preg_replace('~(<div[^>]*id="history"[^>]*>)~i', $section_html . '$1', $output, 1) ?? $output;
        } elseif (stripos($output, '</form>') !== false) {
            $output = preg_replace('~</form>~i', $section_html . '</form>', $output, 1) ?? $output;
        }

        $output = $this->injectFallbackScript($output, $section_html);
    }
}
