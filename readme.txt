=== Kanon Connector ===
Contributors: kanonlogistics
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later

Connects a WooCommerce store to Kanon Logistics fulfillment.

== Description ==

* Kanon Hub connection: enter the one-time code Kanon sends and approve access in WooCommerce. WooCommerce sends the key straight to Kanon; nobody copies API keys. Disconnect removes it.
* Setup checklist: WooCommerce, ShipStation for WooCommerce, ShipStation connection, Checkout Rates, store country, product data, updates.
* ShipStation tab: what Kanon needs to connect the store to Kanon's ShipStation account, and Checkout Rates status.
* Rate order at checkout: put the ShipStation rates in the order you want and choose which one starts selected. Off until you save an order.
* Product data check: finds products with no weight, no dimensions, no SKU, or a duplicate SKU. Runs daily in the background, with an optional weekly email.
* Stock lock: when Kanon fulfills the store, stock edits in wp-admin are ignored for Kanon-fulfilled products.
* Updates from Kanon's release repository, with automatic updates on by default.

Kanon Connector adds nothing to the storefront. At checkout it only reorders ShipStation's rates and picks the default, once you save a rate order. Orders and checkout rates go directly between the store and ShipStation, never through Kanon. The plugin contacts the Kanon Hub only when you connect, through WooCommerce's own approval screen; checkout never depends on it.

== Changelog ==

= 1.2.1 =
* Settings: "Kanon fulfills this store" is on for a new install. Stores that already have the plugin keep their setting.

= 1.2.0 =
* Updates: new versions install from Dashboard > Updates like any other plugin, and every download is checked against Kanon's signature before it is installed.
* Kanon Hub tab: connect to the Kanon Hub with a one-time code and WooCommerce's approval screen, see the key's last use, and disconnect.
* Kanon icon on WordPress update screens and on the Kanon page.
* Fix: the product data check stopped after the first 100 products and showed "Check running" for hours. A check that stops making progress is now cleared after 30 minutes.
* Product data: a running check shows a progress bar ("Checking products: 200 of 450"). While the page is open it checks products itself, 25 at a time, so the bar moves; the check also finishes in the background if the page is closed.
* Status: the retired Live Rates plugin is listed only while it is still active.

= 1.1.0 =
* Rate order at checkout (ShipStation tab): arrange ShipStation rates and choose which one starts selected. Rates are listed as the store offers them, so a new service appears on its own.

= 1.0.0 =
* First release.
