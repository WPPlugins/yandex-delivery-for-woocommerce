<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings;

use Throwable;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution\WordPressShipmentDeliveryApiProvider;

/** A recent rejection is a settings hint, never a reason to block a shipment. */
final class ContractActivation
{
    private const NOTICE = 'ydwc_contract_activation_required';

    public static function record(?string $account, bool $required): void
    {
        if (null === $account) {
            return;
        }
        try {
            if ($required) {
                set_transient(self::NOTICE, $account, 7 * 24 * 60 * 60);
            } elseif (get_transient(self::NOTICE) === $account) {
                delete_transient(self::NOTICE);
            }
        } catch (Throwable $ignored) {
            // A cache failure must not change the persisted confirmation outcome.
        }
    }

    public static function requiredForCurrentAccount(): bool
    {
        try {
            $account = get_transient(self::NOTICE);
            return is_string($account)
                && $account === (new WordPressShipmentDeliveryApiProvider())->accountFingerprint();
        } catch (Throwable $ignored) {
            return false;
        }
    }
}
