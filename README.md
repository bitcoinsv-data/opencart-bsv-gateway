# Bitcoin SV (BSV) payment extension for OpenCart

This extension lets customers pay OpenCart orders with Bitcoin SV (BSV). The money goes to addresses of your own wallet. The extension never holds funds and needs no private key.

Each order gets its own address. The address comes from the account extended public key (xpub) of your wallet. Your server checks each order address through public blockchain data services and moves the order to the Settled status when enough BSV has arrived, with the confirmations you set.

## Requirements

- OpenCart 4.1.0.4
- PHP 8.1 or newer with the `gmp` extension
- OpenCart's cron task, set up on your server as the Cron Jobs page of OpenCart says (once an hour)
- A wallet that shows its account xpub and lets you raise its gap limit

Tested on OpenCart 4.1.0.4 with PHP 8.5 and MariaDB 11.8.

## Prepare your wallet

1. Enter the xPub of your wallet. Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.
2. Raise the gap limit of your wallet. Most wallets track only about 20 unused addresses. The extension gives every order a new address, so after 20 unpaid orders in a row your wallet stops showing new payments. Raising the gap limit in your wallet fixes this.

## Install

1. In the admin area, open Extensions > Installer, click Upload and choose `bitcoinsv.ocmod.zip`. Then click Install next to Bitcoin SV (BSV) in the list.
2. Open Extensions > Extensions, choose the type Payments, and click Install next to Bitcoin SV (BSV). Then click Edit.
3. Paste your xpub, turn Status on and click Save.
4. Press Test Setup. Setup is complete when no line has a cross. To check the xpub, you can paste the first receiving address of your wallet, a sample receiving address from the same wallet, into the field above the button.

The extension adds the cron job "Bitcoin SV (BSV): checks pending payments" under Extensions > Cron Jobs. It checks the payments of orders whose payment page was closed. OpenCart runs its cron jobs only when your server's cron task calls the CRON URL shown on that page, so set it up there if you have not yet. While the customer has the payment page open, payments are checked from the page.

## Update

OpenCart installs a new version only after you remove the old one, and removing it deletes the settings. Payment records, open payments and payment page links are kept.

1. Note your settings, and have the xpub of your wallet ready.
2. Open Extensions > Extensions, choose Payments, and click Uninstall next to Bitcoin SV (BSV).
3. Open Extensions > Installer. Click Uninstall next to Bitcoin SV (BSV), then Delete.
4. Follow the steps under Install with the new `bitcoinsv.ocmod.zip`, and enter your settings again.

## Settings

| Field | Meaning |
| --- | --- |
| Status | Shows Bitcoin SV (BSV) at checkout. |
| Account extended public key (xpub) | From your wallet. Required when Status is on and Test mode is off. The saved key is not shown again: leave the field blank to keep it. |
| Test account extended public key (tpub) | Required when Status and Test mode are on. |
| Policy Speed | How many confirmations a payment needs before the order is marked paid. Medium Speed (default): 1 confirmation. Low Medium Speed: 2 confirmations. Low Speed: 6 confirmations. |
| Underpayment Tolerance (%) | Percentage of order total by which an underpayment is still accepted (e.g. 2 = accept if paid ≥98%). Set to 0 to require exact amount. 0 to 100. Default 0. |
| Total | The checkout total the order must reach before this payment method becomes active. |
| Geo Zone | Shows the payment method only for addresses in this zone. |
| Sort Order | The place of the payment method at checkout. |

## Order statuses

The Order Status tab sets the status of the order at each step of the payment.

| Field | When | Default |
| --- | --- | --- |
| New Status | The customer confirmed the order, or a new price was set after the invoice expired | Pending |
| Paid (unconfirmed) Status | A payment of the full amount arrived and waits for its confirmations | Pending |
| Settled Status | Paid in full, with the confirmations you set. OpenCart emails the customer. | Processing |
| Settled (paid over) | Paid more than the amount. OpenCart emails the customer. | Processing |
| Invalid Status | A payment that settled the order left the chain, or a full payment had no confirmation 24 hours after the invoice expired | Failed |
| Expired Status | The invoice expired and no payment arrived. An order that the customer confirmed again with cash on delivery, bank transfer or cheque keeps its status. | Expired |
| Expired (partial payment) Status | The invoice expired and the amount was short | Failed |
| Expired (paid late) Status | The full amount arrived after the invoice expired. OpenCart emails the customer when the order moves to this status. | Expired |

## Optional testing

Turn on Test mode only with a tpub in the test field, and leave it off with your live xpub. Orders then get testnet addresses.

## How payments are recorded

Each step adds a line to the order history with the address, the amounts, the rate and the transactions. In their account, customers see the text of the payment link line, of the Settled lines and of the paid late line. Of the other lines they see the status only.

