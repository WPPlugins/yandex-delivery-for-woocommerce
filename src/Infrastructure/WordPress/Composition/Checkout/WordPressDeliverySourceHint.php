<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\PackageScope;

/** Server-side extension boundary for multi-vendor source assignment. */
final class WordPressDeliverySourceHint
{
    public const FILTER = 'yandex_delivery_checkout_source_station_id';

    /** @var callable|null */
    private $filter;

    /** @param callable|null $filter Receives null, the server package and its scope. */
    public function __construct(?callable $filter = null)
    {
        $this->filter = $filter;
    }

    /** @param array<string, mixed> $serverPackage */
    public function forPackage(array $serverPackage, PackageScope $scope): ?string
    {
        if (null !== $this->filter) {
            $hint = call_user_func($this->filter, null, $serverPackage, $scope);
        } elseif (function_exists('apply_filters')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- FILTER is the prefixed yandex_delivery_checkout_source_station_id constant.
            $hint = apply_filters(self::FILTER, null, $serverPackage, $scope);
        } else {
            $hint = null;
        }

        if (null === $hint) {
            return null;
        }
        if (
            ! is_string($hint)
            || '' === trim($hint)
            || trim($hint) !== $hint
            || 1 !== preg_match('//u', $hint)
            || 191 < strlen($hint)
        ) {
            throw new InvalidArgumentException(
                'Delivery source integrations must return null or a canonical station ID.',
            );
        }

        return $hint;
    }
}
