<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\Contour;

use InvalidArgumentException;

/** The sole remote-host allowlist. */
final class ContourRegistry
{
    public const TEST = 'test';
    public const PRODUCTION = 'production';
    /** @var array<string, Contour> */ private $contours;

    private function __construct()
    {
        $this->contours = [
            self::TEST => new Contour(self::TEST, 'https://b2b.taxi.tst.yandex.net/api/b2b/platform'),
            self::PRODUCTION => new Contour(self::PRODUCTION, 'https://b2b-authproxy.taxi.yandex.net/api/b2b/platform'),
        ];
    }
    public static function createDefault(): self
    {
        return new self();
    }
    public function has(string $name): bool
    {
        return isset($this->contours[ $name ]);
    }
    public function get(string $name): Contour
    {
        if (! $this->has($name)) {
            throw new InvalidArgumentException('Unknown API contour.');
        }
        return $this->contours[ $name ];
    }
}
