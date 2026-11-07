<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Security;

/** Cleans nonce fields without transforming credentials or structured payloads. */
final class AdminNonceSanitizer
{
    /** @param array<string,mixed> $request Already unslashed POST or decoded REST data.
     * @return array<string,mixed>
     */
    public static function sanitizeRequest(array $request): array
    {
        foreach (['nonce', 'onboarding_nonce'] as $key) {
            if (array_key_exists($key, $request)) {
                $request[$key] = is_string($request[$key]) ? sanitize_text_field($request[$key]) : null;
            }
        }

        return $request;
    }
}
