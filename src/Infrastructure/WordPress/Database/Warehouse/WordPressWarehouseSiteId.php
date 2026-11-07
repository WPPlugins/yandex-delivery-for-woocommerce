<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse;

use RuntimeException;

/** Resolves the current WordPress site without silently crossing site boundaries. */
final class WordPressWarehouseSiteId
{
    /**
     * @param object $wpdb
     */
    public static function resolve($wpdb, ?string $explicitSiteId = null): string
    {
        if (null !== $explicitSiteId) {
            if ('' === $explicitSiteId) {
                throw new RuntimeException('The explicit warehouse site ID must not be empty.');
            }
            return $explicitSiteId;
        }

        if (function_exists('get_current_blog_id')) {
            return self::positiveDecimal(get_current_blog_id());
        }

        return self::positiveDecimal(is_object($wpdb) && isset($wpdb->blogid) ? $wpdb->blogid : null);
    }

    /** @param mixed $value */
    private static function positiveDecimal($value): string
    {
        if (is_int($value)) {
            if ($value > 0) {
                return (string) $value;
            }
        } elseif (is_string($value) && preg_match('/^[0-9]+$/D', $value)) {
            $canonical = ltrim($value, '0');
            if ('' !== $canonical) {
                return $canonical;
            }
        }

        throw new RuntimeException('Could not resolve a positive WordPress warehouse site ID.');
    }
}
