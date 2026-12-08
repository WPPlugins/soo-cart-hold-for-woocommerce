=== SOO Cart Hold for WooCommerce ===
Contributors: prestasoo
Tags: woocommerce, stock, cart, reservation, overselling
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 0.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Hold the last units for the shopper who has them in the cart, with a live countdown. Tell the shopper who missed out when it is free again.

== Description ==

Two shoppers want your last unit. WooCommerce lets both add it to the cart, and only one can pay. The other finds out at checkout.

SOO Cart Hold fixes this on the product page and in the cart. It works on its own. You do not need an account anywhere.

* **A real hold.** When a shopper adds a low-stock item to the cart, the units are held for a time you choose. Other shoppers cannot add them.
* **A live countdown.** The holder sees how long the hold lasts.
* **No dead end for the others.** A shopper who finds the item held sees a countdown, and when it frees up they get an alert on the page with an **Add to cart now** button. No email, no sign-up.
* **Your stock count is never edited.** Holds live in their own table. POS, ERP and marketplace sync keep seeing the real number.
* **Works with the block cart and checkout and with the classic ones.** Simple and variable products, also when variations share the stock of the parent.
* **Safe under load.** Each product has its own database lock, so two shoppers can never both take the last unit. We tested 200 shoppers adding the same item at the same moment.
* **Checkout never waits for anything.** Holds are taken in your own database.

= Optional: connect to SOO Cloud =

Connecting is your choice, and it is off until you do it (WooCommerce > Cart Hold). SOO Cloud is a service run by the author. It gives you:

* **Results:** how many sales your holds protected, how many shoppers waited, how many were told the item was free, how many came back, and the sales that Second Chance recovered.
* **A lighter shop (a second choice, off until you turn it on):** shoppers who wait for an item ask SOO Cloud, not your server. Then you must tell your shoppers, as the section "External services" explains.

= Optional: the Pro plan of SOO Cloud (fair queue) =

The Pro plan is a subscription to a service that runs on our server. It is not a different plugin and nothing is locked in this plugin: everything above works without it. The first Pro feature is the **fair queue**: when an item that shoppers wait for becomes free, the first shopper in line has a short turn to add it before the others can. Shoppers see their place in line. If SOO Cloud does not answer in time, shoppers are let through and nothing is blocked. Stock and holds stay in your shop, so the fair queue can never cause overselling. It needs the choice "Let the browsers of waiting shoppers ask SOO Cloud directly". A 14-day free trial (no card required, once per shop address) can be started in WooCommerce > Cart Hold. See https://cloud.prestasoo.com/pricing for details.

If SOO Cloud is down, nothing changes for your shoppers: holds, the countdown and checkout keep working, and the events wait in a local queue and are sent later. See "External services" below for exactly what is sent.

= How it works =

1. A shopper adds an item that matches your rule (by default: 5 units or fewer in stock).
2. The units are held for the shopper. The cart shows "Items in your cart are reserved for 14:32".
3. Another shopper opens the product: "Another shopper is holding the last item. It may free up in 14:20", and the add button is off.
4. The hold ends (the shopper pays, removes the item, or the time runs out). If it frees up, the waiting shopper sees "It's free now!" with a button.
5. A shopper who paid keeps the unit through WooCommerce itself. We never touch the stock count.

= Settings =

WooCommerce > Cart Hold: hold time (1 to 120 minutes), which items to hold (low stock, all, or only marked items), the most units one shopper can hold, the holds right now, and a button to release all holds. Each product also has a "Cart hold" choice in its Inventory tab.

= Languages =

English. The plugin is ready for translation: other languages come from translate.wordpress.org, where anyone can add them.

== External services ==

This plugin works without any external service. It contacts a service only if the shop owner connects it on purpose, with the button "Connect to SOO Cloud" in WooCommerce > Cart Hold, after ticking a box that says what is sent.

**Service:** SOO Cloud, operated by Vietmoonlight Co., Ltd (Hanoi, Vietnam), under the PrestaSOO name. Address used by default: https://cloud.prestasoo.com

**Where the data is stored:** on a server in Singapore.

**What it is used for:** to measure and show the results of the holds (protected sales, Second Chance). Only if the owner turns on a second choice, it also answers the browsers of shoppers who wait for an item, so they do not load your server.

**What is sent, and when:**

