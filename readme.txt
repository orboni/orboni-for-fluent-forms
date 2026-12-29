=== Orboni for Fluent Forms ===
Contributors: orboni
Tags: crypto, cryptocurrency, usdt, bitcoin, fluent forms
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: fluentform
Stable tag: 1.0.2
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
* An entry whose payment page ran out stays Pending, as Fluent Forms' own Stripe checkout leaves it, and the payer pays it again from the "Pay with crypto" link they are shown. The same payment page comes back while it has more than five minutes left, or while a coin is chosen on it, however little time it has left.
* The payment page's back link closes the page while nobody can be paying it: nothing paid, no coin chosen, within its time. A page where the payer chose a coin (they may be sending from an exchange), one with a payment confirming, or one that has just run out, is not closed, so a payment sent in time is never held for review. While a coin is chosen on it, the form sent again for that entry is refused, with a link back to the page.
* An entry set to Cancelled, or deleted (on its own or with its form), has its payment pages that can still be paid closed at Orboni, a page that ran out less than a day ago included: money that still arrives on one is held for your review in the Orboni dashboard. A page with a payment on its way is left open, and a note on the entry names it.
* What happened to each payment is in the entry's notes. What needs you (money held for review or part paid on a page that does not pay the entry, a second payment, money that left the chain, a paid entry set back to another status, unless you did it on purpose in its payment details) is also emailed to the site's admin address, once.
* Test keys let you try the whole flow before you take real payments.

Your forms can be priced in US dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic krónur, lira, yen, won, yuan, Hong Kong and Singapore dollars, rupees, rupiah, ringgit, pesos (Philippine and Mexican), baht, shekels, Australian, New Zealand and Canadian dollars, reais, rand, hryvnias, Argentine and Chilean pesos, dirhams, riyals, Taiwan dollars and đồng. Orboni turns the price into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the payer pays that in the coin they pick. A payment is worth at least $1.

== Installation ==

1. Install and activate the plugin (Fluent Forms 6.0.4 or later must be active).
2. In Fluent Forms → Global Settings → Payment Settings, switch the payment module on if it is off, and check its currency.
3. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
4. In the Orboni dashboard, under Developers → API keys, copy the secret key. Use a test key (`sk_test_…`) first.
5. In WordPress, go to Fluent Forms → Global Settings → Payment Settings → Payment Methods → Crypto (Orboni) and paste the secret key. In Fluent Forms 6, tick the status box too; in Fluent Forms 7, open the method with Manage, and the first save switches it on (later, the switch in the list does).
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
* **When the payer returns, when a webhook arrives, and in scheduled checks after the payment page is opened, for a day after it expires (up to 14 days while a payment is on its way or held for your review), and for two days after it is paid**, the plugin asks Orboni for the payment's status by its session id. When the payer leaves the payment page by its back link with nothing paid and no coin chosen on it, the plugin asks Orboni to close that page, and when an entry is cancelled or deleted (on its own or with its form), to close its pages that can still be paid. When a form is sent again for an entry that has a crypto payment page, the plugin asks Orboni for that page's status first.
* **Orboni sends your site webhooks** about the payment to `/wp-json/orboni-fluent-forms/v1/webhook`, signed with your endpoint's secret.
* The payer pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. A Fluent Forms payment form with "Pay with crypto".
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The method's settings in Fluent Forms → Global Settings → Payment Settings → Payment Methods → Crypto (Orboni).
4. An entry paid with crypto, with its transaction and notes.

== Changelog ==

= 1.0.2 =
* Tested with Fluent Forms 7.0.1. Its new settings screen shows a Live and a Test tab for every payment method, and always opened ours on Test: it now opens on the mode of your secret key, and says that the key decides, not the tab.

= 1.0.1 =
* Your site's payment pages are now told apart from other sites' by the site's address as saved in Settings → General, not by the address of each request, which a language plugin (language folders) or a request over https changes: a page made in one language could be taken for another site's when Orboni's webhook arrived. Pages made by 1.0.0 under your site's own address are still recognised; one made under a language folder (/fr/, say) still is not, as in 1.0.0. A page made under an earlier address of your site (before a move from http to https, say) is left alone, with a note on its entry, once.
* While another request is recording a payment, the payer coming back, the "Pay with crypto" link and the form sent again are told that a page paid in full is on its way, and that one paid in full that does not cover what the entry costs now does not, and to contact you. 1.0.0 said it did not cover in both cases. An entry a page paid in full without paying it (set back to Pending on its payment details, or priced higher since) is told so on its "Pay with crypto" link too, which said it was on its way.
* The payment page's back link no longer closes a page where the payer has chosen a coin, since they may have sent the payment from an exchange: it stays open, with a note, once, and the payer is told a payment there still pays the entry. "Pay with crypto" goes back to such a page instead of opening a second one beside it, and the form sent again for that entry is refused, with a link back to the page, so its total is not changed under it. Coming back to such a page with under five minutes left, or leaving it while another request records the entry, says the page is left open, with a link back to it, never that it closed or was cancelled; leaving a page with nothing chosen while another request records the entry says the payer left before paying.
* An entry paid with crypto and set back to Pending, Processing, Failed or Cancelled gets a note: when its payment details were opened before the payment was recorded and saved after it, the note says so and how to set it back; another change is to be checked. Both email the site's admin address; a change made on purpose on the payment details does not.
* Money held for your review, part paid or on its way on another payment page of a paid entry, and money that leaves the chain or is never confirmed on any of its pages, now get a note on the entry. Those, a second payment, more money after the entry was paid, money that paid the entry and leaves the chain, and money that arrives for an entry that no longer waits for it email the site's admin address, once each; money on its way gets the note only. An email the site's mailer refuses is logged as such, and not sent again.
* A scheduled check that fails with an error is set again for later; when setting it fails too (the database down, say), both errors are logged.
* Uninstalling also removes any lock an interrupted request left.

= 1.0.0 =
* First release: crypto in Fluent Forms' Payment Method field for one-time payments (a fixed price, an amount the payer types, items with quantities), for guests and signed-in payers, prices in 37 currencies, Fluent Forms' payment-success emails and integrations run once, read-backs without a webhook, paying a pending entry again from its "Pay with crypto" link.
