# EasyTransac for OpenCart 4

EasyTransac payment extension for OpenCart 4. The module integrates card payments, SEPA direct debit and Pay by Bank, and also supports EasyTransac instalment payments (MultiplePayments) and recurring payments (Rebill).

**Module version:** 1.0.28

## Main features

- Card payment through the EasyTransac hosted payment page or Drop-in integration.
- Optional One Click / saved-card flow for eligible logged-in customers.
- SEPA direct debit.
- Pay by Bank for standard purchases.
- Configurable OpenCart order statuses for pending, approved, failed, cancelled and refunded payments.
- EasyTransac notification endpoint with signature verification before order or database updates.
- Transaction history stored in dedicated EasyTransac tables.
- Refund and recurring-payment cancellation actions from the OpenCart order back office.
- EasyTransac transaction, refund, message and schedule information displayed on the order page.
- Product-level EasyTransac configuration for standard and MultiplePayments products.
- Compatibility with OpenCart native subscriptions, mapped to EasyTransac Rebill when the subscription frequency is supported.
- Automatic module database upgrade and OpenCart event registration during installation/upgrade.
- English and French administration/storefront translations.

## Rebill and MultiplePayments architecture — no cron required

This module does **not** contain or require an OpenCart cron job for Rebill or MultiplePayments.

The payment schedule is executed on the **EasyTransac side**. EasyTransac sends payment notifications to OpenCart as the schedule progresses. The module's notification endpoint acts as the interpreter between EasyTransac and OpenCart: after validating the notification signature, it updates the EasyTransac transaction/schedule tables, the related order information and order history/status, and, when applicable, the native OpenCart subscription progress.

For Rebill, when a configured native subscription duration is reached, the module can request cancellation of the EasyTransac schedule using the original transaction identifier. For MultiplePayments, intermediate successful instalments keep the order in the configured pending state until the schedule is reported as completed.

Because scheduling is managed remotely by EasyTransac, **do not configure a local cron task for recurring EasyTransac payments**.

## Product modes

### Standard
Normal one-time payment. Depending on the module configuration, the customer can use Card, SEPA or Pay by Bank.

### MultiplePayments
The EasyTransac product tab in the OpenCart product form can configure instalment payments. The module supports daily or monthly spacing according to the limits enforced by the product configuration UI/code. A recurring/instalment product must be purchased alone and with quantity 1.

### Rebill / OpenCart subscription
OpenCart native subscription products are detected and mapped to EasyTransac Rebill for supported frequencies. Rebill/recurring carts are restricted to a single recurring product with quantity 1. Pay by Bank is not offered for recurring or instalment purchases.

## Notification processing

Notification route:

`index.php?route=extension/easytransac_oc4/payment/easytransac.notify`

The notification handler:

1. reads and normalizes the EasyTransac payload;
2. selects the API key associated with the payment operation;
3. validates the EasyTransac signature;
4. rejects empty, invalidly signed or unknown-order notifications;
5. records/updates the transaction and recurring schedule data;
6. records refund information when applicable;
7. updates the OpenCart order history/status;
8. updates recurring/subscription progress when applicable.

The notification URL must be publicly reachable by EasyTransac over the Internet. It must not be protected by HTTP authentication, a maintenance page, a firewall rule or another mechanism that blocks EasyTransac callbacks.

## Installation

1. Upload the module package from `Extensions > Installer` in OpenCart 4.
2. Install **EasyTransac Payment** from `Extensions > Extensions > Payments`.
3. Open the EasyTransac configuration page.
4. Enable the required payment methods and enter the corresponding EasyTransac API keys.
5. Configure the pending, approved, failed, cancelled and refunded order statuses.
6. Save the configuration.
7. Clear/refresh OpenCart extension caches/modifications if required by the installation.
8. Perform a test payment and verify that the notification URL is reachable and that the order status is updated by the callback.

## Callback routes

- Notification: `index.php?route=extension/easytransac_oc4/payment/easytransac.notify`
- Success: `index.php?route=extension/easytransac_oc4/payment/easytransac.success`
- Cancel: `index.php?route=extension/easytransac_oc4/payment/easytransac.cancel`
- Failed payment page: `index.php?route=extension/easytransac_oc4/payment/easytransac.failed`

The exact absolute callback URLs are displayed by the module configuration using the current store URL.

## Database tables

The module creates/maintains dedicated tables using the OpenCart database prefix, including tables for:

- EasyTransac transactions;
- EasyTransac customer/card references used by One Click;
- Rebill/MultiplePayments schedule state;
- transaction/order messages;
- refunds;
- product-level EasyTransac settings;
- settings backup used during module lifecycle operations.

Tables are created/upgraded automatically by the module model. Uninstall preserves module data/settings backup rather than blindly deleting payment history.

## Administration integration

The module registers OpenCart events to:

- inject the EasyTransac tab into the product form;
- save/delete product-level EasyTransac settings;
- inject EasyTransac payment/schedule information into the order page.

The order back office also exposes supported EasyTransac refund and recurring-payment cancellation actions, subject to permissions and transaction state.

## Security and logs

- Incoming EasyTransac notifications are signature-validated before they can modify an order.
- API keys are intentionally omitted from SDK diagnostic logs, including signature-error diagnostics.
- The distributed package contains an empty runtime log file; production transaction logs must not be bundled in release archives.
- Debug mode should only be enabled when needed because payment payloads can contain customer and transaction metadata.
- Protect the OpenCart administration area and restrict module modification permissions to trusted administrators.

## Important operational notes

- The module does not initiate recurring debits with a local scheduler: EasyTransac performs them and OpenCart consumes the resulting notifications.
- Do not manually replay or forge notification payloads. Signature validation is part of the payment-state integrity mechanism.
- A successful browser return is not a replacement for server-to-server notification processing. The notification remains the authoritative mechanism for asynchronous Rebill/MultiplePayments updates.
- Before production deployment, test standard payment, refund, cancellation, MultiplePayments and Rebill/subscription scenarios with the EasyTransac environment/API keys intended for the store.