* When you connect: the address of your site and the plugin version. The owner ticks a box first.
* While connected, from the shop server, each time a hold starts, changes or ends, a shopper finds an item held, or the stock of a held product changes: a pseudonymous shopper id, the product id, the number of units, the times, the stock level, and, when a hold became an order, the value of the held items (price without tax times units). These events show which items are held and how many.
* The shopper id is a one-way hash made in your shop. It stays the same for the same shopper in your shop, so it can link the actions of that shopper. Treat it as personal data. It is not an email address, a name or an account number.
* Only if the owner turns on "Let the browsers of waiting shoppers ask SOO Cloud directly" (off by default): only the browser of a shopper who is actively waiting on a currently held item sends the shop id and the product id to SOO Cloud, to ask whether the item is free. Browsers viewing unheld or unguarded products do not contact SOO Cloud. No cookie is sent to SOO Cloud. SOO Cloud and its network provider, Cloudflare, receive the IP address of the waiting shopper, as any website does. SOO Cloud uses it only in memory, to limit abuse, and does not store it.
* Once connected, the shop asks SOO Cloud for its plan (the shop id, signed). Nothing about shoppers is sent for this.
* Only if the owner turns on the fair queue (Pro plan, and the browser choice above): before the shop takes a hold for an item that shoppers waited for, it asks SOO Cloud whose turn it is (the product id and the pseudonymous shopper id, signed). The page of a waiting shopper asks SOO Cloud for its place in line (the shop id, the product id, the pseudonymous shopper id and a signature made by the shop). No cookie is used. SOO Cloud keeps the turns for 30 days. The IP address is handled as described above.
* Never sent: names, email addresses, postal addresses, phone numbers, payment data. Apart from the data above (the held product, its units and the value of the held items), nothing about the cart is sent.

**Your shoppers:** the choice of the shop owner to connect does not replace information to shoppers. Tell your shoppers about SOO Cloud in your privacy policy. The plugin adds suggested text for it under Settings > Privacy. Whether the law that applies to you asks for more, for example consent, is a legal question for you.

**Control:** the button "Disconnect and delete my data at SOO Cloud" stops all sending and asks SOO Cloud to delete everything about your shop (note: disconnecting does not automatically cancel an active Pro subscription in Paddle; cancel paid plans via your Paddle receipt email). Deleting the plugin also asks SOO Cloud to delete your shop data (if SOO Cloud is unreachable at that moment, write to addons@prestasoo.com). Data is kept at most 30 days for shoppers who waited, 90 days for ended holds.

**Terms of use and privacy policy:** https://cloud.prestasoo.com/terms and https://cloud.prestasoo.com/privacy

== Installation ==

1. Upload the plugin and activate it. WooCommerce must be active.
2. Go to WooCommerce > Cart Hold and check the settings.
3. Add a low-stock item to a cart in one browser, and open the product in another browser.

== Frequently Asked Questions ==

= Does it change my stock numbers? =

No. Holds are stored in a separate table. WooCommerce reduces the stock itself when an order is created, as it always did.

= Do I need an account or a subscription? =

No. Holding stock, the countdown and the alert on the page work without any account. SOO Cloud is optional.

= What happens when a hold ends and the shopper still has the item in the cart? =

If nobody else wants the unit, the hold is taken again at once, without a message. If another shopper has it now, the item is removed from the classic cart with a message, and the block cart and checkout show an error until the shopper removes it.

= Does it work with page cache plugins? =

Yes. The page HTML is the same for every visitor. Status calls to your shop send "no-store" headers; visitors who neither hold an item nor wait on a held item receive no WooCommerce session cookie from this plugin.

= How many shoppers can wait for one item? =

A waiting shopper makes one small call every 5 seconds or more, and a full call once a minute. On a small test server (2 CPU cores, no opcache) the small call handled about 215 requests per second, which is more than 1,000 waiting shoppers. If you connect to SOO Cloud and also turn on "Let the browsers of waiting shoppers ask SOO Cloud directly", waiting shoppers do not call your server at all (except a full call once a minute).

= Which items are held? =

Items that manage stock, with backorders off. By default only low-stock items are held (5 or fewer). You can hold all such items, or only the items you mark.

= Can one shopper hold everything? =

By default, one shopper can hold at most 2 units of any guarded item (and anonymous IPs are rate-limited per hour). You can change "Most units one shopper can hold" under WooCommerce > Cart Hold (set to 1 for strict single-unit drops, or 0 for no limit).

