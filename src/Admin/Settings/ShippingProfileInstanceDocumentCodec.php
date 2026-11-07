<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Settings;

use InvalidArgumentException;

/** Strict contract for one shipping-zone instance's ownership selection. */
final class ShippingProfileInstanceDocumentCodec
{
    public const CONTRACT_VERSION = 1;
    public const MODE_INHERIT = 'inherit';
    public const MODE_OVERRIDE = 'override';

    /**
     * @param array<string, mixed>|null $dormantOverride
     * @return array<string, mixed>
     */
    public static function inheriting(?array $dormantOverride = null): array
    {
        return self::normalize([
            'profile_contract_version' => self::CONTRACT_VERSION,
            'profile_mode' => self::MODE_INHERIT,
            'profile_override' => $dormantOverride,
        ]);
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    public static function overriding(array $profile): array
    {
        return self::normalize([
            'profile_contract_version' => self::CONTRACT_VERSION,
            'profile_mode' => self::MODE_OVERRIDE,
            'profile_override' => $profile,
        ]);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function normalize(array $document): array
    {
        return self::normalizeDocument($document, true);
    }

    /**
     * Runtime parsing validates only an active override. A malformed dormant
     * value cannot become a parallel source or block the global owner.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function normalizeForResolution(array $document): array
    {
        return self::normalizeDocument($document, false);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private static function normalizeDocument(array $document, bool $validateDormant): array
    {
        $keys = [ 'profile_contract_version', 'profile_mode', 'profile_override' ];
        if (array_diff(array_keys($document), $keys) || array_diff($keys, array_keys($document))) {
            throw new InvalidArgumentException('Shipping profile instance document has an invalid shape.');
        }
        if (
            ! is_int($document['profile_contract_version'])
            || self::CONTRACT_VERSION !== $document['profile_contract_version']
        ) {
            throw new InvalidArgumentException('Shipping profile instance contract version is unsupported.');
        }
        if (
            ! is_string($document['profile_mode'])
            || ! in_array($document['profile_mode'], [ self::MODE_INHERIT, self::MODE_OVERRIDE ], true)
        ) {
            throw new InvalidArgumentException('Shipping profile instance mode is unsupported.');
        }
        if (null !== $document['profile_override'] && ! is_array($document['profile_override'])) {
            throw new InvalidArgumentException('Shipping profile instance override must be a profile or null.');
        }
        if (self::MODE_OVERRIDE === $document['profile_mode'] && null === $document['profile_override']) {
            throw new InvalidArgumentException('Override mode requires a complete delivery profile.');
        }

        $override = $document['profile_override'];
        if (null !== $override && ($validateDormant || self::MODE_OVERRIDE === $document['profile_mode'])) {
            $override = DeliveryProfileCodec::normalize($override);
        }

        return [
            'profile_contract_version' => self::CONTRACT_VERSION,
            'profile_mode' => $document['profile_mode'],
            'profile_override' => $override,
        ];
    }
}
