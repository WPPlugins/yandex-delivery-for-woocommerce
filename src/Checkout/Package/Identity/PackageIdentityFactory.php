<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Identity;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageIdentity;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/**
 * Builds repeatable identities for WooCommerce shipping packages.
 *
 * A package may carry an explicit stable key (as stores that split packages
 * normally do). When it does not, its key is derived only from a canonical
 * membership projection of the package contents. Neither PHP array positions
 * nor object handles take part in that projection.
 */
final class PackageIdentityFactory
{
    /**
     * @param array<string, mixed> $package
     * @param mixed                $shippingRate A WC_Shipping_Rate, array, or rate ID.
     */
    public function create(array $package, $shippingRate): PackageIdentity
    {
        $rate = $this->normalizeRate($shippingRate);

        return new PackageIdentity(
            new PackageScope($this->getPackageKey($package), $rate['instance_id']),
            $rate['id'],
        );
    }

    /**
     * @param array<string, mixed> $package
     */
    public function getPackageKey(array $package): string
    {
        foreach ([ 'package_key', 'key' ] as $key) {
            if (isset($package[ $key ]) && is_scalar($package[ $key ]) && '' !== (string) $package[ $key ]) {
                return (string) $package[ $key ];
            }
        }

        return 'package-' . $this->fingerprint($package);
    }

    /**
     * Hashes only the canonical membership projection, never object identity.
     *
     * @param array<string, mixed> $package
     */
    public function fingerprint(array $package): string
    {
        return hash('sha256', $this->encode($this->membershipProjection($package)));
    }

    /**
     * @param mixed $shippingRate
     * @return array{id: string, instance_id: string}
     */
    private function normalizeRate($shippingRate): array
    {
        if (is_string($shippingRate) && '' !== $shippingRate) {
            return [
                'id'          => $shippingRate,
                'instance_id' => $this->instanceIdFromRateId($shippingRate),
            ];
        }

        if (is_array($shippingRate)) {
            $id         = $shippingRate['id'] ?? null;
            $instanceId = $shippingRate['instance_id'] ?? null;
        } elseif (
            is_object($shippingRate)
            && method_exists($shippingRate, 'get_id')
            && method_exists($shippingRate, 'get_instance_id')
        ) {
            $id         = $shippingRate->get_id();
            $instanceId = $shippingRate->get_instance_id();
        } else {
            throw new InvalidArgumentException('Shipping rate must expose an ID and instance ID.');
        }

        if (! is_scalar($id) || '' === (string) $id || ! is_scalar($instanceId) || '' === (string) $instanceId) {
            throw new InvalidArgumentException('Shipping rate ID and instance ID are required.');
        }

        return [
            'id'          => (string) $id,
            'instance_id' => (string) $instanceId,
        ];
    }

    private function instanceIdFromRateId(string $rateId): string
    {
        $separator = strrpos($rateId, ':');
        if (false === $separator || strlen($rateId) - 1 === $separator) {
            throw new InvalidArgumentException('A string shipping rate ID must include its instance ID.');
        }

        return substr($rateId, $separator + 1);
    }

    /**
     * Build the exhaustive, versioned input to a derived package identity.
     *
     * @param array<string, mixed> $package
     * @return array{schema_version: int, members: array<int, array{kind: string, value: string}>}
     */
    private function membershipProjection(array $package): array
    {
        if (! isset($package['contents']) || ! is_array($package['contents']) || empty($package['contents'])) {
            throw new InvalidArgumentException('Package contents must contain identifiable members.');
        }

        $members = [];
        foreach ($package['contents'] as $cartItemKey => $line) {
            if (! is_numeric($cartItemKey) && '' !== (string) $cartItemKey) {
                $members[] = $this->member('cart_item_key', (string) $cartItemKey);
                continue;
            }

            if (! is_array($line)) {
                throw new InvalidArgumentException('Every package member must be identifiable.');
            }

            $lineKey = $this->firstNonEmptyScalar($line, [ 'cart_item_key', 'key' ]);
            if (null !== $lineKey) {
                $members[] = $this->member('cart_item_key', $lineKey);
                continue;
            }

            $productId = $this->productIdentity($line);
            if (null === $productId) {
                throw new InvalidArgumentException('Every package member must be identifiable.');
            }

            $members[] = $this->member('product_identity', $productId);
        }

        usort(
            $members,
            function (array $left, array $right): int {
                $kind = strcmp($left['kind'], $right['kind']);

                return 0 !== $kind ? $kind : strcmp($left['value'], $right['value']);
            },
        );

        return [
            'schema_version' => 1,
            'members'        => $members,
        ];
    }

    /** @return array{kind: string, value: string} */
    private function member(string $kind, string $value): array
    {
        return [
            'kind'  => $kind,
            'value' => $value,
        ];
    }

    /**
     * @param array<string, mixed> $line
     * @param array<int, string>    $keys
     */
    private function firstNonEmptyScalar(array $line, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($line[ $key ]) && is_scalar($line[ $key ]) && '' !== (string) $line[ $key ]) {
                return (string) $line[ $key ];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $line */
    private function productIdentity(array $line): ?string
    {
        $productId = $this->firstNonEmptyScalar($line, [ 'variation_id', 'product_id' ]);
        if (null !== $productId) {
            return $productId;
        }

        if (! isset($line['data']) || ! is_object($line['data']) || ! method_exists($line['data'], 'get_id')) {
            return null;
        }

        $id = $line['data']->get_id();

        return is_scalar($id) && '' !== (string) $id ? (string) $id : null;
    }

    /** @param mixed $value */
    private function encode($value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (! is_string($encoded)) {
            throw new InvalidArgumentException('Package membership projection could not be encoded.');
        }

        return $encoded;
    }
}
