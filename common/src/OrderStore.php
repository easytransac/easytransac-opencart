<?php

namespace EasyTransac\OpenCart;

use EasyTransac\Commerce\Notification\Event;
use EasyTransac\Commerce\Order\Decision;
use EasyTransac\Commerce\Order\OrderReference;
use EasyTransac\Commerce\Order\OrderState;
use EasyTransac\Commerce\Order\OrderStore as OrderStoreInterface;
use EasyTransac\Commerce\Order\OrderView;
use EasyTransac\Commerce\Order\PaymentRequest;
use EasyTransac\Commerce\Support\Money;

/**
 * OpenCart side of the payment core. The order reference is the OpenCart order id.
 */
final class OrderStore implements OrderStoreInterface
{
    /** @var Backend */
    private $backend;
    /** @var Settings */
    private $settings;
    /** @var PaymentStore */
    private $payments;

    public function __construct(Backend $backend, Settings $settings)
    {
        $this->backend = $backend;
        $this->settings = $settings;
        $this->payments = new PaymentStore($backend->db());
    }

    public function payments(): PaymentStore
    {
        return $this->payments;
    }

    public function find(string $reference): ?OrderView
    {
        $orderId = OrderReference::parse('', $reference);
        $order = $orderId !== null ? $this->backend->order($orderId) : null;
        if ($order === null) {
            return null;
        }
        $row = $this->payments->get($orderId);
        if ($row === null) {
            $row = $this->adopt($order);
        }

        return new OrderView($reference, $this->state($order, $row), (int) $row['expected_cents'], (string) $row['currency'], $row['tid'] ?: null, (int) $row['refunded_cents']);
    }

    public function lock(string $reference): bool
    {
        return $this->payments->lock($reference);
    }

    public function unlock(string $reference): void
    {
        $this->payments->unlock($reference);
    }

    public function wasApplied(string $reference, string $idempotencyKey): bool
    {
        return $this->payments->wasApplied((int) OrderReference::parse('', $reference), $idempotencyKey);
    }

    public function apply(OrderView $view, Decision $decision, Event $event): void
    {
        $orderId = (int) OrderReference::parse('', $view->reference);
        $order = $this->backend->order($orderId);
        $row = $this->payments->get($orderId);
        $amount = $decision->amountCents !== null ? $decision->amountCents : $event->amountCents;
        $current = (int) $order['order_status_id'];
        $label = $event->tid . ($amount !== null ? ', ' . Money::toDecimal((int) $amount) . ' ' . $view->currency : '');
        $settles = in_array($decision->action, [Decision::MARK_PAID, Decision::MARK_PENDING, Decision::REVIEW], true);

        if (!self::isOurs($order)) {
            // The customer chose another payment method after starting this payment: the money must be refunded.
            if ($settles) {
                $this->payments->update($orderId, ['tid' => $event->tid, 'status' => 'review']);
                $this->backend->addHistory($orderId, (int) $this->settings->get('review_status_id'), 'EasyTransac, to review: payment received while the order uses another payment method, refund it (' . $label . ')');
            } elseif ($decision->action !== Decision::NOTE) {
                $this->backend->addHistory($orderId, $current, 'EasyTransac: ' . $decision->action . ' for a payment the order no longer uses (' . $label . ')');
            }
            $this->payments->markApplied($orderId, $decision->idempotencyKey);

            return;
        }

        if ($settles && $decision->action !== Decision::REVIEW && (self::amountCents($order) !== (int) $row['amount_cents'] || (string) $order['currency_code'] !== (string) $row['currency'])) {
            // The order was edited (cart changed) after its payment page was created.
            $this->payments->update($orderId, ['tid' => $event->tid, 'status' => 'review']);
            $this->backend->addHistory($orderId, (int) $this->settings->get('review_status_id'), 'EasyTransac, to review: the order total changed after the payment started, '
                . Money::toDecimal((int) $row['amount_cents']) . ' ' . $row['currency'] . ' requested for ' . Money::toDecimal(self::amountCents($order)) . ' ' . $order['currency_code'] . ' (' . $label . ')');
            $this->payments->markApplied($orderId, $decision->idempotencyKey);

            return;
        }

        switch ($decision->action) {
            case Decision::MARK_PENDING:
                $this->payments->update($orderId, ['tid' => $event->tid, 'status' => 'pending', 'operation_type' => $event->keyName ?: $row['operation_type']]);
                $this->backend->addHistory($orderId, (int) $this->settings->get('pending_status_id'), 'EasyTransac: payment accepted, awaiting collection (' . $label . ')', true);
                break;

            case Decision::MARK_PAID:
                $this->payments->update($orderId, ['tid' => $event->tid, 'status' => 'paid', 'charges' => 1, 'operation_type' => $event->keyName ?: $row['operation_type']]);
                $comment = $this->isInstallments($row)
                    ? sprintf('EasyTransac: instalment 1/%d paid (%s)', $this->installmentCount($row), $label)
                    : 'EasyTransac: payment captured (' . $label . ')';
                if ($decision->revived) {
                    $comment .= '. The order was cancelled or failed before: check the stock.';
                }
                $this->backend->addHistory($orderId, (int) $this->settings->get('approved_status_id'), $comment, true);
                $this->rememberClient($order, $event);
                break;

            case Decision::MARK_FAILED:
                $this->payments->update($orderId, ['tid' => $event->tid, 'status' => 'failed']);
                // An order never confirmed stays out of the order list: the customer can pay it again.
                if ($current > 0) {
                    $this->backend->addHistory($orderId, (int) $this->settings->get('failed_status_id'), 'EasyTransac: payment failed (' . $label . ') ' . $event->message);
                }
                break;

            case Decision::REVIEW:
                $comment = 'EasyTransac, to review: ' . $decision->reason . ' (' . $label . ')';
                if (in_array($view->state, [OrderState::PAID, OrderState::REFUNDED], true)) {
                    // The row keeps the settled payment; the order is shown for review (reversal, second payment).
                    $this->backend->addHistory($orderId, (int) $this->settings->get('review_status_id'), $comment);
                } else {
                    $this->payments->update($orderId, ['tid' => $event->tid, 'status' => 'review']);
                    $this->backend->addHistory($orderId, (int) $this->settings->get('review_status_id'), $comment);
                }
                break;

            case Decision::RECORD_REFUND:
                $refunded = (int) $row['refunded_cents'] + (int) $amount;
                $this->payments->update($orderId, ['refunded_cents' => $refunded]);
                $total = $this->isInstallments($row) ? (int) $row['expected_cents'] : (int) $row['amount_cents'];
                if ($refunded >= $total) {
                    $this->payments->update($orderId, ['status' => 'refunded']);
                }
                $this->backend->addHistory($orderId, $refunded >= $total ? (int) $this->settings->get('refunded_status_id') : $current, 'EasyTransac: refund of ' . Money::toDecimal((int) $amount) . ' ' . $view->currency . ' (' . $event->tid . ')');
                break;

            case Decision::RECURRING_PAID:
                $charges = (int) $row['charges'] + 1;
                $this->payments->update($orderId, ['charges' => $charges]);
                $this->backend->addHistory($orderId, $current, sprintf('EasyTransac: instalment %d/%d paid (%s)', $charges, $this->installmentCount($row), $label));
                break;

            case Decision::RECURRING_FAILED:
                $this->backend->addHistory($orderId, $current, 'EasyTransac, to review: scheduled payment failed (' . $label . ') ' . $event->message);
                break;

            case Decision::NOTE:
                $this->backend->addHistory($orderId, $current, 'EasyTransac: ' . $decision->reason . ' (' . $label . ')');
                break;
        }

        $this->payments->markApplied($orderId, $decision->idempotencyKey);
    }

