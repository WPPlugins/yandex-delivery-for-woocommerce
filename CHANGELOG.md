# Changelog

## 1.0.18 — 2026-12-29

- Recalculate delivery to the selected pickup point after changing parcel dimensions, weight or contents. Review the price and delivery time before confirming. The order total stays unchanged.
- Keep manual packing when discounts or taxes change. Use default dimensions only for missing measurements.
- Check the WooCommerce logs for the reason a shipment could not be created. The order screen now explains how to activate your Yandex Delivery contract.

## 1.0.17 — 2026-12-18

- Choose or change the recipient’s pickup point from the order before creating a shipment. Review the delivery price and time before saving. The WooCommerce order total stays unchanged.

## 1.0.16 — 2026-12-01

- Choose manual or automatic shipment creation in Quick Setup or Automation. In manual mode, create the shipment from the WooCommerce order when the parcels are ready.
- Distribute order items across parcels by dragging them or using the move button. Split quantities between parcels and enter the measured dimensions and gross weight before creating the shipment.
- Limit the quantity in each parcel to the units available in the order after packing other parcels.

## 1.0.15 — 2026-11-30

- Continue a paused shipment from the WooCommerce order screen after a payment refusal. Review any changed delivery price or time window before confirming a replacement offer.
- Look up the existing shipment after an uncertain confirmation to avoid creating a duplicate.
- Retry temporary shipment status errors in the background and show when the first status is pending.

## 1.0.14 — 2026-11-28

- Show the lowest available pickup delivery price after the shopper enters a city. Compare Yandex Market pickup points, parcel lockers and partner pickup points for the current cart.
- Update the delivery price to the rate for the selected pickup point.

## 1.0.13 — 2026-11-26

- Filter pickup points and parcel lockers by type, operator and fitting room availability. The Other operators group includes 5Post.
- Compare delivery prices next to branded map pins after opening each pickup point. Prices refresh when the checkout details change.
- Keep the Classic Checkout order total in sync when WooCommerce refreshes while a shopper selects a pickup point.

## 1.0.12 — 2026-11-25

- Choose courier collection or a drop-off point in Quick Setup. Existing stores keep the drop-off point assigned to their active default pickup location.
- Create a shipment manually for a drop-off order using the point saved at checkout, including after the store changes its handoff settings.

## 1.0.11 — 2026-11-25

- Keep the pickup map and point details open while WooCommerce recalculates the order. Use the checkout address first and center the map when the selected point details would otherwise fall outside it.
- Allow 60 pickup-point searches per minute per shopper. Guests with separate WooCommerce sessions can search independently on the same IP address.

## 1.0.10 — 2026-11-23

- Round shipment weights up to whole grams and dimensions up to whole centimetres after packing. Preserve fractional metric and imperial measurements across quantities and keep previously confirmed packing plans.

## 1.0.9 — 2026-11-23

- Fix item prices and assessed values sent to Yandex Delivery when WooCommerce displays prices with zero or a different number of decimal places. RUB amounts are converted to kopecks independently of the store display settings.
- Combine items in each shipment into one shipping place by default. Stores can turn this off in their delivery profile.

## 1.0.8 — 2026-11-16

- Add opt-in combined shipping places in Quick Setup and delivery profiles: sum weights and stack each item's shortest side, preserving manual place plans and frozen orders.
- Restore desktop pickup-point search focus after the initial location loads without interrupting user navigation or opening the mobile keyboard.
- Update development tooling and pin patched transitive dependencies to address security advisories; require Node.js 22.13.0+ for development only.
- Reject malformed request identifiers, manual barcodes, bearer tokens and overflowing numeric IDs before use.
- Reject invalid settings-version and courier-loader field types without PHP warnings.
- Raise the minimum supported WordPress version to 6.2; retain PHP 7.4+ and WooCommerce 7.3.0+.
- Bind SQL table identifiers with WordPress 6.2 `%i` placeholders while retaining strict identifier validation.

## 1.0.7 — 2026-11-15

