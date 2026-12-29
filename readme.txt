=== Yandex Delivery for WooCommerce ===
Tags: yandex delivery, woocommerce, shipping, pickup points, courier delivery
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 7.3.0
WC tested up to: 11.2.2
Stable tag: 1.0.18
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Yandex Delivery shipping for WooCommerce: couriers, pickup points, parcel lockers, rates and shipment management.

== Description ==

Connect your WooCommerce store to Yandex Delivery and manage delivery from WordPress.
Published by Yandex Logistics.

* Courier, pickup-point and parcel-locker delivery with shipping rates and estimated delivery times at checkout.
* Pickup-point selection on a map or in a list, with customer address search and browser geolocation.
* Warehouse creation and synchronization, shipment creation, confirmation and cancellation, shipping documents and courier pickups.
* Background shipment status updates and configurable order status transitions.
* Mapping of WooCommerce payment methods to advance payment or payment on receipt.
* Classic Checkout, Checkout Blocks, HPOS, and Russian and English interfaces.

A Yandex Delivery account and API token are required. The map uses a separate Yandex Maps browser API key.
Available services and payment on receipt depend on your Yandex Delivery account terms.

= Описание на русском =

Подключите Яндекс Доставку к магазину на WooCommerce: рассчитывайте стоимость и срок доставки, предлагайте покупателям курьерскую доставку, пункты выдачи и постаматы.
Покупатели выбирают пункт выдачи на карте или в списке. Продавец управляет складами, отправлениями, документами и заявками на забор курьером из WordPress.

Для работы нужны аккаунт Яндекс Доставки и токен API; для карты — отдельный браузерный ключ API Яндекс Карт. Доступность услуг и оплаты при получении зависит от условий аккаунта Яндекс Доставки.
Поддерживаются классическое и блочное оформление заказа, HPOS, русский и английский интерфейс.

= Support / Поддержка =

For questions about this plugin, email [yandex-delivery-wordpress@yandex-team.ru](mailto:yandex-delivery-wordpress@yandex-team.ru).
По вопросам работы модуля пишите на [yandex-delivery-wordpress@yandex-team.ru](mailto:yandex-delivery-wordpress@yandex-team.ru).
Do not include API tokens, passwords or customer personal data. Не присылайте API-токены, пароли и персональные данные покупателей.

== Installation ==

1. Under Plugins > Add New, search for Yandex Delivery for WooCommerce, install it and activate it. Alternatively, upload the release ZIP through Plugins > Add New > Upload Plugin.
2. Open Yandex Delivery > Quick Setup. Select the Production or Test environment, enter your Delivery token, then verify and save the connection.
3. To enable the pickup-point map, enter your Yandex Maps browser API key and restrict it to your store domain.
4. Under Order handoff, select a city and a drop-off point for self drop-off. For courier collection, save the method, then import or create a warehouse and select it for new shipments.
5. Add the Yandex Delivery shipping method to the required zones under WooCommerce > Settings > Shipping.
6. Configure delivery options and pickup-point filters in Delivery profile. Set product weights and dimensions, or configure fallback values.
7. In Payment methods, map each WooCommerce gateway to Paid in advance or Postpayment on receipt. For postpayment, also enable payment on receipt in Delivery profile.
8. Place a test order, check the shipping price and estimated delivery time, and create a shipment from the order screen.

== Frequently Asked Questions ==

= Which platform versions are required? =

PHP 7.4+, WordPress 6.2+ and WooCommerce 7.3.0+. Both Classic Checkout and Checkout Blocks are supported, with HPOS enabled or disabled.

Compatibility tested on WordPress 6.2 / WooCommerce 7.3.0 / PHP 7.4 and WordPress 7.1.4 / WooCommerce 11.2.2 / PHP 8.3, with Classic Checkout, Checkout Blocks and HPOS enabled or disabled.

= Where do I manage shipments and courier pickups? =

Use the WooCommerce order screen or the shipment registry. Warehouses and courier pickups have separate pages under Yandex Delivery.

= Where can I find diagnostic logs? =

Open WooCommerce > Status > Logs and select the yandex-delivery source.

== Screenshots ==

1. Configure courier delivery, pickup points and parcel lockers in the delivery profile.
2. Select a pickup point at checkout and view the delivery price and estimated delivery time.
3. View the delivery summary and create a shipment from the WooCommerce order screen.

Screenshots use a local demonstration store with synthetic customer and order data.

== External services ==

= Yandex Delivery =

This plugin uses the Yandex Delivery API to check the connection, synchronize and create warehouses, find pickup points, calculate delivery prices and estimates, create and cancel shipments, request shipping documents and courier pickups, and refresh their statuses.
After an administrator configures a Delivery API token, requests are sent from the store server when those actions are used, when checkout recalculates delivery or searches pickup points, and during configured background status and warehouse synchronization jobs.

