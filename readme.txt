=== CISISA Envíos ===
Contributors: mahgu90
Tags: shipping, mexico, shipping rates, shipping labels, envios
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Live carrier rates at checkout and shipping labels from each order for WooCommerce stores in Mexico, with your CISISA account.

== Description ==

CISISA Envíos connects your WooCommerce store with [CISISA](https://ship.cisisa.com.mx), a shipping platform for Mexico and the USA that works with the main carriers in both countries (in the USA: USPS and FedEx).

* **Live rates at checkout.** Shoppers see the available carriers with their real price and estimated days as soon as they enter their postcode. Works with the classic and the block-based checkout.
* **Your pricing rules.** Add a percentage or a fixed amount, round up, choose how many options and which carriers to show, and offer free shipping from an order amount.
* **Labels from the order.** Get rates with the full address and create the label in one click, or automatically when the order is paid. The label is charged to your CISISA balance.
* **Label, tracking and cancellation** without leaving WordPress.
* **Tracking for the shopper** in their order emails and in "My account".
* **Inventory and orders.** Connect the store in one click to bring your orders into CISISA and sync stock by SKU.
* **Test mode.** With a test key (`cis_test_…`) you get real quotes without creating real labels or charges.
* Compatible with High-Performance Order Storage (HPOS). Spanish translation included.

= En español =

Tarifas reales de paquetería en tu checkout y guías desde cada pedido, con tu cuenta de CISISA. Ajusta el precio que ve el comprador, ofrece envío gratis, genera la guía con un clic o automáticamente al pagarse el pedido, descarga la etiqueta y conecta tu inventario y tus pedidos con CISISA.

== External services ==

This plugin needs the CISISA shipping API (https://ship.cisisa.com.mx), the service where you have your account. Without it the plugin does not work. Data is sent only to that service:

* **When shipping is calculated in the cart or checkout:** the shopper's postcode, city and state, and the package weight and dimensions (and the order value, only if you turn on insurance).
* **When a label is created:** the recipient's name, address, phone and email, the package contents and, if you turn on insurance, the order value.
* **When you check your account in the settings:** your API key, to show the account name, balance and saved origin addresses.
* **When you connect inventory and orders:** you are sent to CISISA to sign in, and WooCommerce asks you to approve read and write access for CISISA to your orders and products.

CISISA terms of service: https://ship.cisisa.com.mx/terminos.php
CISISA privacy notice: https://ship.cisisa.com.mx/aviso-privacidad.php

== Installation ==

1. Install and activate the plugin (Plugins › Add New, search for "CISISA Envíos").
2. In CISISA (https://ship.cisisa.com.mx) go to Integraciones › API y MCP and create an API key.
3. In WooCommerce › CISISA Envíos paste the key, choose your origin address and save.
4. In WooCommerce › Settings › Shipping add the "CISISA Envíos" method to your Mexico shipping zone.

== Frequently Asked Questions ==

= Do I need a CISISA account? =
Yes. Rates and labels come from your CISISA account, and labels are charged to its balance. You can create the account at https://ship.cisisa.com.mx.

= Where do weight and dimensions come from? =
From each product (Shipping tab). Products without them use the default box from the plugin settings. Store units (kg, lb, cm, in) are converted automatically.

= Does it work for shipments in the USA? =
Yes. Shipments within the USA (USPS, FedEx and more) are quoted and created when your origin address is in the USA and your CISISA account has shipments outside Mexico turned on (ask CISISA support). Shipments between Mexico and the USA are not supported yet in the plugin.

= My store charges in dollars. What price do shoppers see? =
CISISA charges your balance in Mexican pesos. If your store uses another currency, the plugin shows each rate converted to your store currency with the day's exchange rate, plus your adjustment.

= Can I choose which carriers shoppers see? =
Yes. In WooCommerce › CISISA Envíos mark the carriers to offer. With none marked, every carrier with coverage is shown.

= How is inventory synced? =
Use "Connect inventory and orders" in WooCommerce › CISISA Envíos, then turn on inventory in CISISA › Integraciones. CISISA becomes the main inventory and products are matched by SKU.

= Can I get two labels for the same order? =
Only if automatic labels are on both in this plugin and in CISISA › Integraciones for the same store. The settings screen warns you when that happens; keep only one on.

== Screenshots ==

1. Carriers with their price and delivery days at checkout.
2. Order screen: get rates with the full address (the shopper's choice comes selected) and create the label.
3. Settings: API key, origin address, package, prices and labels.

== Changelog ==

= 1.2.0 =
* Shipments within the USA (USPS, FedEx and more) when your origin address is in the USA.
* Rates at checkout in your store currency when it is not Mexican pesos.
* Choose the carriers shoppers see with checkboxes.

= 1.1.0 =
* Connect inventory and orders with CISISA from WordPress.
* English source strings with bundled Spanish translation.

= 1.0.0 =
* First version.