= What data does it store in my shop? =

A pseudonymous shopper id (a hash), the units held and the times. Rows are deleted after 90 days, and everything is removed when you delete the plugin.

= Does it send emails? =

No.

== Screenshots ==

1. The shopper who finds the last item held sees a countdown, and the add button is off.
2. The alert "It's free now!" with the Add to cart now button.
3. The cart shows how long the items are reserved.
4. Results (with the optional SOO Cloud numbers) and settings.

== Changelog ==

= 0.4.1 =
* Fix: sold-out products (stock 0 after an order completes) now report `soldout` and never trigger a false "It's free now!" alert or Fair Queue turn; stock reductions after order completion are also pushed to SOO Cloud for recently held products.
* Fix: when "browsers ask SOO Cloud directly" is enabled, only browsers actively waiting on a currently held item call SOO Cloud (unguarded and open products stop polling and never contact SOO Cloud), and Cloudflare edge caching on `/v1/light` is no longer bypassed by a cache-buster.
* Security: waiting-shopper registration and Fair Queue tokens now require an established WooCommerce session cookie, short-lived 15-minute signed expiry, and per-IP rate limits; variation status checks validate parent product ownership and publish status; all frontend notice rendering uses DOM APIs instead of `innerHTML`.
* Changed: default `max_per_shopper` for new installs is now `2` (instead of unlimited) with an hourly per-IP new-hold limit for anonymous visitors; Fair Queue gate now enforces a real 400 ms cURL timeout (`CURLOPT_TIMEOUT_MS`); added `litespeed_finish_request()` support, outbox batch claiming (`BATCH = 100`), Shop Manager settings capability, `GET_LOCK` capability notice, and active Paddle subscription warning on disconnect.

= 0.4.0 =
* New: the fair queue, the first feature of the Pro plan of SOO Cloud. The first shopper in line has a short turn when an item becomes free. Shoppers see their place in line. Off by default, and only for shops on the Pro plan that also turned on the browser choice.
* New: the plan of the shop and a 14-day free trial option (no card required, once per shop address) are shown in WooCommerce > Cart Hold.
* Safe fallback: the fair queue never blocks when SOO Cloud is slow or down (fail open), and the local lock still decides last, so it cannot cause overselling.
* Fix: uninstalling the plugin now also removes all plugin transients cleanly.

= 0.3.2 =
* Changed: WooCommerce is now a declared requirement ("Requires Plugins"). Translation files and the textdomain loading call were removed: translations come from translate.wordpress.org.
* Changed: saving the per-product choice also checks that the user can edit that product.

= 0.3.1 =
* Fix: while another shopper holds an item, the whole page no longer takes the colors of the "held" box (it changed the page background and the text color).
* Changed: the browsers of waiting shoppers contact SOO Cloud only if the owner turns that on, after connecting. It is off by default.
* Changed: the texts about the data sent are more exact (the shopper id is pseudonymous, the held items are named, the IP address is mentioned). The suggested privacy text now says when the shop is connected.

= 0.3.0 =
* New: optional connection to SOO Cloud (results for protected sales and Second Chance, lighter load for waiting shoppers). Off until the owner connects.
* New: events are queued locally and sent later when SOO Cloud is down; checkout never waits for it.
* New: disconnecting, or deleting the plugin, deletes the shop's data at SOO Cloud.
* Changed: the local "Second Chance" numbers moved to SOO Cloud. The alert on the page works without it.
* Fix: cleanup of ended holds no longer causes database deadlocks under heavy load.

= 0.2.0 =
* Holds are taken inside the add-to-cart check, under a lock per product. Fixes a race with many shoppers at once.
* Holds follow a guest who logs in. Variable products. Quantity changes, limit per shopper, product choice.
* Light status call for waiting shoppers. Translations: French, Spanish, Italian, Polish, German.

= 0.1.0 =
* First prototype.

== Upgrade Notice ==

= 0.4.1 =
Security, accuracy, and performance hardening for cart holds, SOO Cloud polling, and Fair Queue. Recommended for all users.

= 0.4.0 =
Adds the optional fair queue (SOO Cloud Pro, with a free 14-day trial). Off by default; nothing changes unless you enable it.

= 0.3.0 =
Optional SOO Cloud connection. Nothing is sent unless you connect.
