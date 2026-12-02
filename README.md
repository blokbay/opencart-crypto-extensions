# Blokbay Crypto Subscriptions, Tickets and Donations – Decentralized USDT & USDC Payments for OpenCart

> **Decentralized crypto payment gateway** by [Blokbay](https://blokbay.com/crypto-payment-gateway): non-custodial, each payment is settled on the blockchain and goes straight to your own wallet, never to a Blokbay wallet. The 1% fee is withheld in the same transaction.

**All Blokbay crypto payment plugins and guides: https://blokbay.com/crypto-payment-gateway#plugins**

Three extensions that add to the "Blokbay crypto payments" extension (plugins/opencart). Funds go straight to the wallet of the store
(or, for tickets, to the wallets of organizer, venue and partners): Blokbay never holds the money. 1% per payment, no fixed costs,
no documents to open the account. Author: Blokbay. License: MIT. OpenCart 4.0.2.x and 4.1.x.

| Extension | Zip (keep the file name) | Type |
|---|---|---|
| Blokbay crypto subscriptions | `dist/blokbay_subscriptions.ocmod.zip` | Payments |
| Blokbay crypto tickets | `dist/blokbay_tickets.ocmod.zip` | Modules |
| Blokbay crypto donations | `dist/blokbay_donations.ocmod.zip` | Modules |

Requirement: the "Blokbay crypto payments" extension installed, with the Blokbay keys saved. The three extensions use its keys, its
order statuses, its payments table and its webhook URL: Blokbay has one webhook URL per account, so nothing has to be added in Blokbay.
One-click connection (1.1.0): the settings page of each extension shows the status panel and the "Connect with Blokbay" box of the
"Blokbay crypto payments" extension (1.3.0 or later), in the language of the admin, with the wallet-only start and the help for who has no
wallet. The extras have no keys of their own, so every button points to the routes of the main extension (state, permission check, user
token and saving of the keys stay there); connecting from an extra or from the main extension is the same thing (same account, same keys,
one webhook URL). After updating from 1.0.0, OpenCart keeps its compiled templates: use Refresh in Dashboard > Developer settings so the new box shows. With an older main extension the old notice ("save your keys there first") is shown.
Languages: English, Italian, French, German, Spanish, Portuguese, Russian, Chinese, Japanese, Hindi, Korean, Turkish, Indonesian, Arabic,
Vietnamese, Polish.

## Blokbay crypto subscriptions
- Works with the OpenCart subscription plans (Catalog > Subscription Plans): the method "Crypto subscription" appears at checkout only for
  carts with a subscription plan and a signed-in customer; the first period is paid on the Blokbay payment page.
- Before each due date (default 3 days) a renewal order is created and the customer receives an email with a "Pay now" button. The link
  never expires: each visit opens the open Blokbay payment, or a new one when the previous has expired. Nothing is charged automatically.
- Reminders after the due date (default days 0 and 3), grace period (7 days), suspension, expiry (14 days after the suspension). A payment
  while suspended reactivates the subscription at once. Trial periods and fixed durations of the plans are followed.
- "Crypto subscriptions" page in the customer account (status, next payment, Pay now, cancel: active until the end of the paid period),
  list in the settings of the payment method.
- Renewals run every hour with the OpenCart cron (System > Maintenance > Cron Jobs); without it, call the cron URL shown in the settings.
  The OpenCart subscription cron never charges these subscriptions.

## Blokbay crypto tickets
- For each ticket product: organizer (name, wallet or the main wallet) and up to 6 partners (venue, artist, promoter) with a share in
  percent; at most 7 wallets per payment, EIP-55 checksum checked, shares up to 100%, the organizer receives the rest.
- Orders with these tickets are paid with the "split" field: a public contract pays every part to its wallet in the same transaction.
  Every wallet receives its share minus the same 1%; same rounding as the WordPress plugin (largest remainder, exact to the cent).
- When the order cannot be split (split not active on the Blokbay account, order below 10 USD, a part below 1 USD, more than 7 wallets)
  the payment goes in full to the wallet of the Blokbay account and the order history lists the parts to pay by hand.
- A paid split payment marks the order paid only when its recipients are those sent for the order. Summary of the paid orders per event.

## Blokbay crypto donations
- One module per donation box (Design > Layouts): suggested amounts, an amount chosen by the donor with minimum and maximum, purposes.
- Amounts are checked on the server against the settings of the box: a value changed in the browser is refused.
- Thank-you page after the payment, list of the donations and totals in the settings.

## Test mode

In the Blokbay dashboard ([Payments on your site](https://blokbay.com/dashboard/gateway)) turn on Test mode. It is off by default and turns off on its own after 24 hours. While it is on, the payments your site creates are test payments: the payment page says TEST, shows no address or QR code and has a "Simulate payment" button, which sends your site the usual payment.paid webhook with "test": true. No money moves and no fee is charged.

Warning: while test mode is on, real orders and donations on your site can also be marked as paid without any payment. Turn it off before you go back to real sales.

Ticket orders split between several wallets are not covered by test mode: they are always real payments.

A real payment of 1 USD with USDC on Polygon or Base also stays available, for a few cents of network fee.

## Build and tests (repository)
- `node plugins/opencart-extra/tools/build.mjs`: language files from `i18n/<extension>/<lang>.json` and zips in `dist/`.
- `node --test test/ocx-opencart-extra.test.js` (unit checks in `test/ocx-opencart-extra-unit.php`).
- Live test: `scripts/plugin-test/ocx-reinstall.sh 41|402`, `scripts/plugin-test/ocx-fake.sh 41|402`, `node scripts/plugin-test/ocx-flow.mjs 41|402`.

---

## Italiano
Tre estensioni per OpenCart 4 che si aggiungono a "Pagamenti crypto Blokbay": abbonamenti sui piani di abbonamento di OpenCart (ordine di
rinnovo ed email con "Paga ora" a ogni scadenza, promemoria, tolleranza, sospensione, scadenza, pagina nell'account), biglietti di eventi con
la divisione dell'incasso fino a 7 wallet nella stessa transazione (con ripiego chiaro quando non si può dividere) e riquadro "Dona in crypto"
con importi controllati sul server. I fondi vanno direttamente nel wallet, 1% per pagamento, nessun documento. Usano chiavi, stati degli
ordini e URL del webhook dell'estensione gateway: un solo URL per conto Blokbay. Dalla 1.1.0 la pagina delle impostazioni mostra il pannello
Stato e "Collega con Blokbay" dell'estensione gateway (1.3.0 o successiva): i pulsanti usano le sue azioni, niente logica duplicata.