    private function state(array $order, array $row): string
    {
        switch ($row['status']) {
            case 'paid':
            case 'review':
                // Orders held for review are never revived by a later event.
                return OrderState::PAID;
            case 'refunded':
                return OrderState::REFUNDED;
            case 'pending':
                return OrderState::PENDING;
            case 'failed':
                return OrderState::FAILED;
        }
        if ((int) $order['order_status_id'] === (int) $this->settings->get('canceled_status_id')) {
            return OrderState::CANCELLED;
        }

        return OrderState::AWAITING;
    }

    /** Order paid with extension 1.x */
    private function adopt(array $order): array
    {
        $status = (int) $order['order_status_id'];
        $paid = in_array($status, array_map('intval', (array) $this->backend->setting('config_complete_status')), true)
            || in_array($status, array_map('intval', (array) $this->backend->setting('config_processing_status')), true) && $status !== (int) $this->settings->get('pending_status_id');

        return $this->payments->adopt((int) $order['order_id'], $this->amountCents($order), (string) $order['currency_code'], $status === 0 ? 'awaiting' : ($paid ? 'paid' : 'awaiting'));
    }

    /** Whether the order still uses EasyTransac as payment method */
    public static function isOurs(array $order): bool
    {
        $code = (string) ($order['payment_code'] ?? '');

        return $code === 'easytransac' || strpos($code, 'easytransac.') === 0;
    }

    /** Order total in the order currency */
    public static function amountCents(array $order): int
    {
        return Money::toCents(round((float) $order['total'] * (float) $order['currency_value'], 2));
    }

    /**
     * The customer id at EasyTransac lists saved cards: kept for registered customers after a card payment, and replaced by the
     * latest one so that an id from another environment (sandbox, then live) does not stay.
     */
    private function rememberClient(array $order, Event $event): void
    {
        $customerId = (int) $order['customer_id'];
        if ($customerId <= 0 || (string) $event->clientId === '' || $event->operationType !== PaymentRequest::CARD) {
            return;
        }
        $this->payments->saveClientId($customerId, $event->clientId);
    }

    private function isInstallments(?array $row): bool
    {
        return $row !== null && strpos((string) $row['plan'], 'installments:') === 0;
    }

    private function installmentCount(array $row): int
    {
        return (int) substr((string) $row['plan'], strlen('installments:'));
    }
}
