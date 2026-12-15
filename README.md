# EasyTransac for OpenCart

Payment extensions for OpenCart 3 and OpenCart 4: card (payment page or Drop-in, Apple Pay, Google Pay, saved cards),
card in 2 to 4 instalments, SEPA direct debit and Pay by Bank. Refunds, status refresh and schedule stop from the order
page.

| Folder | Content |
|---|---|
| [`opencart4/`](opencart4) | Extension for OpenCart 4.0 and 4.1 (PHP 8.0 or later), installed as `easytransac_oc4.ocmod.zip` |
| [`opencart3/`](opencart3) | Extension for OpenCart 3.0 (PHP 7.4 or later), see its [README](opencart3/README.md) |
| [`common/`](common) | Code shared by both: settings, payment and order stores, checkout flow |

The payment logic common to all EasyTransac modules (signed notifications, order state machine, API calls) lives in
[easytransac-ecommerce-php](https://github.com/easytransac/easytransac-ecommerce-php).

## Install

Download the package of your OpenCart version from the releases, then:

1. Extensions > Installer: upload the `.ocmod.zip`.
2. Extensions > Extensions > Payments > EasyTransac: Install, then Edit.
3. Enter the API key of each EasyTransac application and copy the notification URL shown on the page into each
   application of your EasyTransac back office.

Updating from 1.x: install the new package, then open the EasyTransac settings page once. On OpenCart 3, settings are
converted; on OpenCart 4, enter the API keys again.

## Development

`composer install --no-dev` in `opencart3/` or `opencart4/` installs the libraries into the extension.

## License

GPL-3.0-or-later.
