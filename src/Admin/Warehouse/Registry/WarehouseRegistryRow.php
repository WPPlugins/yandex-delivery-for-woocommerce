<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;

/** Safe warehouse projection; contact, merchant and address evidence stay server-side. */
final class WarehouseRegistryRow
{
    /** @var string */ private $stationId;
    /** @var string */ private $name;
    /** @var bool */ private $active;
    /** @var bool */ private $default;
    /** @var int */ private $sort;
    /** @var string */ private $provenance;
    /** @var string|null */ private $dropoffPointId;
    /** @var array<int,array{station_id:string,name:string}> */ private $replacementWarehouses;

    /** @param array<int,string|array<string,mixed>> $replacementStationIds */
    public function __construct(
        string $stationId,
        string $name,
        bool $active,
        bool $default,
        int $sort,
        string $provenance,
        ?string $dropoffPointId,
        array $replacementStationIds
    ) {
        if (
            '' === trim($stationId)
            || 191 < strlen($stationId)
            || '' === trim($name)
            || 255 < strlen($name)
            || ! in_array($provenance, [ Warehouse::PROVENANCE_API, Warehouse::PROVENANCE_MANUAL ], true)
            || ($default && ! $active)
        ) {
            throw new InvalidArgumentException('Warehouse registry row is invalid.');
        }
        $replacements = [];
        foreach ($replacementStationIds as $replacement) {
            $replacementStationId = null;
            $replacementName = null;
            if (is_string($replacement)) {
                $replacementStationId = $replacement;
                $replacementName = $replacement;
            } elseif (is_array($replacement)) {
                $replacementStationId = $replacement['station_id'] ?? null;
                $replacementName = $replacement['name'] ?? null;
            }
            if (
                ! is_string($replacementStationId)
                || '' === trim($replacementStationId)
                || 191 < strlen($replacementStationId)
                || ! is_string($replacementName)
                || '' === trim($replacementName)
                || 255 < strlen($replacementName)
                || hash_equals($stationId, $replacementStationId)
            ) {
                throw new InvalidArgumentException('Warehouse replacement identity is invalid.');
            }
            $replacements[ $replacementStationId ] = [
                'station_id' => $replacementStationId,
                'name' => $replacementName,
            ];
        }

        $this->stationId = $stationId;
        $this->name = $name;
        $this->active = $active;
        $this->default = $default;
        $this->sort = $sort;
        $this->provenance = $provenance;
        $this->dropoffPointId = $dropoffPointId;
        $this->replacementWarehouses = array_values($replacements);
    }

    public function stationId(): string
    {
        return $this->stationId;
    }
    public function name(): string
    {
        return $this->name;
    }
    public function isActive(): bool
    {
        return $this->active;
    }
    public function isDefault(): bool
    {
        return $this->default;
    }
    public function sort(): int
    {
        return $this->sort;
    }
    public function provenance(): string
    {
        return $this->provenance;
    }
    public function dropoffPointId(): ?string
    {
        return $this->dropoffPointId;
    }
    /** @return string[] */
    public function replacementStationIds(): array
    {
        return array_map(static function (array $replacement): string {
            return $replacement['station_id'];
        }, $this->replacementWarehouses);
    }
    /** @return array<int,array{station_id:string,name:string}> */
    public function replacementWarehouses(): array
    {
        return $this->replacementWarehouses;
    }
    public function canUpdate(): bool
    {
        return true;
    }
    public function canActivate(): bool
    {
        return ! $this->active;
    }
    public function canSetDefault(): bool
    {
        return $this->active && ! $this->default;
    }
    public function canDeactivate(): bool
    {
        return $this->active && (! $this->default || [] !== $this->replacementWarehouses);
    }
    public function canDelete(): bool
    {
        return ! $this->default || [] !== $this->replacementWarehouses;
    }
}
