=== Kanon Connector ===
Contributors: kanonlogistics
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0-beta.1
License: GPLv2 or later

Connects a WooCommerce store to Kanon Logistics fulfillment.

== Description ==

* Setup checklist: WooCommerce, ShipStation for WooCommerce, ShipStation connection, Checkout Rates, store country, product data, updates.
* ShipStation tab: what Kanon needs to connect the store to Kanon's ShipStation account, and Checkout Rates status.
* Rate order at checkout: put the ShipStation rates in the order you want and choose which one starts selected. Off until you save an order.
* Product data check: finds products with no weight, no dimensions, no SKU, or a duplicate SKU. Runs daily in the background, with an optional weekly email.
* Stock lock: when Kanon fulfills the store, stock edits in wp-admin are ignored for Kanon-fulfilled products.
* Updates from Kanon's release repository, with automatic updates on by default.

Kanon Connector adds nothing to the storefront. At checkout it only reorders ShipStation's rates and picks the default, once you save a rate order. Orders and checkout rates go directly between the store and ShipStation, never through Kanon.

== Changelog ==

= 1.1.0 =
* Rate order at checkout (ShipStation tab): arrange ShipStation rates and choose which one starts selected. Rates are listed as the store offers them, so a new service appears on its own.

= 1.0.0 =
* First release.
