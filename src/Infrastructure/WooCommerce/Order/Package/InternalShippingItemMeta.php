<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package;

/** Exact plugin-owned shipping-item metadata hidden from WooCommerce's standard item UI. */
final class InternalShippingItemMeta
{
    public const PACKAGE_KEY                 = '_ydwc_package_key';
    public const SHIPPING_METHOD_INSTANCE_ID = '_ydwc_shipping_method_instance_id';
    public const SELECTED_RATE_ID            = '_ydwc_selected_rate_id';
    public const PACKAGE_FINGERPRINT         = '_ydwc_package_fingerprint';
    public const PREPARED_EVIDENCE           = '_ydwc_prepared_evidence_v1';
    public const PREPARED_EVIDENCE_HASH      = '_ydwc_prepared_evidence_sha256';
    public const AGGREGATE_EVIDENCE          = '_ydwc_aggregate_evidence_v1';
    public const AGGREGATE_EVIDENCE_HASH     = '_ydwc_aggregate_evidence_sha256';
    public const GROUP_FINGERPRINT           = '_ydwc_group_fingerprint';
    public const AGGREGATE_FINGERPRINT       = '_ydwc_aggregate_fingerprint';
    public const GROUP_LEG_COUNT             = '_ydwc_group_leg_count';
    public const GROUP_ROLE                  = '_ydwc_group_role';
    public const GROUP_MODE                  = '_ydwc_group_mode';
    public const CUSTOMER_COST_ALLOCATION    = '_ydwc_customer_cost_allocation';
    public const PICKUP_POINT_ID             = '_yandex_delivery_pickup_point_id';
    public const QUOTE_REFERENCE             = '_yandex_delivery_quote_reference';
    public const RATE_MINOR_UNITS            = '_yandex_delivery_rate_minor_units';

    /** @return array<int, string> */
    public static function keys(): array
    {
        return [
            self::PACKAGE_KEY,
            self::SHIPPING_METHOD_INSTANCE_ID,
            self::SELECTED_RATE_ID,
            self::PACKAGE_FINGERPRINT,
            self::PREPARED_EVIDENCE,
            self::PREPARED_EVIDENCE_HASH,
            self::AGGREGATE_EVIDENCE,
            self::AGGREGATE_EVIDENCE_HASH,
            self::GROUP_FINGERPRINT,
            self::AGGREGATE_FINGERPRINT,
            self::GROUP_LEG_COUNT,
            self::GROUP_ROLE,
            self::GROUP_MODE,
            self::CUSTOMER_COST_ALLOCATION,
            self::PICKUP_POINT_ID,
            self::QUOTE_REFERENCE,
            self::RATE_MINOR_UNITS,
        ];
    }
}