The selected environment determines the destination:
* Production: https://b2b-authproxy.taxi.yandex.net/api/b2b/platform
* Test: https://b2b.taxi.tst.yandex.net/api/b2b/platform

Requests include the API token and operation-specific data: warehouse/station and shipment identifiers; sender and recipient addresses or coordinates; contact names, phone numbers and email addresses where required; order references, product names, quantities, prices, weights and dimensions; payment-on-receipt amounts and delivery instructions. Pickup-point searches send geographic bounds, filters and parcel requirements. Status and document requests send the relevant shipment identifiers. The test environment is also an external Yandex service; use synthetic customer data there.
The Delivery API token stays on the store server and is sent only to the selected Delivery API endpoint.

Service documentation: https://yandex.ru/support/delivery-profile/
Service terms: https://yandex.ru/legal/logistics_terms_of_use/ru/
Privacy policy: https://yandex.com/legal/confidential/en/

= Yandex Maps JavaScript API =

With a Maps browser API key configured, the browser loads the Maps API from https://api-maps.yandex.ru/2.1/ when the customer opens the pickup-point map. The checkout uses the Delivery API to calculate the pickup price for the entered city. The browser connects to Yandex Maps services for map tiles and address geocoding.
Yandex receives the browser API key, language, IP address and normal browser request metadata. Address lookup sends the delivery address or search text; displaying the map sends its visible area. Initial pickup-price estimation and map opening can request browser geolocation. If permission is granted, the location determines the pickup-point search area and map center; otherwise the customer address or Moscow is used. The resulting search area is also sent through the store server to the Delivery API.
The browser Maps key is public and should be restricted to the store domain. It is separate from the server-side Delivery API token.

Service documentation: https://yandex.com/dev/jsapi-v2-1/doc/en/
Usage conditions overview: https://yandex.com/dev/commercial/doc/en/
Service terms: https://yandex.ru/legal/maps_api/en/
Privacy policy: https://yandex.com/legal/confidential/en/

== Source code ==

JavaScript and CSS sources are included in assets/src. The build script is scripts/build-point-picker.mjs.
With Node.js 20+ and npm installed, run npm ci followed by npm run build in the plugin directory.
Dependency versions are pinned in package-lock.json. Compiled files are written to assets/build.
PHP sources and Composer manifests are also included; bundled dependencies retain their original licenses.

== License ==

Copyright (C) 2026 Yandex Logistics. Publisher: Yandex Logistics.

This plugin is distributed under the GNU General Public License, version 2 or, at your option, any later version.
See LICENSE for the complete terms. Yandex Delivery and Yandex Maps services are subject to their separate terms.

== Changelog ==

= 1.0.18 =

* Recalculate delivery to the selected pickup point after changing parcel dimensions, weight or contents. Review the price and delivery time before confirming. The order total stays unchanged.
* Keep manual packing when discounts or taxes change. Use default dimensions only for missing measurements.
* Check the WooCommerce logs for the reason a shipment could not be created. The order screen now explains how to activate your Yandex Delivery contract.

= 1.0.17 =

* Choose or change the recipient’s pickup point from the order before creating a shipment. Review the delivery price and time before saving. The WooCommerce order total stays unchanged.

= 1.0.16 =

* Choose manual or automatic shipment creation in Quick Setup or Automation. In manual mode, create the shipment from the WooCommerce order when the parcels are ready.
* Distribute order items across parcels by dragging them or using the move button. Split quantities between parcels and enter the measured dimensions and gross weight before creating the shipment.
* Limit the quantity in each parcel to the units available in the order after packing other parcels.

= 1.0.15 =

* Continue a paused shipment from the WooCommerce order screen after a payment refusal. Review any changed delivery price or time window before confirming a replacement offer.
* Look up the existing shipment after an uncertain confirmation to avoid creating a duplicate.
* Retry temporary shipment status errors in the background and show when the first status is pending.

= 1.0.14 =

* Show the lowest available pickup delivery price after the shopper enters a city.
* Update the delivery price to the rate for the selected pickup point.

= 1.0.13 =

* Filter pickup points and parcel lockers by type, operator and fitting room availability. The Other operators group includes 5Post.
* Compare delivery prices next to branded map pins after opening each pickup point. Prices refresh when the checkout details change.
* Keep the Classic Checkout order total in sync when WooCommerce refreshes while a shopper selects a pickup point.

= 1.0.12 =

