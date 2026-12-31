# Crypto payments for Shopware 6 (StegoPay) — beta

Buyers pay in crypto on a hosted checkout. The money goes straight to your own wallets: your StegoPay signer holds the
keys. Payments are marked paid only from signed webhooks, after the payment is read back through the API with your key.

For Shopware 6.7. **Beta: not yet run inside a real Shopware shop.** Shopware 6.7.17.1 needs PHP 8.2–8.5 and the
test machine has PHP 8.6, so its installer refused to run (see *Tests*). The plugin's code has been run against
Shopware 6.7.17.1's own classes and against the live StegoPay test API; the first real shop install should be a test.

## Install
1. Copy the `StegoPayPayments` folder to `custom/plugins/` (or zip it and upload it under **Extensions > My
   extensions > Upload extension**).
2. `bin/console plugin:refresh && bin/console plugin:install --activate StegoPayPayments && bin/console cache:clear`
   (or install and activate it in the admin).
3. **Extensions > My extensions > StegoPay crypto payments > Configure**: paste your API keys. In the StegoPay
   dashboard set the webhook URL to `https://<your shop>/api/stegopay/webhook` and paste its signing secret. Test and
   live can share that URL.
4. **Settings > Payment methods**: check **Cryptocurrency** is active, then add it to your sales channels
   (**Sales Channels > <channel> > Payment methods**).
5. Turn **Test mode** on, place a test order, check its payment status turns *Paid*, then turn Test mode off.

Buyers see the payment method as **Cryptocurrency** (rename it under *Settings > Payment methods*). Nothing they see
at your shop names StegoPay: the only thing the plugin adds to shop URLs is `crypto_checkout=cancelled` on the
"go back" link.

**Raise the payment return time.** Shopware lets a buyer come back from an external checkout for 30 minutes by
default (`core.cart.paymentFinalizeTransactionTime`, *Settings > Shopping cart*). Crypto payments can take longer
(30-minute price window plus network confirmations); set it to 120 minutes. A buyer who comes back later still pays
fine (the webhook marks the order paid) but sees Shopware's payment error page instead of the thank-you page.

## Settings
| Setting | Default | |
|---|---|---|
| Test mode | off | uses the test keys; no real coins |
| Mark payments made after the 30-minute price window as paid | on | off: such orders get the *check needed* tag instead |

One set of keys for the whole shop (webhooks can't tell the sales channel before the payment is read).

## What happens when
Placing the order sends the buyer to the checkout; the payment status stays *Open*. The plugin pays one order
transaction: if the buyer switches payment method, Shopware makes a new one.

| StegoPay says | Order |
|---|---|
| payment seen, confirming | note |
| paid | payment status **Paid** (Shopware's state machine: flows and mails as usual), payment id on the transaction (`customFields.stegopay_payment_id`), note in the state history |
| paid after the 30-minute price window | Paid, or *check needed* if the setting is off |
| paid, but the order total changed since | *check needed*, with the difference |
| paid when the order is already paid (another transaction, or a second checkout) | note to refund the extra one; nothing changes |
| paid when the transaction was cancelled (buyer went back) or refunded | *check needed*: refund it, or keep it and fulfil |
| ended short | *check needed*: ask for the rest or refund |
| expired, nothing paid | note |

*Check needed* means the order gets the tag **Crypto payment: check needed** (filter the order list by it). Notes go
to the order's **Crypto payment notes** field (order > *Details* > custom fields) and problems also to Shopware's log
(`var/log`). Each payment is applied once, however often its webhook repeats.

Going back from the checkout without paying cancels the transaction and shows Shopware's "change payment method"
page. Choosing Cryptocurrency again reopens the same checkout while it is open. If coins are already confirming, going
back cancels nothing.

## Currencies
Payments are priced in US dollars. Other order currencies are converted with the European Central Bank's daily rate
from frankfurter.dev, cached for an hour. The order keeps its own currency and total.

## Refunds
Not automatic: send them from your own wallet, then set the payment status to *Refunded*.

## Uninstalling
Keeping data: everything stays. Removing data: the plugin's tables and the custom field set go; the payment method
(switched off), the tag and the notes already on orders stay.

## Tests
`php tests/run.php`: the shared logic against a fake store and API, and the Shopware adapter against stand-ins for
DBAL (in-memory SQLite holding the columns of Shopware's tables it reads, and the plugin's own tables), the state
machine, repositories, system config and logger (46 tests).

With `SHOPWARE_AUTOLOAD=<vendor/autoload.php with shopware/core 6.7>` it also runs 10 checks against Shopware's real
classes: the payment handler as Shopware's PaymentProcessor calls it (redirect, error codes, cancel), the webhook
controller with real Symfony requests, `routes.php` and `services.php` through Symfony's own loaders, the plugin's
bundle paths, and `config.xml` against Shopware's schema.

`tests/e2e/api_run.php` (same autoloader plus the test keys in the environment) runs the handler and webhook
controller against the live test API.

**Run on 2026-12-31 against Shopware 6.7.17.1's source** (from github.com/shopware/core) and the test API: an order
transaction of 52.00 EUR got a 55.10 USD payment (ECB rate) with the transaction id, key, amount, currency and both
return links; trying again reused it; a bad signature and a stale timestamp got 401; "paid" while still open changed
nothing; after marking it paid with the test API, the paid webhook moved the transaction to Paid once with the payment
id on it, and repeats answered "already recorded".

**Not run:** a real Shopware install. `composer create-project shopware/production` refused PHP 8.6.1:
`shopware/core v6.7.17.1 requires php ~8.2.0 || ~8.3.0 || ~8.4.0 || ~8.5.0`. So the admin pages, the storefront
checkout, the install/activate lifecycle and the real database writes are untested.

## License
MIT. See [LICENSE](LICENSE).
