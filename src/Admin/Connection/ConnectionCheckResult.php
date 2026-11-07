<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Connection;

use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/**
 * Safe, presenter-ready result of a connection attempt.
 */
final class ConnectionCheckResult
{
    /** @var bool */
    private $successful;

    /** @var int */
    private $warehouseCount;

    /** @var string */
    private $message;

    /** @var array<int, array{station_id:string,name:string}> */
    private $warehouses;

    /** @param array<int, array{station_id:string,name:string}> $warehouses */
    private function __construct(bool $successful, int $warehouseCount, string $message, array $warehouses)
    {
        $this->successful     = $successful;
        $this->warehouseCount = $warehouseCount;
        $this->message        = $message;
        $this->warehouses     = $warehouses;
    }

    /** @param Warehouse[] $warehouses */
    public static function success(array $warehouses): self
    {
        $choices = [];
        foreach ($warehouses as $warehouse) {
            if (! $warehouse instanceof Warehouse || '' === trim((string) $warehouse->getName())) {
                continue;
            }
            $choices[] = [
                'station_id' => $warehouse->getPlatformStationId(),
                'name' => (string) $warehouse->getName(),
            ];
        }

        return new self(true, count($choices), '', $choices);
    }

    public static function failure(string $message): self
    {
        return new self(false, 0, $message, []);
    }

    public function isSuccessful(): bool
    {
        return $this->successful;
    }

    public function warehouseCount(): int
    {
        return $this->warehouseCount;
    }

    public function message(): string
    {
        return $this->message;
    }

    /** @return array<int, array{station_id:string,name:string}> */
    public function warehouses(): array
    {
        return $this->warehouses;
    }
}
