=== PriceVeil – Request a Quote (RFQ), Hide Price & Wholesale Pricing for WooCommerce ===
Contributors: erenlabs
Tags: request a quote, hide price, rfq, wholesale pricing, catalog mode
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.13
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Request a quote instead of a price: hide price everywhere, catalog mode, wholesale and B2B quotes, with no leak in blocks, REST or schema.

== Description ==

PriceVeil turns a WooCommerce store into a price-free catalogue and puts a
**Request a quote** button where the price used to be. It is built for B2B
ecommerce, wholesale, made-to-order and dealer stores — the shops that publish a
catalogue but price every customer individually.

https://www.youtube.com/watch?v=ECj_PoPlaxI

The five-minute tour: hiding every price, catalog mode, variable products, the
quote request, and pricing a request into a paid order.

It hides price information at **every surface a price can leak** — not only the
visible label, but the numeric fields in the Store API JSON that block themes
ship to every visitor, in SEO schema, in feeds and in GraphQL.

The approach: **find every surface that leaks a price, close it, and prove it
stays closed.**

= Wholesale pricing, handled by quote =

Wholesale pricing is rarely one number. The trade customer, the distributor and
the walk-in each pay something different, and publishing any of it on a public
product page is the thing most B2B ecommerce stores actually want to avoid.

PriceVeil's answer is not a second price list. It removes the public number
entirely — a call for price / price on request catalogue — and routes the
customer into a quotation system you answer yourself: they ask, you price it,
they pay. Turn WooCommerce catalog mode on and the button goes with the price: hide add to
cart everywhere, so nobody can buy at a number you never agreed to.

If you would rather keep selling to the public and only hide prices from
strangers, switch to guests-only: a login to see price catalogue where signed-in
customers still see prices and check out normally.