- Fix preparation and opening of shipping labels and waybills from the order screen.
- Show the carrier tracking number and tracking link in order administration; preserve existing values and update them independently when tracking details arrive later.
- Add a separate configurable WooCommerce tracking email with Russian and English HTML/plain-text templates and standard order details, without creating customer notes.
- Queue tracking notifications with duplicate-send protection and bounded retries; support HPOS and legacy order storage without backfilling emails for old tracking numbers.
- Treat an incomplete checkout address as an expected state and avoid duplicate error logs while preserving diagnostics for real failures.

## 1.0.6 — 2026-11-13

- Prefer the delivery address from checkout over browser geolocation for the pickup-point map and initial delivery estimate.
- Wait for the initial location before showing the map; use Moscow only as the final fallback and preserve saved pickup-point selections.

## 1.0.5 — 2026-11-12

- Make delivery zones inherit the global delivery profile by default so checkout labels match the global settings.
- Reset existing zone overrides once on upgrade, including pricing overrides, while preserving global settings and retaining previous zone profiles as dormant backups.
- Preserve full zone overrides explicitly enabled after this upgrade and leave existing orders unchanged.

## 1.0.4 — 2026-11-11

- Fix courier rate calculation when the street and house are entered in the second address line, including checkout forms without the first line.
- Combine both address lines for new courier quotes while preserving saved addresses and frozen delivery evidence for existing orders.

## 1.0.3 — 2026-11-10

- Simplify warehouse setup and separate active and inactive warehouses into server-filtered tabs with pagination.
- Clearly mark the warehouse selected for new shipments; activation and deactivation change only WordPress configuration.
- Reconcile the complete warehouse catalog: remove missing unused local warehouses and retain referenced sources inactive for order history.
- Preserve local activation, sort order, default warehouse and drop-off assignments across synchronization; require an active replacement before deactivating the default.
- Disable automatic warehouse synchronization by default and cancel legacy hourly jobs unless explicitly opted in.
- Refresh English and Russian interface labels and translation metadata.

## 1.0.2 — 2026-11-09

- Load warehouse drop-off points only after an explicit city selection; filter streets and house numbers inside that city.
- Bound city catalog responses and isolate their cache by city, API environment and account.
- Round drop-off picker controls, improve keyboard focus and mobile layout, and keep drop-off availability mandatory without a toggle.
- Provide English and Russian labels, including accessible search and reset controls.

## 1.0.1 — 2026-11-08

- Restore grouped Classic shipping rows through the WooCommerce shipping-template boundary.
- Project Store API shipping groups from native server rate metadata without publishing private metadata.
- Accept the current signed WooCommerce Cart-Token issuer while retaining owner and route checks.
- Hide unresolved shipping totals when the public Store API rate uses the pending-price sentinel.
- Preserve concurrent checkout session updates through the native WooCommerce shutdown save.
- Verify WordPress 7.1.4 / WooCommerce 11.2.2 / PHP 8.3 and retain WordPress 6.2 / WooCommerce 7.3.0 / PHP 7.4 compatibility, with Classic, Blocks and HPOS off/on.

## 1.0.0 — 2026-09-23

- Document delivery options, shipment management, warehouses, courier pickups and initial setup.
- Rename the Russian pickup-point type label from «Терминал» to «Постамат».

## 0.1.0 — 2026-08-11

- Add Yandex Delivery courier and pickup-point shipping to Classic and Blocks checkout.
- Add merchant shipment creation, confirmation, status, cancellation and document actions.
- Add administrator connection, warehouse, catalog and shipping-method setup flows.
- Add HPOS-compatible shipment persistence, recovery, diagnostics and safe uninstall policy.
- Add complete ru_RU localization with en_US fallback, native responsive WordPress/WooCommerce UI polish, and verified locale/visual evidence.
- Support PHP 7.4+, WordPress 6.1.1+ and WooCommerce 7.3.0+ on the fixed Classic/Blocks and HPOS off/on matrix.
