<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\PickupPoint;

use Generator;
use InvalidArgumentException;
use stdClass;

/** Decode points individually instead of materializing the complete provider JSON tree. */
final class PickupPointCatalogDecoder
{
    private const MAX_RECORD_BYTES = 65536;
    /** @return array{stdClass, Generator<mixed>} */
    public function decode(string $body): array
    {
        $offset = $this->whitespace($body, 0);
        $this->expect($body, $offset++, '{');
        $envelope = '{';
        $pointsStart = null;
        $pointsEnd = null;
        $separator = '';
        while (true) {
            $offset = $this->whitespace($body, $offset);
            if ('}' === ($body[$offset] ?? '')) {
                $offset++;
                break;
            }
            $this->expect($body, $offset, '"');
            $keyEnd = $this->valueEnd($body, $offset);
            $rawKey = substr($body, $offset, $keyEnd - $offset);
            $key = json_decode($rawKey, false, 512, JSON_THROW_ON_ERROR);
            $offset = $this->whitespace($body, $keyEnd);
            $this->expect($body, $offset++, ':');
            $offset = $this->whitespace($body, $offset);
            $end = $this->valueEnd($body, $offset);
            $envelope .= $separator . $rawKey . ':';
            if ('points' === $key) {
                if (null !== $pointsStart) {
                    throw new InvalidArgumentException('Duplicate catalog points.');
                }
                $this->expect($body, $offset, '[');
                $pointsStart = $offset + 1;
                $pointsEnd = $end - 1;
                $envelope .= '[]';
            } else {
                if (strlen($envelope) + $end - $offset > self::MAX_RECORD_BYTES) {
                    throw new InvalidArgumentException('Catalog metadata is too large.');
                }
                $envelope .= substr($body, $offset, $end - $offset);
            }
            $offset = $this->whitespace($body, $end);
            if (',' !== ($body[$offset] ?? '')) {
                $this->expect($body, $offset++, '}');
                break;
            }
            $offset = $this->whitespace($body, $offset + 1);
            $this->expect($body, $offset, '"');
            $separator = ',';
        }
        if ($this->whitespace($body, $offset) !== strlen($body)) {
            throw new InvalidArgumentException('Trailing catalog data.');
        }
        $payload = json_decode($envelope . '}', false, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);

        return [$payload, $this->points($body, $pointsStart, $pointsEnd)];
    }

    /** @return Generator<mixed> */
    private function points(string $body, ?int $start, ?int $end): Generator
    {
        if (null === $start || null === $end) {
            return;
        }
        $offset = $this->whitespace($body, $start);
        while ($offset < $end) {
            $valueEnd = $this->valueEnd($body, $offset);
            if ($valueEnd - $offset > self::MAX_RECORD_BYTES) {
                throw new InvalidArgumentException('Catalog point is too large.');
            }
            yield json_decode(
                substr($body, $offset, $valueEnd - $offset),
                false,
                512,
                JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR,
            );
            $offset = $this->whitespace($body, $valueEnd);
            if ($offset === $end) {
                return;
            }
            $this->expect($body, $offset++, ',');
            $offset = $this->whitespace($body, $offset);
            if ($offset >= $end) {
                throw new InvalidArgumentException('Trailing catalog comma.');
            }
        }
    }

    /** Find a JSON value boundary; json_decode validates its actual syntax. */
    private function valueEnd(string $body, int $offset): int
    {
        $stack = [];
        $quoted = false;
        $length = strlen($body);
        for ($index = $offset; $index < $length; $index++) {
            $char = $body[$index];
            if ($quoted) {
                if ('\\' === $char) {
                    $index++;
                } elseif ('"' === $char) {
                    $quoted = false;
                    if ([] === $stack) {
                        return $index + 1;
                    }
                }
                continue;
            }
            if ('"' === $char) {
                $quoted = true;
            } elseif ('{' === $char || '[' === $char) {
                $stack[] = '{' === $char ? '}' : ']';
                if (count($stack) > 512) {
                    throw new InvalidArgumentException('Catalog nesting is too deep.');
                }
            } elseif ('}' === $char || ']' === $char) {
                if ([] === $stack) {
                    return $index;
                }
                if (array_pop($stack) !== $char) {
                    throw new InvalidArgumentException('Invalid catalog nesting.');
                }
                if ([] === $stack) {
                    return $index + 1;
                }
            } elseif ([] === $stack && (',' === $char || false !== strpos(" \t\r\n", $char))) {
                return $index;
            }
        }
        throw new InvalidArgumentException('Incomplete catalog value.');
    }

    private function whitespace(string $body, int $offset): int
    {
        return $offset + strspn($body, " \t\r\n", $offset);
    }

    private function expect(string $body, int $offset, string $expected): void
    {
        if (($body[$offset] ?? '') !== $expected) {
            throw new InvalidArgumentException('Invalid catalog structure.');
        }
    }
}
