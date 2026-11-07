<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\ValueObject;

use InvalidArgumentException;

/** Canonical provider status value at HTTP and persistence boundaries. */
final class ProviderStatus
{
    /** @var string */
    private $value;

    private function __construct(string $value)
    {
        $this->value = $value;
    }

    public static function fromRaw(string $value): self
    {
        $value = trim($value);
        if (1 !== preg_match('/^[A-Za-z0-9_.:-]{1,191}$/D', $value)) {
            throw new InvalidArgumentException('Provider status is invalid.');
        }

        return new self($value);
    }

    /** @param array<int, self|string> $values
     * @return self[]
     */
    public static function normalizeList(array $values, ?self $canonical = null): array
    {
        $normalized = [];
        foreach ($values as $value) {
            if ($value instanceof self) {
                $normalized[] = $value;
                continue;
            }
            if (! is_string($value)) {
                throw new InvalidArgumentException('Provider status history is invalid.');
            }
            try {
                $normalized[] = null !== $canonical && trim($value) === $canonical->value()
                    ? $canonical
                    : self::fromRaw($value);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Provider status history is invalid.');
            }
        }

        return $normalized;
    }

    /** @param self[] $values
     * @return string[]
     */
    public static function values(array $values): array
    {
        return array_map(
            static function (self $status): string {
                return $status->value();
            },
            $values,
        );
    }

    /** @param array<int, self|string> $current
     * @param array<int, self|string> $incoming
     * @return self[]
     */
    public static function mergeLists(array $current, array $incoming): array
    {
        $current  = self::normalizeList($current);
        $incoming = self::normalizeList($incoming);

        if (self::isPrefix($current, $incoming)) {
            return $incoming;
        }
        if (self::isPrefix($incoming, $current)) {
            return $current;
        }

        $common = 0;
        $limit  = min(count($current), count($incoming));
        while ($common < $limit && $current[ $common ]->value() === $incoming[ $common ]->value()) {
            ++$common;
        }

        return array_merge($current, array_slice($incoming, $common));
    }

    /** @param self[] $prefix
     * @param self[] $history
     */
    private static function isPrefix(array $prefix, array $history): bool
    {
        if (count($prefix) > count($history)) {
            return false;
        }
        foreach ($prefix as $index => $status) {
            if ($status->value() !== $history[ $index ]->value()) {
                return false;
            }
        }

        return true;
    }

    public function value(): string
    {
        return $this->value;
    }
}
