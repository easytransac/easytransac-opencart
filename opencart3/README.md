# EasyTransac for OpenCart 3

Version 2.0.0. OpenCart 3.0.x, PHP 7.4 to 8.x.

Card (payment page or Drop-in, Apple Pay, Google Pay, saved cards), card in 2 to 4 instalments, SEPA direct debit, Pay by Bank. Refunds, status refresh and schedule stop from the order page.

## Install

1. Upload the content of `upload/` to the OpenCart root, or install the `.ocmod.zip` from Extensions > Installer.
2. Extensions > Extensions > Payments > EasyTransac > Install, then Edit.
3. Enter the API key of each EasyTransac application and copy the notification URL shown on the page into each application of your EasyTransac back office.

Updating from 1.x: upload the new files, then open the EasyTransac settings page once; settings are converted and the 1.x files are removed.

## Development

`composer install --no-dev` installs the shared libraries into `upload/system/library/easytransac/vendor`.
