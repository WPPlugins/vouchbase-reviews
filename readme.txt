=== Vouchbase Reviews for WooCommerce ===
Contributors: vouchbase
Tags: reviews, woocommerce, product reviews, verified reviews, review requests
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.9.16
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Verified reviews from real WooCommerce orders, published natively on your product pages, with a permanent public record.

== Description ==

Vouchbase Reviews connects your WooCommerce store to Vouchbase, a review collection and verification service. After a customer's order reaches your chosen status (completed by default, or processing), Vouchbase emails the customer a review invitation tied to that specific order. Product reviews collected this way are published back to your store as native WooCommerce reviews.

Every invitation asks the customer for a review of your store, which is shown on your Vouchbase page. Unless you switch product reviews off in your Vouchbase dashboard, it also asks them to rate the products they bought.

Reviews customers believe, each tied to a real order.

A record nobody can edit. Each review has a permanent page on [vouchbase.com](https://vouchbase.com).

The reviews stay in your store: native WooCommerce reviews, kept if you leave. They are stored as standard WooCommerce reviews in your own database, readable by shoppers, search engines, and AI crawlers.

**How it works**

1. Connect the plugin to your Vouchbase account with an API key.
2. When an order reaches the trigger status, the order details are sent to Vouchbase.
3. Vouchbase emails the customer a review invitation for that order.
4. Submitted product reviews are published to your store as native WooCommerce reviews, respecting your moderation settings.
5. Each review also has a permanent record on vouchbase.com.

**Pricing** — Your first 15 reviews each month are free. After that you pay per review, and never more than $15 for every 300 reviews. Current prices: [vouchbase.com/pricing](https://vouchbase.com/pricing).

== External Services ==

This plugin connects to the Vouchbase API (vouchbase.com), which is required for the plugin to function. A Vouchbase account is required. Vouchbase's earlier address, vouchbase.net, belongs to the same service: links to it lead to vouchbase.com.

The settings page links to vouchbase.com to create an account and to open your dashboard. These are links. Nothing is sent when the page loads.

**Data sent to Vouchbase:**

* When an order reaches your configured trigger status (and when a completed order is moved back to an earlier status): the order reference, date, status, the status it moved from, total and currency; the ordered items with their product identifiers (GTIN, SKU and brand, where set — product data, not personal data); the customer's first name and email address; the payment method and the gateway's payment reference for the order (never card details); the order's creation channel (for example "checkout" or "admin"); the date the order was marked complete; the shipping country (billing country if no shipping address); and a one-way hash of the shipping postcode (billing postcode if no shipping address — never the postcode itself). This is used to send the review invitation, to time it to the likely delivery, to exclude marketplace-relayed orders, to hold the invitation if the order is no longer complete, to confirm the payment went through a payment gateway, to verify that reviews come from real orders, to detect fabricated reviews, and to let reviews be matched to products in review feeds.
* When a review's status changes in your store (approved, unapproved, trashed): the review's status, so the canonical record stays in sync.
* When you use the connection test on the settings page, and when Vouchbase periodically checks that your store is reachable: your store URL, API key, and your store's base country (from WooCommerce settings) together with whether that store address has been set, used to tell domestic from international orders; and the number of products you have published and how many of those are marked virtual (catalogue size, not personal data), used to check that your invitation-timing choice matches what you sell; and whether WooCommerce stores orders in its order tables (HPOS) or as posts, used to link an order on the Vouchbase dashboard to its WooCommerce editor; and the versions of this plugin, WordPress, WooCommerce and PHP running on your site (software versions, not personal data), used to check compatibility and to support your store; and the address of your store's My Account orders page, used to return a customer to their orders after they leave a review.
* When you open an order in the WooCommerce order editor: that order's reference number, used to show the order's review-invitation status from Vouchbase in a box on the order page. Nothing is sent unless you open the order, and nothing about the order is changed.
* When a logged-in customer clicks "Leave a review" on one of their orders in My Account: that order's reference number, used to send the customer to their review page on vouchbase.com. Nothing is sent until the customer clicks, the customer's review link is never stored in your store, and nothing about the order is changed.
* About once an hour, while the "Leave a review" button is switched on: the reference numbers of orders this plugin has reported and is waiting to hear about (up to 100 in a request; order numbers only, no personal data), used to learn which of them can be reviewed now.
* When you set up merchant branding from the Vouchbase dashboard: your site logo and site icon details (and the file of the one used for branding) and your site name, used to brand your review pages and invitation emails.
* When Vouchbase asks your store whether reviews are open (a signed request from Vouchbase; nothing is sent unless it asks): for each product named in the request that carries Vouchbase reviews, whether reviews are switched on for that product and whether they are open in effect, and whether product reviews are enabled store-wide (store settings, not personal data). This is used to tell you when delivered reviews are not showing on a product.

**Data received from Vouchbase (store configuration, no personal data):** your order-received notice settings — whether the notice is on, and its sentence — sent when you save them in the Vouchbase dashboard and refreshed at each reachability check. The plugin stores them locally and shows the notice on your order-received page without contacting Vouchbase at page load.

**Data received from Vouchbase (site badge, no personal data):** your store's Vouchbase reviews-page address and display name, and your badge placement switches - sent on the connection test, refreshed at each reachability check and pushed when you save them in the Vouchbase dashboard. The plugin stores them locally and renders the badge without contacting Vouchbase at page load.

**Visitors to your site:** when you place the site badge (block, shortcode, widget or a placement switch), your visitors' browsers load the badge image from vouchbase.com. No cookies are set; Vouchbase receives only the request data needed to serve the image (IP address, browser user agent).

**Data received from Vouchbase (My Account button, no personal data):** whether the "Leave a review" button in My Account is switched on - sent on the connection test and refreshed at each reachability check; and, for each order asked about, whether a review can be left now, later (with the earliest time) or not at all. The plugin stores this locally, the per-order answers in a database table of its own ({prefix}vouchbase_review_buttons, removed when the plugin is deleted), and shows the button without contacting Vouchbase at page load.

**Data received from Vouchbase (order page box):** the review-invitation status for the order you are viewing — for example when it is scheduled, sent or cancelled — and a link to that order on your Vouchbase dashboard, where any change is made. The box is read-only and loads after the order page, so a slow or unreachable Vouchbase never delays the order screen.

**Data received from Vouchbase (product reviews):** for each review delivered to your store: the review's text, its star rating, the display name the reviewer chose, the date, and the address of the review's verification page on vouchbase.com. These are published as native WooCommerce product reviews. No customer email address is stored on a delivered review. The request also carries a fixed placeholder address that older versions of this plugin required; this version ignores it.

* Terms of service: https://vouchbase.com/terms
* Privacy policy: https://vouchbase.com/privacy

== Installation ==

1. Create a free account at [vouchbase.com](https://vouchbase.com/login?mode=sign-up) and connect your store; you get an API key and a webhook secret.
2. Install and activate the plugin (WooCommerce must be active).
3. Go to **WooCommerce → Vouchbase Reviews**.
4. Enter your API key and webhook secret from the Vouchbase dashboard.
5. Choose your trigger status (completed or processing) and save.
6. Use **Test connection** to confirm the store is linked.

== Frequently Asked Questions ==

= Do I need a Vouchbase account? =

Yes. The plugin is a connector for the Vouchbase service and does nothing without an account.

= Where do collected reviews live? =

Product reviews live in your own WordPress database, as native WooCommerce product reviews, and each also has a permanent record on vouchbase.com. The review of your store lives on your Vouchbase page.

= What happens if I uninstall the plugin? =

Only the plugin's settings are removed. Reviews already published to your store are native store data and are never deleted by the plugin.

= A customer asks me to erase their data. Does WordPress's Erase Personal Data tool remove their Vouchbase review? =

No. A review delivered by this plugin carries no email address, so WordPress's export and erase tools do not find it. A customer can remove their own review from the link in their Vouchbase emails; Vouchbase then asks your store to delete its copy. You can also delete the review yourself on your Reviews screen; your Vouchbase dashboard shows which order a review belongs to.

= Does the plugin respect my moderation settings? =

Yes. If your store holds reviews for moderation, injected reviews are held the same way.

= Is it compatible with High-Performance Order Storage (HPOS)? =

Yes.

= When is customer data sent to Vouchbase? =

When an order reaches the trigger status you configured, and when a completed order is moved back to an earlier status. See the External Services section for exactly what is sent.

= My connection test fails, or reviews have stopped appearing. Could my firewall be the cause? =

Possibly. Vouchbase communicates with your store through the WordPress REST API, using paths that begin with /wp-json/vouchbase/. Some firewalls and bot-protection services — including Cloudflare's Managed Rules and Super Bot Fight Mode — can mistake these server-to-server requests for unwanted automated traffic and block them.

If you use Cloudflare or a similar service and the connection test fails or reviews stop syncing, add an exception (in Cloudflare, a custom rule with the "Skip" action) for URI paths containing /wp-json/vouchbase/. This is the same allowance commonly made for other WooCommerce integrations that rely on the REST API.

This exception does not leave the endpoints unprotected: every Vouchbase request is cryptographically signed and verified by the plugin before anything is processed.

== Screenshots ==

1. The settings page, connected.
2. A product page with reviews from Vouchbase.
3. The review invitation email.
4. The review form.
5. The store's page on vouchbase.com.

== Changelog ==

= 0.9.16 =
* Plainer words on the settings page: "When to send orders", sentence-case labels, and the dashboard page is now called Plugin connection.
* The support email field has gone from the plugin: the reply-to address is set on your Vouchbase dashboard, which is where it was always taken from.
* The settings page now opens with your connection status, saves and connects in one step, and keeps troubleshooting details on a separate Status tab.
* New: a Vouchbase site badge widget for Elementor, and the product-page badge now also shows on product pages built with page builders such as Elementor Pro.
* The settings page tells you when another review plugin is active that may also email your customers or replace the review section.

= 0.9.15 =
* The Plugins screen has a Settings link, and a notice after you activate the plugin points you to connect your account. Dismissing the notice keeps it dismissed for you.
* The settings page explains where your API key and webhook secret come from, and links to a free Vouchbase account.
* Clearer names for the reviews Vouchbase delivers, and clearer messages when a connection test fails.
* The API key and webhook secret now sit under "Credentials", the same name as on your Vouchbase dashboard.
* Nothing new is sent to Vouchbase.

= 0.9.14 =
* The plugin now connects to Vouchbase at vouchbase.com, Vouchbase's new address. Before, it connected at vouchbase.net, which belongs to the same service and still answers.
* Nothing changes on your site, and nothing new is sent. If your server or firewall limits outgoing connections by address, allow vouchbase.com.
* The readme's links and its External Services section now name vouchbase.com.

= 0.9.13 =
* A review delivered to your store no longer stores a customer email address. Earlier versions stored the customer's address as the review's author email, which let WordPress show a Gravatar image built from it beside the review.
* Updating removes the author email from every review this plugin has already delivered, in any state (published, held, spam or binned). The review's text, rating, name and "verified owner" mark are unchanged. Your page caches for the affected products are cleared shortly afterwards.
* A Vouchbase review no longer shows an avatar. Other reviews and comments on your store are unchanged.
* The plugin's settings page shows whether that removal has finished.
* Deleting the plugin also removes the two settings this update uses.

= 0.9.12 =
* The plugin's settings page now shows the state of the "Leave a review" button: whether it is on, how many orders are showing it or waiting, and when the plugin last checked with Vouchbase. Nothing on that page changes the button.
* Fix: on a few database set-ups the button's table was created but never used, so the button never appeared. The plugin now recognises the table there, and a store affected by this recovers within the hour of updating.
* Deleting the plugin also removes the record of the last check.

= 0.9.11 =
* The "Leave a review" button in My Account now appears only once the order's review invitation has been sent, and goes once the review has been left. Before, it could appear on any completed order and answer "not ready yet".
* To know this without slowing your pages, the plugin asks Vouchbase about once an hour which of your recent orders can be reviewed, and keeps the answers in a small table of its own (see External Services). Nothing is asked while the button is switched off.
* A customer who has already left a review now sees a thank-you instead of "not ready yet".
* The order page in My Account shows the button once, not twice.
* Deleting the plugin now also removes the button's stored setting and its table.

= 0.9.10 =
* The plugin now also recognises vouchbase.com as a Vouchbase address, alongside vouchbase.net. Nothing changes on your site.
* The connection test and the periodic reachability check now report the plugin, WordPress, WooCommerce and PHP versions and your My Account orders page address (see External Services).
* Vouchbase can ask for your site icon or your custom logo specifically when you set up branding.
* The "Leave a review" button in My Account also accepts a review page on vouchbase.com.
* The "Open badge placements" link on the settings page now goes straight to the badge page of your Vouchbase dashboard.
* The readme now describes the review of your store and your product reviews separately, and the pricing line points to the current prices.
* Vouchbase can ask your store whether reviews are open on the products it has delivered reviews to, so it can tell you when a review is not showing (see External Services).
* When a review is published to a product page, the page is now also cleared from Cloudflare if the official Cloudflare plugin is active. Developers: the vouchbase_injected_review_published action fires with the product ID.

= 0.9.9 =
* New: a "Leave a review" button in My Account - on the Orders list and on each order page - for orders whose review invitation has been sent. One click takes the customer to their review page on vouchbase.net. Switch it on or off from your Vouchbase dashboard (Settings > Invitations); it is on by default.
* External Services disclosure updated for the order reference sent when a customer clicks the button.

= 0.9.8 =
* New: place your Vouchbase site badge anywhere - a Site Badge block for the editor, a [vouchbase_badge] shortcode, a classic widget, and switches on your Vouchbase dashboard for the product, shop, cart and checkout pages. The badge shows your verified review score and links to your reviews page.
* External Services disclosure updated for the badge image your visitors' browsers load from vouchbase.net.
* The site badge and the "Verified by Vouchbase" review badge now open your reviews in the same tab (Vouchbase pages link back to your store and products). The site badge can still open a new tab - choose it in the badge settings.

= 0.9.7 =
* Product names and brand names in order reports, and your site name for branding, are now sent as plain text (for example "Rick & Morty" rather than "Rick &amp; Morty").
* Branding detection now reports both your Customizer logo and your site icon when both are set, so Vouchbase can later use the right one for each place a logo appears. Only the detected logo's file is sent, as before.

= 0.9.6 =
* Order page box: the WooCommerce order editor now shows the order's Vouchbase review-invitation status (scheduled, sent, cancelled and why, reminder state) with a link to manage it on the Vouchbase dashboard. Read-only; it loads after the page, and shows a plain "Vouchbase unreachable" message instead of ever slowing the order screen.
* The connection test and handshake now also report whether WooCommerce stores orders in its order tables (HPOS) or as posts, so the Vouchbase dashboard can link each order to its WooCommerce editor.
* The settings page only shows the store-address note while your WooCommerce store address is unset.

= 0.9.5 =
* Order reports now include each ordered item's product identifiers (GTIN, SKU and brand, where set), so collected reviews can be matched to products — the groundwork for Google Product Ratings feeds. Product data only; nothing changes about when invitations are sent.
* Order reports now include the status an order moved from, and a completed order moved back to an earlier status is reported, so Vouchbase can hold its invitation until the order is completed again. No change to the trigger setting's meaning.
* Order-received notice: an optional line on your order-received (thank-you) page telling customers a review invitation is on its way, with the Vouchbase mark. Off by default; configured in the Vouchbase dashboard and delivered to the plugin as a setting. No change to when invitations are sent.
* The connection test and handshake now also report whether your WooCommerce store address has been set, so a store that has not yet saved its address is never recorded under WooCommerce's default country. Until the address is saved, invitations use the domestic delay.
* External Services disclosure updated to list every field the order report carries.
* The connection test and handshake now also report how many products are published and how many are marked virtual, so the Vouchbase dashboard can suggest switching between "physical" and "digital" invitation timing when your catalogue disagrees with your choice. Advisory only; nothing changes unless you save it.

= 0.9.4 =
* Order reports now include the order's shipping country, and the connection handshake includes your store's base country, so invitation timing can later distinguish domestic from international deliveries. No change to when invitations are sent.

= 0.9.3 =
* Branding kit endpoints: Vouchbase can request your site logo (Customizer logo or site icon) and its metadata, on your instruction from the Vouchbase dashboard, to brand your review pages.

= 0.9.2 =
* Verified badge: inline monochrome Vouchbase mark replaces the check character; inherits theme colour.

= 0.9.1 =
* Security hardening: badge output is now sanitized with wp_kses at render time.

= 0.9.0 =
* Initial release: order reporting, review injection, verified badge, moderation respect, review status sync, HPOS compatibility.