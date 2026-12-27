# Changelog

## 1.0.1 (2026-12-27)

- Payments made while the cron was not running, or while no data service answered, are now found afterwards, even after more than 24 hours. The first check after the update also covers orders made with version 1.0.0.
- If more money arrives after an order was canceled or marked paid by hand, each payment now gets a line in the order history. Before, later payments could be missed.
- A payment made in time is no longer recorded as paid late because the shop was still busy with another order, or as invalid because a data service did not answer.
- An order is now marked paid only when the current check finds the payment confirmed. Before, a payment that had left the chain could still settle an order that waits for 2 or 6 confirmations, or for the rest of the amount.
- If PHP stops or the database fails during a check, the next check adds the missing line to the order history. An error with one order no longer stops the check of the others.
- An order that you complete or cancel while a check is running keeps your status. An order that the customer confirms with cash on delivery, bank transfer or cheque afterwards no longer expires.
- If a customer started to pay with another payment method and then chooses Bitcoin SV (BSV), the checkout now creates a new order.
- Some totals in currencies with three decimals, such as KWD, got no payment address. They now do.
- If a transaction was dropped and arrives after the order was closed, the order history gets a line. A payment for a deleted order is written to OpenCart's error log.
- A payment that was replaced by another transaction is no longer reported as money to send back. If you change the total of an order after a payment, the order history shows the amount for the new total.
- Payment page: customers who paid late, or whose payment did not confirm in time, are now asked to contact the store. Before, the page invited them to pay again.
- Payment page: if the address cannot be shown at first, the page now tries again by itself. A page no longer shows an old price after it was left open for a day, or while the store does not answer.
- Payment page: the button to return to the store is now shown as soon as the full payment is detected. For an order that was not paid, it no longer leads to the page "Your order has been placed!".
- If a transaction was dropped and the invoice expired, the order moves to Expired and the customer can place the order again from the checkout.
- To update, follow the Update section of the README. OpenCart deletes the settings of the old version, so note them first.

## 1.0.0 (2026-12-22)

- First release: Bitcoin SV (BSV) payments for OpenCart 4.1 orders, paid straight into the merchant's own wallet from an account extended public key (xpub).
