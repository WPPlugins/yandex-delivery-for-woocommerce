<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Checkout\Presentation;

use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Package\InternalShippingItemMeta;

/**
 * Finds Yandex group companion packages that must stay server-side but do not
 * need their own customer-facing WooCommerce shipping row.
 *
 * The projection is deliberately fail-open. A package is suppressible only
 * when the complete current group is present, has exactly one canonical owner
 * and every rate in the companion package is owned by this plugin.
 */
final class UnifiedGroupPackageProjector
{
    /**
     * @param array<int|string, array<string, mixed>> $packages
     * @return array<int, string>
     */
    public function suppressedPackageKeys(array $packages, string $groupFingerprint, int $legCount): array
    {
        if (
            1 >= $legCount
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $groupFingerprint)
        ) {
            return [];
        }

        $groupPackages = [];
        foreach ($packages as $key => $package) {
            if (! is_array($package)) {
                continue;
            }
            $identity = $this->packageIdentity($package);
            if (
                null === $identity
                || ! hash_equals($groupFingerprint, $identity['fingerprint'])
                || $legCount !== $identity['leg_count']
            ) {
                continue;
            }
            $groupPackages[] = [
                'key'  => (string) $key,
                'role' => $identity['role'],
            ];
        }

        if ($legCount !== count($groupPackages)) {
            return [];
        }

        $owners = array_filter(
            $groupPackages,
            static function (array $package): bool {
                return 'owner' === $package['role'];
            },
        );
        if (1 !== count($owners)) {
            return [];
        }

        $suppressed = [];
        foreach ($groupPackages as $package) {
            if ('companion' === $package['role']) {
                $suppressed[] = $package['key'];
            }
        }

        return $suppressed;
    }

    /**
     * @param array<string, mixed> $package
     * @return array{fingerprint: string, leg_count: int, role: string}|null
     */
    private function packageIdentity(array $package): ?array
    {
        $rates = $package['rates'] ?? ($package['shipping_rates'] ?? null);
        if (! is_array($rates) || [] === $rates) {
            return null;
        }

        $identity = null;
        foreach ($rates as $rate) {
            $rateIdentity = $this->rateIdentity($rate);
            if (null === $rateIdentity) {
                return null;
            }
            if (null === $identity) {
                $identity = $rateIdentity;
                continue;
            }
            if ($identity !== $rateIdentity) {
                return null;
            }
        }

        return $identity;
    }

    /**
     * @param mixed $rate
     * @return array{fingerprint: string, leg_count: int, role: string}|null
     */
    private function rateIdentity($rate): ?array
    {
        $rateId = '';
        $metadata = null;
        if (is_object($rate) && method_exists($rate, 'get_id') && method_exists($rate, 'get_meta_data')) {
            $rateId   = (string) $rate->get_id();
            $metadata = $rate->get_meta_data();
        } elseif (is_array($rate)) {
            $rateId   = is_scalar($rate['rate_id'] ?? null) ? (string) $rate['rate_id'] : '';
            $metadata = $this->storeMetadata($rate['meta_data'] ?? null);
        }
        if (
            1 !== preg_match('/^yandex_delivery_(?:courier|pickup):(?:0|[1-9][0-9]*)$/', $rateId)
            || ! is_array($metadata)
        ) {
            return null;
        }

        $fingerprint = $metadata[ InternalShippingItemMeta::GROUP_FINGERPRINT ] ?? null;
        $legCount    = $metadata[ InternalShippingItemMeta::GROUP_LEG_COUNT ] ?? null;
        $role        = $metadata[ InternalShippingItemMeta::GROUP_ROLE ] ?? null;
        $allocation  = $metadata[ InternalShippingItemMeta::CUSTOMER_COST_ALLOCATION ] ?? null;
        if (
            ! is_string($fingerprint)
            || 1 !== preg_match('/^[a-f0-9]{64}$/', $fingerprint)
            || ! is_scalar($legCount)
            || ! ctype_digit((string) $legCount)
            || 1 >= (int) $legCount
            || ! in_array($role, [ 'owner', 'companion' ], true)
            || ('owner' === $role ? 'aggregate' !== $allocation : 'zero' !== $allocation)
        ) {
            return null;
        }

        return [
            'fingerprint' => $fingerprint,
            'leg_count'   => (int) $legCount,
            'role'        => $role,
        ];
    }

    /**
     * @param mixed $metadata
     * @return array<string, mixed>|null
     */
    private function storeMetadata($metadata): ?array
    {
        if (! is_array($metadata)) {
            return null;
        }
        $result = [];
        foreach ($metadata as $entry) {
            if (
                ! is_array($entry)
                || ! is_string($entry['key'] ?? null)
                || array_key_exists($entry['key'], $result)
                || ! array_key_exists('value', $entry)
            ) {
                return null;
            }
            $result[ $entry['key'] ] = $entry['value'];
        }

        return $result;
    }
}
