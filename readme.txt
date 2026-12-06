=== Orboni for Fluent Forms ===
Contributors: orboni
Tags: crypto, cryptocurrency, usdt, bitcoin, fluent forms
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: fluentform
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take payments, orders and donations through Fluent Forms in USDT, USDC, BTC, ETH and more, paid straight to your own wallets.

== Description ==

Orboni adds "Crypto" to the Payment Method field of Fluent Forms. The payer fills in your form, picks crypto (or has it as the form's only method), presses Submit, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. When the payment is final on the chain, Fluent Forms marks the entry paid and runs what it runs for a paid entry: its confirmation, its "payment success" emails and its integrations, once.

It is a payment method for Fluent Forms' own payment module (Fluent Forms → Global Settings → Payment Settings → Payment Methods → Crypto (Orboni)), beside Stripe and any other you use, for one-time payments: a fixed price, an amount the payer types, items with quantities.

**What payers can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The payer submits the form with "Crypto" chosen. Fluent Forms saves the entry as Pending and sends the payer to Orboni's payment page, in their language, with the items and the total in your form's currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your site with a signed webhook, and the entry moves on: Pending while the payment confirms, then Paid, with the session as its transaction's reference. The payer comes back to your form's own confirmation message or page.
* Without a webhook the plugin still reads the payment back when the payer returns to your site, and checks again by itself: a few minutes after the payment page opens and after it expires, until a day after it expired (Orboni still completes a payment that arrives that late), and every few hours for up to 14 days while a payment is on its way or held for your review.

**Built for real payments**

* Fluent Forms' "payment success" emails and integrations run once the payment is final, and only once, whether the webhook, the payer's return or a check sees it first.
* Underpaid payments, and payments held for your review, keep the entry Pending with a note. A reversed payment marks the entry Failed until it is paid again. An overpayment marks it paid, and a note says how much arrived.
* An entry whose payment page ran out stays Pending, as Fluent Forms' own Stripe checkout leaves it, and the payer pays it again from the "Pay with crypto" link they are shown. The same payment page comes back while it has more than five minutes left.
* The payment page's back link closes the page while nothing is paid on it. A page with a payment confirming, or one that has just run out, is not closed, so a payment sent in time is never held for review.
* An entry set to Cancelled, or deleted (on its own or with its form), has its payment pages that can still be paid closed at Orboni, a page that ran out less than a day ago included: money that still arrives on one is held for your review in the Orboni dashboard. A page with a payment on its way is left open, and a note on the entry names it.
* What happened to each payment is in the entry's notes.
* Test keys let you try the whole flow before you take real payments.

Your forms can be priced in US dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic krónur, lira, yen, won, yuan, Hong Kong and Singapore dollars, rupees, rupiah, ringgit, pesos (Philippine and Mexican), baht, shekels, Australian, New Zealand and Canadian dollars, reais, rand, hryvnias, Argentine and Chilean pesos, dirhams, riyals, Taiwan dollars and đồng. Orboni turns the price into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the payer pays that in the coin they pick. A payment is worth at least $1.

== Installation ==

1. Install and activate the plugin (Fluent Forms 6.0.4 or later must be active).
2. In Fluent Forms → Global Settings → Payment Settings, switch the payment module on if it is off, and check its currency.
3. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
4. In the Orboni dashboard, under Developers → API keys, copy the secret key. Use a test key (`sk_test_…`) first.
5. In WordPress, go to Fluent Forms → Global Settings → Payment Settings → Payment Methods → Crypto (Orboni), tick the status box and paste the secret key.
6. In the Orboni dashboard, under Developers → Webhooks, add an endpoint at the webhook address the method's settings show (`https://your-site.example/wp-json/orboni-fluent-forms/v1/webhook`) and paste its signing secret (`whsec_…`) into the method's settings. Save.
7. In the form editor, add a payment item and a Payment Method field to your form, and tick Crypto (Orboni) in the Payment Method field. Its label is the one payers see.
8. Send the form as a payer. Once it works, switch to your live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Payers pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your site; it never has your keys or your coins.

= Can payers pay for a subscription? =

No. Crypto is sent from the payer's wallet each time, so nothing can be charged later by itself. A form whose chosen plan bills again is refused before the entry is saved, and the payer is asked to choose another payment method. A plan billed once is an ordinary payment.

= My forms are not in US dollars. =

Orboni takes 37 currencies, listed above: the payment page shows the total in your form's currency, and the payer pays its worth at the rate of the day. A form in a currency outside the list does not offer crypto, and the method's settings say so when Fluent Forms' payment currency is one of them.

= What happens if a payer sends too little or too much? =

Too little: the payment page asks for the rest, and the entry stays Pending with a note. If the page expires part paid, it stays Pending for you to settle with the payer. Too much: the entry is marked paid, and a note says how much arrived in all; send the difference back from your own wallet. Only a payment far above the total (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first, since it may be someone else's payment; the entry stays Pending until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there and record it in the Orboni dashboard. Then mark its transaction Refunded in Fluent Forms, in the entry's payment details. A late webhook or a check leaves it so.

= Do payers need an account? =

No. Payers fill in the form as guests or signed in, as the form allows.

= Where are the logs? =

What happened to each payment is in the entry's notes (Fluent Forms → Entries → the entry). Requests and webhooks are written to the site's PHP error log (`wp-content/debug.log` with `WP_DEBUG_LOG` on), each line starting "Orboni for Fluent Forms:", while the method's "Debug log" box is ticked; errors are written either way. Keys and signing secrets are never logged.

= Does it work with Fluent Forms Pro? =

It is written for the payment module of Fluent Forms itself, which Fluent Forms runs with Fluent Forms Pro 6.0 or later too. With an older Pro, Fluent Forms runs no payments of its own, and a notice on the Plugins screen asks to update Pro.

= Can I use one Orboni project for several sites? =

Yes. Each site adds its own webhook endpoint, and each one acts only on its own entries.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a payer submits a form with "Crypto", or pays an entry again from its "Pay with crypto" link**, the plugin sends Orboni the entry's total and currency, its items' names, the entry's number, the form's title, your site's name, the payer's email address and language, the addresses to return the payer to, the entry's, form's and transaction's ids and a short hash of your site's address (to tell your sites apart). Orboni uses them to draw the payment page and to send the payer a receipt.
* **When the payer returns, when a webhook arrives, and in scheduled checks after the payment page is opened, for a day after it expires (up to 14 days while a payment is on its way or held for your review), and for two days after it is paid**, the plugin asks Orboni for the payment's status by its session id. When the payer leaves the payment page by its back link with nothing paid on it, the plugin asks Orboni to close that page, and when an entry is cancelled or deleted (on its own or with its form), to close its pages that can still be paid. When a form is sent again for an entry that has a crypto payment page, the plugin asks Orboni for that page's status first.
* **Orboni sends your site webhooks** about the payment to `/wp-json/orboni-fluent-forms/v1/webhook`, signed with your endpoint's secret.
* The payer pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. A Fluent Forms payment form with "Pay with crypto".
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The method's settings in Fluent Forms → Global Settings → Payment Settings → Payment Methods → Crypto (Orboni).
4. An entry paid with crypto, with its transaction and notes.

== Changelog ==

= 1.0.0 =
* First release: crypto in Fluent Forms' Payment Method field for one-time payments (a fixed price, an amount the payer types, items with quantities), for guests and signed-in payers, prices in 37 currencies, Fluent Forms' payment-success emails and integrations run once, read-backs without a webhook, paying a pending entry again from its "Pay with crypto" link.
