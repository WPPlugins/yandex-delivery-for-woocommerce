<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;

/**
 * Opaque core cache key assembled by an application policy.
 */
final class QuoteCacheKey
{
    private const RAW_QUOTE_NAMESPACE = 'ydwc:raw-quote:v1:';

    /** @var string */
    private $value;

    public function __construct(string $value)
    {
        if ('' === $value) {
            throw new InvalidArgumentException('Quote cache key is required.');
        }

        $this->value = $value;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    /**
     * Builds an opaque key for an unadjusted carrier quote.
     *
     * Customer, account and site are intentionally separate values. Callers cannot
     * replace them with one free-form scope and accidentally share a persistent
     * cache entry between customers or WordPress sites.
     */
    public static function forRawQuote(
        string $customer,
        string $account,
        string $site,
        string $contour,
        string $contractVersion,
        string $warehouse,
        string $cartPackage,
        string $point,
        string $groupRevision
    ): self {
        $dimensions = [
            'customer'         => $customer,
            'account'          => $account,
            'site'             => $site,
            'contour'          => $contour,
            'contract_version' => $contractVersion,
            'warehouse'        => $warehouse,
            'cart_package'     => $cartPackage,
            'point'            => $point,
            'group_revision'   => $groupRevision,
        ];

        foreach ($dimensions as $dimension) {
            if ('' === $dimension) {
                throw new InvalidArgumentException('Every raw quote cache key dimension is required.');
            }
        }

        $material = '';
        foreach ($dimensions as $name => $dimension) {
            $material .= strlen($name) . ':' . $name . '=' . strlen($dimension) . ':' . $dimension . ';';
        }

        return new self(self::RAW_QUOTE_NAMESPACE . hash('sha256', $material));
    }
}
