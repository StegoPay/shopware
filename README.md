# Crypto payments for Shopware 6 (StegoPay)

Buyers pay in crypto on a hosted checkout. The money goes straight to your own wallets: your StegoPay signer holds the
keys. Payments are marked paid only from signed webhooks, after the payment is read back through the API with your key.

For Shopware 6.7 (PHP 8.2–8.5). Run end to end in a real Shopware 6.7.17.1 shop on PHP 8.5 (see *Tests*).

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

Buyers see the payment method as **Cryptocurrency** (rename it under *Settings > Payment methods*), with a small,
muted "Powered by StegoPay" line under it that links to stegopay.com. The line is on by default; switch off
*Show "Powered by StegoPay"* in the plugin's settings to hide it (it comes with the Storefront). Coming back from the checkout, the buyer passes through
`/api/crypto-checkout/return/<transaction id>` (with `crypto_checkout=cancelled` on the "go back" link), which forwards
to Shopware's own return link: that link carries a token too long to send to the API.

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
machine, repositories, system config and logger (48 tests).

With `SHOPWARE_AUTOLOAD=<vendor/autoload.php with shopware/core 6.7>` it also runs 13 checks against Shopware's real
classes: the payment handler as Shopware's PaymentProcessor calls it (redirect, short return link, error codes,
cancel), the return and webhook controllers with real Symfony requests, `routes.php` and `services.php` through Symfony's own loaders, the plugin's
bundle paths, and `config.xml` against Shopware's schema.

`tests/e2e/api_run.php` (same autoloader plus the test keys in the environment) runs the handler and webhook
controller against the live test API.

**Run on 2026-12-31 against Shopware 6.7.17.1's source** (from github.com/shopware/core) and the test API: an order
transaction of 52.00 EUR got a 55.10 USD payment (ECB rate) with the transaction id, key, amount, currency and both
return links; trying again reused it; a bad signature and a stale timestamp got 401; "paid" while still open changed
nothing; after marking it paid with the test API, the paid webhook moved the transaction to Paid once with the payment
id on it, and repeats answered "already recorded".

**Real shop run on 2026-12-31:** `composer create-project shopware/production` (6.7.17.1) on PHP 8.5.14 with MySQL
9.6, EUR as the shop currency, the plugin installed and activated with `bin/console`, then updated from 0.1.0 to 0.1.1
(its migration added the new table). A guest storefront order of 46.00 EUR with *Cryptocurrency* went to the hosted
checkout with a 48.75 USD payment (ECB rate 1.0597) carrying the transaction id, key, amount and currency. A bad
signature and a stale timestamp got 401, GET got 405, "paid" while open changed nothing. The "go back" link cancelled
the transaction and showed Shopware's change-payment page; paying again from there reopened the same transaction and
reused the same payment. After marking it paid with the test API, the paid webhook moved the transaction to Paid once
(one state change, payment id and notes on the order), repeats answered "already recorded", and the return link showed
the thank-you page. This run found that Shopware's real return link (553 characters) is longer than the API accepts
(500); 0.1.1 sends the short link instead. Then 0.2.0 (the "Powered by" line) in the same shop: the line showed under
Cryptocurrency on the confirm page with the setting never saved and on, and was gone when switched off.

## License
MIT. See [LICENSE](LICENSE).
