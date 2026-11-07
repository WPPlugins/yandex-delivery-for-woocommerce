<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\Document;

use InvalidArgumentException;

/** @internal Shared validation for document request identifiers. */
final class DocumentRequestIds
{
    /** @param array<int, string> $values
     * @return array<int, string>
     */
    public static function nonEmpty(array $values, string $message): array
    {
        $values = self::optional($values, $message);
        if ([] === $values) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException($message);
        }

        return $values;
    }

    /** @param array<int, string> $values
     * @return array<int, string>
     */
    public static function optional(array $values, string $message): array
    {
        if ([] !== $values && array_keys($values) !== range(0, count($values) - 1)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
            throw new InvalidArgumentException($message);
        }

        $normalized = [];
        foreach ($values as $value) {
            if (! is_string($value) || '' === trim($value)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
                throw new InvalidArgumentException($message);
            }
            $normalized[] = trim($value);
        }

        return $normalized;
    }

    private function __construct()
    {
    }
}