- Paid: the BSV amount is fixed when the payment page first shows the address, rounded up to the next satoshi, and is valid for 15 minutes. It stays the same after a partial payment. A payment that arrives in time, with the confirmations you set, moves the order to the Settled status.
- Paid over: the order moves to Settled (paid over). The order history lists what was received above the amount. Refunds are made from your own wallet.
- Paid partial: every payment to the address is added up. The page shows how much is still due, and the customer sends the rest to the same address at the same price. A total within your tolerance counts as full payment. If the invoice expires while the payment is still short, the order moves to Expired (partial payment) and the page tells the customer to contact you.
- Paid late: when the invoice has expired and the payments made in time plus the payments made after it reach the amount, the order moves to Expired (paid late), never to Settled. The page tells the customer to contact you. You change the order status yourself, or refund from your wallet. A payment that is found by the first check after the invoice expired counts as made in time, because the extension cannot tell when it was sent.
- New price: when the invoice has expired and no payment has been found on the address, the page sets a new price by itself when the countdown ends, after it checks the address. Once a payment is seen, the amount stays fixed.
- Monitored for 24 hours: an order address is monitored until 24 hours after the invoice expired. The address of a paid order is also monitored until its payments have 6 confirmations, whichever comes later. If the cron did not run or no data service answered during that time, the address is checked once more before the monitoring ends. Money sent after that stays in your wallet.
- Failed to confirm: a full payment made in time that has no confirmation 24 hours after the invoice expired moves the order to the Invalid status, and OpenCart's error log gets a warning. The page tells the customer to contact you.
- Money after the order was paid, or for an order that was canceled or moved to another status: the order history gets a line about it and the order status does not change. Nothing is added to the order. If the order was deleted, the line goes to OpenCart's error log.
- Dropped: a payment that is missing from two complete answers of the data services 120 seconds apart stops counting before the order is settled. From the first of these answers, its confirmations no longer count. The order history gets a line and the page tells the customer. Once the invoice has expired, the order moves to Expired and the customer can place the order again from the checkout.
- Six confirmations: after an order is settled, the extension keeps reading the payment transactions on each check until every payment has 6 confirmations, and records when that happened.
- Invalid: if a payment that settled an order is no longer on the chain, the extension asks every data service for the transaction by its id. The payment is marked invalid only when none has it and at least one other answered that it does not. This applies until the payment has 6 confirmations. The order moves to the Invalid status with the line "Payment invalid: transaction <txid> is no longer on the chain. Do not deliver until it is back on the chain.", and an error line is written to OpenCart's error log. If the transaction is found again, the order moves back to the Settled status and the log says so.
- Returning from a wallet app does not settle an order. Only the chain check does.
- Refunds are made from your own wallet.
- Subscriptions are not supported: the payment method is not shown when the cart holds a subscription product.

The customer gets OpenCart's order email when the order is placed, with the link to the payment page, and OpenCart's order update email when the order is settled or moves to Expired (paid late).

## External services

Payments are read from public BSV data services: WhatsOnChain, BananaBlocks and Bitails. If one does not answer, the next one in the list is asked. Prices come from CoinGecko. BananaBlocks is asked only when CoinGecko gives no price. All calls come from your server, which needs outbound HTTPS to these hosts.

The settings page credits CoinGecko with a link to coingecko.com, as CoinGecko's API terms require. The payment page shows no credit.

If no source has a price in the currency of an order, the payment page shows no address and OpenCart's error log says so. The customer can still pay with another payment method.

## Uninstall

1. Turn Status off and wait until no order waits for a BSV payment.
2. Open Extensions > Extensions, choose Payments, and click Uninstall next to Bitcoin SV (BSV). This removes its settings and its cron job.
3. Open Extensions > Installer and uninstall Bitcoin SV (BSV).

The tables `bitcoinsv_invoice`, `bitcoinsv_output` and `bitcoinsv_order` (with your table prefix) are kept, because they hold payment records and the payment page links. Drop them by hand if you do not need the records.

## Development

- `php tests/run.php` runs the offline tests. They need the PHP extension `pdo_sqlite`, no network and no database server.
- `php bin/build-zip.php` builds the release ZIP `dist/bitcoinsv.ocmod.zip`. It refuses text files with Windows line endings. The repository sets LF line endings in `.gitattributes`.
- The constant `BITCOINSV_API_BASE_URL`, defined in OpenCart's `config.php` and `admin/config.php`, sends all API calls to another base URL, for example a local test server. The host of the real URL becomes the first path part.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Support

Open an issue on the GitHub page of this repository.

## License

Apache License 2.0. See [LICENSE](LICENSE).

The QR code drawing in `system/library/bitcoinsv/qr.php` follows the QR Code generator library by Project Nayuki, MIT License. Its notice is in that file.