* Show the pickup delivery price after the shopper enters a city. Changing the city refreshes the rate. Shoppers can choose a pickup point manually when a rate is unavailable.
* Choose courier collection or a drop-off point in Quick Setup. Existing stores keep the drop-off point assigned to their active default pickup location.
* Create a shipment manually for a drop-off order using the point saved at checkout, including after the store changes its handoff settings.

= 1.0.11 =

* Keep the pickup map and point details open while WooCommerce recalculates the order. Use the checkout address first and center the map when the selected point details would otherwise fall outside it.
* Allow 60 pickup-point searches per minute per shopper. Guests with separate WooCommerce sessions can search independently on the same IP address.

= 1.0.10 =

* Round shipment weights up to whole grams and dimensions up to whole centimetres after packing. Preserve fractional metric and imperial measurements across quantities and keep previously confirmed packing plans.

= 1.0.9 =

* Fix item prices and assessed values sent to Yandex Delivery when WooCommerce displays prices with zero or a different number of decimal places. RUB amounts are converted to kopecks independently of the store display settings.
* Combine items in each shipment into one shipping place by default. Stores can turn this off in their delivery profile.

= 1.0.8 =

* Add optional combined shipping places in Quick Setup and delivery profiles; sum weights and stack items along their shortest side, preserving manual plans and existing orders.
* Restore desktop pickup-point search focus after the initial location loads without interrupting user navigation or opening the mobile keyboard.
* Harden request identifiers, manual barcodes, tokens, numeric IDs and settings field validation.
* Require WordPress 6.2 or later and use validated SQL identifier placeholders; retain PHP 7.4 and WooCommerce 7.3.0 compatibility.

= 1.0.7 =

* Fix preparation and opening of shipping labels and waybills from the order screen.
* Show the carrier tracking number and tracking link in order administration, including tracking details received later.
* Add a configurable WooCommerce tracking email with Russian and English templates, order details and duplicate-send protection, without creating customer notes.
* Treat an incomplete checkout address as an expected state and avoid duplicate error logs while preserving diagnostics for real failures.

= 1.0.6 =

* Prefer the delivery address from checkout over browser geolocation for the pickup-point map and initial delivery estimate.
* Wait for the initial location before showing the map; use Moscow only as the final fallback and preserve saved pickup-point selections.

= 1.0.5 =

* Make delivery zones inherit the global delivery profile by default so checkout labels match the global settings.
* Reset existing zone overrides once on upgrade, including pricing overrides, while preserving global settings and keeping previous zone profiles as inactive backups.
* Preserve full zone overrides explicitly enabled after this upgrade and leave existing orders unchanged.

= 1.0.4 =

* Fix courier rate calculation when the street and house are entered in the second address line, including checkout forms without the first line.
* Combine both address lines for new courier quotes while preserving saved addresses and delivery quotes for existing orders.

= 1.0.3 =

* Simplify warehouse setup and separate active and inactive warehouses with server-side pagination.
* Clearly mark the warehouse selected for new shipments and keep activation controls local to WordPress.
* Reconcile the complete warehouse list; remove missing unused warehouses and retain referenced sources inactive for order history.
* Keep local warehouse settings across synchronization and require an active replacement before deactivating the default warehouse.
* Disable automatic warehouse synchronization by default and require explicit opt-in.
* Refresh English and Russian interface labels and improve translation metadata.

= 1.0.2 =

* Load warehouse drop-off points only after an explicit city selection; search streets and house numbers within that city.
* Bound city catalog responses and isolate their cache by city, API environment and account.
* Round drop-off picker controls, improve keyboard focus and mobile layout, and keep drop-off availability mandatory without a toggle.
* Provide English and Russian labels, including accessible search and reset controls.

= 1.0.1 =

* Fix grouped shipping in Classic Checkout and Checkout Blocks on current WooCommerce versions.
* Support the current WooCommerce Cart-Token issuer while preserving signature and checkout-owner validation.
* Keep delivery awaiting calculation from appearing as free delivery when private rate metadata is omitted.
* Preserve checkout session updates during concurrent WooCommerce requests.
* Verify compatibility with WordPress 7.1.4 and WooCommerce 11.2.2 while retaining support for WordPress 6.2, WooCommerce 7.3.0 and PHP 7.4.

= 1.0.0 =

* First public WordPress.org release.
* Courier, pickup-point and parcel-locker delivery with checkout prices and delivery estimates.
* Pickup-point selection on a map or in a list, with address search and optional browser geolocation.
* Warehouse management, shipments, shipping documents, courier pickups and background status updates.
* Warehouse drop-off point search by city or address without browser geolocation, with a five-minute catalog cache and 50 results per page.
* Classic Checkout, Checkout Blocks, HPOS, and Russian and English interfaces.