[Read the full documentation](https://erenlabs.net/priceveil-for-woocommerce/docs/) — setup and
settings, what gets hidden and what you should check yourself, catalog mode, who sees
prices, the quote request form and quote orders, and verifying every surface with WP-CLI.

Feature comparison and pricing: [erenlabs.net/plugins/priceveil](https://erenlabs.net/plugins/priceveil/)

= What it covers =

PriceVeil hides prices on every one of these surfaces:

* **Storefront**: single product, shop loop, related products, grouped products, variable price ranges and the inline variation JSON — numeric fields included, not just the label.
* **Store API (block themes)**: product prices, `price_html`, the collection price-range aggregation and cart totals are blanked server-side, so client-rendered themes have nothing to show.
* **Price filters and sorting**: a hidden price can neither be found with a price filter nor placed by sorting by price - on the shop, in the filter blocks and widgets, and through the Store API - so it cannot be worked out by asking for it.
* **Structured data**: WooCommerce core JSON-LD offers, plus Rank Math, Yoast SEO, All in One SEO and Schema & Structured Data for WP product schema.
* **WooCommerce REST API** (`wc/v3`, `wc/v2`): product and variation price fields are blank for every Read-only API key, whoever it belongs to, and for every caller who is not allowed to edit products. Your own staff, stock and accounting tools - signed in with a Read/Write or Write API key, an application password or their own login - keep the real prices they need to work.
* **GraphQL** (WPGraphQL / WooGraphQL): product price fields blanked at field resolution.
* **Cart, mini-cart, checkout, emails**: classic PHP-rendered price output and quote-order customer emails.
* **Catalog mode**: hide prices and the add-to-cart button together — it disappears from classic *and* block templates, and the Store API rejects cart writes — the API cannot be used as a side door around the missing button.

= Request a quote =

Wherever you hide prices, a configurable button and form replace the price on product pages (also available as the `[priceveil_form]` shortcode). Requests arrive as **Quote Request orders** in your normal WooCommerce orders screen — HPOS-compatible, never counted as revenue, never in reports or WooCommerce Analytics — and you get an email with one-click reply to the customer. A request for a variable product names the variation the customer chose.

The public form is protected by a nonce, a honeypot and a per-IP rate limit.

= Speaks your customers' language =

PriceVeil ships in **8 languages** — English, Turkish, Spanish, German, French, Italian, Brazilian Portuguese and Arabic (with right-to-left layout). It follows the site language automatically and falls back to English for anything else, and admins can switch the plugin's own language from a control in the header without changing the rest of wp-admin. (In PriceVeil Pro, the customer's quote page also detects each visitor's own language and offers a switcher on the quote itself.)

= Honest coverage reporting =

The settings screen shows exactly which surfaces hide prices automatically and which you should check once yourself (product feed plugins, custom themes calling `get_price()` directly, edge caches). With WP-CLI you can run `wp priceveil selftest` after every WooCommerce update — it re-verifies every server-reachable surface and fails loudly on any leak.

= Choose your audience =

Hide prices for everyone, or for guests only so logged-in customers can see prices and buy normally.

== Installation ==

1. Upload the `priceveil-for-woocommerce` folder to `/wp-content/plugins/`, or install it through the WordPress Plugins screen.
2. Activate the plugin. WooCommerce must be installed and active.
3. Prices are hidden immediately. Fine-tune everything under **PriceVeil → Settings**.

== Frequently Asked Questions ==

= Does PriceVeil set wholesale price tiers or per-customer price lists? =

No, and it is worth being clear about it. PriceVeil does not publish a second
set of numbers for trade customers. It handles wholesale pricing the other way
round: the public price comes off the catalogue entirely, the customer requests
a quote, and you price that request individually before it becomes a payable
order. If you need automatic tiered or role-based price lists, that is a
different kind of plugin — and the two can sit side by side.

= Is this a call for price / price on request plugin? =

Yes, that is exactly the pattern. The price is removed and a button you label
yourself — "Request a quote", "Call for price", "Price on request", whatever
suits your trade — takes its place, with a form behind it. The difference from
most plugins of this kind is where the hiding happens: the number is gone from
the Store API, the JSON-LD schema and GraphQL as well as the visible label — and
from the REST API for anyone who is not shop staff, and for any read-only API key — so a block theme or a feed
cannot quietly reveal it.

= Is this an RFQ plugin? Can customers send a product inquiry? =

Yes. RFQ means request for quotation, and that is what the button does: the
customer opens a form on the product, says how many they need and sends it. Some
shops call it a product inquiry or an enquiry form; you choose the button text.
It suits dealer prices and made-to-order goods, where the answer depends on who
is asking. Each request is about one product and arrives as a Quote Request order.

= Can I hide the add to cart button too, and show prices only to logged-in customers? =

Both. WooCommerce catalog mode hides the price and the add to cart button together — hide
add to cart and it disappears from classic and block templates, and the Store API rejects cart
writes, so the API cannot be used as a side door around the missing button. And
the audience control lets you run a login to see price catalogue instead: guests
see no prices, signed-in customers see them and buy normally.

= Are the actual numbers removed, or just hidden with CSS? =

Removed server-side. The price fields are blanked before the HTML or JSON leaves your server, so cached pages, API responses and view-source contain no price at all.

= Does it work with block themes? =

Yes. Block themes render prices from the Store API JSON, and PriceVeil blanks the numeric fields in those responses server-side.

= Can logged-in customers still see prices? =

Yes — set "Hide prices for" to *Guests only* and logged-in users get the normal store, including purchasing.

= Where do quote requests go? =

They are created as native WooCommerce orders with a special "Quote Request" status: visible in your orders list, excluded from revenue and reports, and announced by email. No extra tables, HPOS-compatible.

= Do quote orders affect my revenue reports? =

No. A quote is excluded from paid statuses, from WooCommerce reports and from WooCommerce Analytics until the customer accepts it and it becomes an ordinary order.

= What is NOT covered automatically? =

Product feed plugins (they export prices on purpose), custom theme code that calls `$product->get_price()` directly, and edge caches primed before activation. The settings screen lists these, and `wp priceveil selftest` verifies everything that is reachable server-side.

== Screenshots ==

1. Add to cart becomes Request a quote: the price is gone from the product page and a quote button takes its place — hide the price, replace the button, switch on catalog mode, use your own button text.
2. The quote request form opens in a modal on the product page — name, e-mail, quantity and message; Pro adds your own fields, such as phone, company and VAT number.
3. Requests land inside WooCommerce as Quote Request orders in the normal orders screen — HPOS-compatible, no extra tables, never counted as revenue or in reports.
4. The Requests console (Pro): every lead with its product, quantity, message and status — Quote sent, Accepted, Declined — in one place.
5. Build and send the quote (Pro): price each line yourself, set how long the quote is valid, add a note to the customer, and send it in one click.
6. The private quote page (Pro): the customer gets an e-mail with a link to their own quote page, where they accept or decline it — an accepted quote becomes a normal order.
7. Hide prices for guests only: strangers see "Login to see price", signed-in customers see prices and check out normally.

== Changelog ==


= 1.0.13 =
* Fixed: WooCommerce 11.4 prints a price in several new places without asking whether it may, and a hidden price could be read there. Closed: the price tags in a page's link preview (Open Graph), the add-to-cart button of the product grid blocks, the subtotal of the Mini-Cart block and its drawer, the "you save" amount on a sale badge, and the price in the label a screen reader reads out for a grouped set.
* Fixed: the catalogue, cart and checkout WooCommerce offers to AI shopping assistants (UCP) gave out hidden prices, and could be asked which products cost more than a given amount. Hidden products are still found there; their amounts are left empty.
* Fixed: with prices hidden but buying allowed, the block checkout answered a wrong expected total with the right one. It now asks the customer to review the order.
* Fixed: a Read-only REST API key still got prices from the old wc/v1 products and from the product reports in WooCommerce Analytics. They are now blank there too, as they already were in wc/v3.
* Fixed: your own tools are told the truth again. The catalogue file WooCommerce writes for its point-of-sale app came out without prices, and wc/v3 told your staff that a hidden product cannot be bought.
* Fixed: in catalog mode, a grouped product built with the "Add to Cart with Options" block still showed an "Add to cart" button.
* Fixed: when only some products are hidden (Pro targeting), wishlists and the CURCY currency switcher lost the prices of the others as well.
* Fixed (Pro): with targeting, a grouped product whose own price is on show gave away the price of a hidden product in it, in its price range and to the price filter. Its range is now hidden while any product in it is.
* Fixed (Pro): `wp priceveil selftest` reported the price range of the products you sell openly as a leak.
* New: after the first activation, a notice in the admin says that prices are now hidden and buying is off, with a button to change it. The Plugins screen has a Settings link.
* Improved: `wp priceveil selftest` also opens the pages of up to ten hidden products as a visitor, prints a product grid and the Mini-Cart, and searches them for the price itself, so it can catch places nobody has listed yet.
* Fixed: the help page and the readme pointed to "WooCommerce -> PriceVeil"; the settings are under PriceVeil -> Settings.

= 1.0.12 =
* Fixed: the translations that ship with the plugin, free and Pro, did not load on WordPress 6.4, so its screens stayed in English there. They now load on every supported WordPress version.
* For developers: a new filter, priceveil_help_intro, lets a plugin that embeds PriceVeil word the sentence under the Help page's heading (it is told the support address the button opens).

= 1.0.11 =
* Fixed: a hidden price could still be worked out by asking the catalogue about it - filtering the shop or the Store API by a price range, or sorting by price. While every price is hidden from a visitor, price no longer filters or sorts what that visitor sees, and the price filter block and widget have no range to show. Visitors who are shown every price keep both. Pro: when targeting hides only part of the catalogue, the price filter and price sorting keep working over the products whose price is shown; a hidden product is left out of anything filtered or sorted by price, and of the range the filter shows.
* Fixed: quote requests were counted as revenue in WooCommerce Analytics on shops that report by order date. Quote requests, sent quotes and declined quotes are now left out of Analytics, as they already were from the classic reports.
* Changed: the WooCommerce REST API (wc/v3, wc/v2) now gives real prices to callers who may edit products and are signed in with a Read/Write or Write API key, an application password or their own login - your own staff, stock and accounting tools. A Read-only API key gets blank prices whoever it belongs to, and so does every caller who may not edit products. A developer can hide them from everyone with the `priceveil_for_woocommerce_rest_prices_for_staff` filter.
* Fixed: a quote request for a variable product now names the variation. The quote form asks for the options, a request without them is refused, and the order line is the chosen variation with its attributes. Options that differ only in punctuation (A, A+, A++) are told apart.
* Fixed: sent and declined quotes stay listed in WooCommerce -> Orders when the Pro licence is not active. A shop that has no such order is not shown the two statuses.
* Fixed: an untouched default label ("Price on request", "Request a quote") follows the shop's language instead of staying in English. A shop whose saved label is still the English default will therefore show it in the site language after this update; type your own wording to keep a fixed text.
* Fixed: regional variants of a bundled language (German in Austria, Spanish in Mexico, and so on) now use that language's translation instead of English.
* Fixed: the quote form refuses a quantity that is not a whole number from 1 to 9,999 instead of changing it, and a mistyped attempt no longer counts toward the rate limit.
* Fixed: a notification email that is not a valid address is no longer replaced by the site admin's address without a word - the previous address is kept and the screen says so.
* Fixed: catalog mode no longer takes the add-to-cart form away from other products shown on the same page, and it covers product types added by other plugins.
* Fixed: WooCommerce's new saved lists (Wishlists, Save for Later) returned the price of a hidden product through the Store API. They no longer do.
* Fixed: the block checkout's Store API response carried the cart with hidden lines priced. It is blanked like the cart itself.
* Fixed: the Store API's coupon routes stated what a coupon takes off a cart that holds a hidden product - and ten times a 10% discount is the price. They no longer do.
* Fixed: `wp priceveil selftest` no longer reports products you chose not to hide as leaks.
* Fixed: the email about a new request no longer offers to "send a quote" in the free plugin, which has no send.
* Pro: with prices hidden on part of the catalogue, the block cart and checkout show prices again for the products you sell openly, and hide the totals only while a hidden product is in the cart.
* Pro: the quote editor checks what is typed - an empty, negative or invalid price or quantity is refused and the line is named - never rewrites a line you did not touch, keeps a line's exact price when only its quantity changes, previews the tax a new line will carry, and says which column is before tax and which includes it.
* Pro: a quote whose "Valid until" date is missing or already past is not sent, and the screen says why. The order screen now confirms what Send did.
* Pro: the quote box on the order screen now says what its Send button sends and links to the request in PriceVeil -> Requests, where quotes are priced - it used to point at order lines WooCommerce keeps locked. Send recalculates the tax first.
* Pro: "Request a quote for these items" sends the quote list and nothing else; the list keeps the variation you chose, empties on screen once it is sent, and no longer floats over products whose price is shown. A list saved before this update that holds a variable product no longer blocks the request: the product is taken off the list with a note to choose its options again.
* Pro: automatic quotes price the chosen variation, and never a variable product as a whole.
* Pro: a product with no catalogue price is never quoted at 0.00 by itself - such a request is not auto-quoted, its price box in the quote editor starts empty, and the quote cannot be sent until a price is typed (0 is allowed).
* Pro: products added to a quote in the console go in at list price even when the staff member belongs to a customer group; a variable product is offered as its variations.
* Pro: saving Targeting as a shop manager no longer removes roles only an administrator can assign, and a role that no longer exists is dropped; product IDs that are not numbers are reported instead of being changed.
* Pro: expiry reminders reach every quote that is about to expire, not only those among the newest hundred, and the daily run no longer reads quotes that are not due; a quote with nothing to choose no longer invites the customer to add options; WhatsApp links use the shop's country code for a local number.
* Pro: what a customer typed into the form's extra fields is part of WooCommerce's personal-data export and erasure.


= 1.0.10 =
* Fixed: the block-based order confirmation and pay-for-order pages read the order through the Store API, which still returned the prices of a quote request nobody had priced yet. Those figures are now withheld there as well, as they already were in emails and My Account.
* Fixed: a fee line in the block cart and checkout (a handling fee, for example) still carried its own total while the cart's fee total was hidden.
* Improved: the free admin stylesheet no longer carries styling for screens only Pro has.

= 1.0.9 =
* Fixed: with hiding on, the block-based cart still carried a hidden price in four places of the Store API response - the high-precision copy of each line's price, the per-rate tax amounts, each coupon's discount and the cross-sell products shown under the cart. All four are now blanked along with the rest.
* Hardened: the review-prompt and uninstall queries name their tables through identifier placeholders.
* Fixed: the PriceVeil Quote Form block placed on a page other than a product page showed its "Request a quote" button but the button did nothing, because the form's script was never loaded there. The same applied to the shortcode in a widget or a block-theme template.
* Improved: the Quote Form block's editor labels follow the site language once a language pack is installed.
* Pro build only: bundled Freemius SDK updated to 2.13.5 (a security release); the free package ships no SDK.
* Tested with WooCommerce 11.2.

= 1.0.8 =
* Fixed: the pricing table on the Upgrade screen laid out two columns instead of three, so the third plan sat alone on a second row and the highlighted "Best value" plan ended up in the corner rather than the middle. All three plans now sit on one row, equal height, and collapse to a single column on a narrow screen.
* Fixed: the three quote order statuses - Quote Request, Quote Sent, Quote Declined - showed in English on Arabic, German, Spanish, French, Italian and Portuguese stores, and one of them in Turkish, even though the translations existed. They are carried by every bundled language now.

= 1.0.7 =
* New: the Upgrade screen carries a full Eren Labs Store Suite section - what each of the six plugins does, a sample screen, who it is for, its own price, the bundle arithmetic beside the purchase box, and five questions.
* New: an "Upgrading takes a minute" block - pick a licence, activate in WordPress, and what appears once Pro is on. Your settings, your hidden prices and every quote already taken carry over untouched.
* Translations: 178 strings that had no entry in the translation template now have one, in all seven bundled languages - the new section plus older customer-facing quote messages that had always shown in English.
* Hardened: values submitted from the settings form are now sanitized where they are read from the request.
= 1.0.6 =
* New: Eren Labs Store Suite — the upgrade screen now shows the six-plugin suite and its single-licence bundle.
* New: the plugin accepts a Store Suite bundle licence; one key activates every Eren Labs plugin installed on the site.

= 1.0.5 =
* Compatibility: tested up to WooCommerce 11.1.
* Translations: the free package now bundles the Arabic, German, Spanish, French, Italian, Brazilian Portuguese and Turkish catalogs, so the admin screens follow your site language without waiting for translate.wordpress.org.

= 1.0.4 =
* Fixed: Pro group pricing reached the WooCommerce order editor — a shop manager in a customer group was adding lines to a customer's order at their own discount; the order editor now prices at list, like the till.

= 1.0.3 =
* Now installs on PHP 7.4 and 8.0 (was 8.1 or later); verified with PHPCompatibilityWP.
* Fixed: the Pro pricing table listed two outdated plans; it now shows all three at current prices.
* Fixed: Pro group pricing reached the till through the AJAX exception — the till gets list prices, the storefront keeps group prices.
* Fixed: catalog mode removes the add-to-cart form in block themes too, and a cart line loses its totals on every Store API route.
* Fixed: a quote was offered on products the shop sells normally; the quote list appears only where the price is hidden; My Account no longer quotes a price the customer would never pay.
* Fixed: the JSON-LD offer and the GraphQL and third-party SEO schema hiders follow the same per-product targeting as the price; the price filter no longer publishes the range it hides; a category rule covers what is filed under it; changing targeting purges caches.
* Fixed: a quote email WordPress refused is no longer recorded as sent; an answered quote cannot be re-sent; the email goes out in the language the quote opens in; the expiry picker uses the shop's day; the quote nonce outlives page caches.
* Fixed: an empty cart is not treated as a hidden cart; uninstall removes the per-user preference and completes on multisite.
* Improved: the Free vs Pro table meets WCAG AA contrast.
* Tested with WooCommerce 11 and WordPress 7.1.

= 1.0.2 =
* Tested with WooCommerce 11.
* Pro: updated the bundled licensing framework to its latest release.

= 1.0.1 =
* The plugin is now called PriceVeil. The text domain, language files and internal identifiers were renamed to match; behaviour and settings are unchanged.

= 1.0.0 =
* First public release: leak-tested price hiding across the storefront, Store API, structured data, the WooCommerce REST API and GraphQL; catalog mode; and a request-a-quote flow (nonce, honeypot and per-IP rate limit) that lands as native Quote Request orders excluded from revenue and reports.
* Available in 8 languages — English, Turkish, Spanish, German, French, Italian, Brazilian Portuguese and Arabic (right-to-left) — chosen automatically from the site/visitor language, with a per-user language switcher in the admin header and a language switcher on the customer quote page.

= 0.10.2 =
* Pro: the Requests console now spells out that sending a quote e-mails the customer — a note under the Send button shows the exact address the quote goes to, and the confirmation after sending states that it was e-mailed (with the accept/decline link) to that address.

= 0.10.1 =
* Pro: preparing a quote in the Requests console no longer reloads the page each time you add or remove a product — lines are added and removed in place and the live customer preview updates instantly.
* Pro: a product you add to a quote now defaults to an "Optional" add-on (the customer can choose to add it); switch it to Required or Alternative from the Type column if you prefer.

= 0.10.0 =
* Pro: the multi-product quote list is now a polished slide-in "quote drawer". Adding a product slides it in from the side with the collected items — each with its thumbnail, a quantity stepper and a remove control — a live count, an empty state, and one clear "Request a quote for these items" action. A floating launcher reopens it anytime. It is a progressive enhancement of an in-flow list (usable without JavaScript), is keyboard-accessible (focus trap, Esc, scroll lock) and supports light and dark. Prices stay hidden throughout.

= 0.9.9 =
* Fixed: submitting the "Request a quote" form from the product-page modal failed with a generic "Error". The form's request was being sent to the wrong URL (a hidden field named "action" was shadowing the form's action property in the browser), so no quote was created. Quote requests now submit correctly.

= 0.9.8 =
* Fixed: on variable products in catalog (quote) mode the "Add to cart" button could still appear alongside the variations form — it is now fully removed, matching simple products, so only the quote flow remains.
* Pro: the multi-product quote list is now a live mini-cart. Adding or removing a product updates the list and its counter instantly without reloading the page, and the "Add to quote list" button shows a running count and a brief confirmation.

For older releases, see changelog.txt.
