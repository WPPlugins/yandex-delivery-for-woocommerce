<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Dropoff\Endpoint;

use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffAssignment;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffReadiness;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffReadinessResult;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffSearch;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage;
use Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\LocationVariant;
use Yandex\Delivery\WooCommerce\Ports\LocationApi;

/**
 * Typed admin boundary for merchant drop-off management.
 *
 * It deliberately returns only operational point and warehouse data. Checkout
 * prices and checkout selection state have no path into this endpoint.
 */
final class MerchantDropoffEndpoint
{
    /** @var MerchantDropoffSearch */
    private $search;
    /** @var MerchantDropoffAssignment */
    private $assignment;
    /** @var MerchantDropoffReadiness|null */
    private $readiness;
    /** @var LocationApi|null */
    private $locations;

    public function __construct(
        MerchantDropoffSearch $search,
        MerchantDropoffAssignment $assignment,
        ?MerchantDropoffReadiness $readiness = null,
        ?LocationApi $locations = null
    ) {
        $this->search     = $search;
        $this->assignment = $assignment;
        $this->readiness = $readiness;
        $this->locations = $locations;
    }

    /**
     * @return array{
     *     points: array<int, array{
     *         id: string,
     *         name: string,
     *         full_address: string,
     *         latitude: float,
     *         longitude: float,
     *         type: string
     *     }>
     * }
     */
    public function search(int $geoId): array
    {
        return [ 'points' => $this->points($this->search->search($geoId)) ];
    }

    /** @return array{variants: array<int, array{geo_id: int, address: string}>} */
    public function cities(string $location): array
    {
        if (null === $this->locations) {
            throw new \LogicException('City search is unavailable.');
        }
        return ['variants' => array_map(static function (LocationVariant $variant): array {
            return ['geo_id' => $variant->getGeoId(), 'address' => $variant->getAddress()];
        }, $this->locations->detectLocations($location))];
    }

    /**
     * @return array{
     *     point: array{
     *         id: string,
     *         name: string,
     *         full_address: string,
     *         latitude: float,
     *         longitude: float,
     *         type: string
     *     }
     * }
     */
    public function resolve(string $pickupPointId): array
    {
        return [ 'point' => $this->point($this->assignment->resolvePoint($pickupPointId)) ];
    }

    /** @return array{warehouse: array{station_id: string, dropoff_point_id: string|null}} */
    public function assign(string $stationId, string $pickupPointId): array
    {
        return [ 'warehouse' => $this->warehouse($this->assignment->assign(
            $stationId,
            $pickupPointId,
        )) ];
    }

    /** @return array{warehouse: array{station_id: string, dropoff_point_id: string|null}} */
    public function reset(string $stationId): array
    {
        return [ 'warehouse' => $this->warehouse($this->assignment->reset(
            $stationId,
        )) ];
    }

    public function revalidate(string $stationId): MerchantDropoffReadinessResult
    {
        if (null === $this->readiness) {
            throw new \LogicException('Merchant drop-off readiness is unavailable.');
        }

        return $this->readiness->revalidate($stationId);
    }

    /**
     * @return array<int, array{
     *     id: string,
     *     name: string,
     *     full_address: string,
     *     latitude: float,
     *     longitude: float,
     *     type: string
     * }>
     */
    private function points(PickupPointPage $page): array
    {
        return array_map([ $this, 'point' ], $page->getPoints());
    }

    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     full_address: string,
     *     latitude: float,
     *     longitude: float,
     *     type: string
     * }
     */
    private function point(PickupPoint $point): array
    {
        return [
            'id'           => $point->getId(),
            'name'         => $point->getName(),
            'full_address' => $point->getFullAddress(),
            'latitude'     => $point->getLat(),
            'longitude'    => $point->getLong(),
            'type'         => $point->getType(),
        ];
    }

    /** @return array{station_id: string, dropoff_point_id: string|null} */
    private function warehouse(Warehouse $warehouse): array
    {
        return [
            'station_id'       => $warehouse->getPlatformStationId(),
            'dropoff_point_id' => $warehouse->getDropoffPointId(),
        ];
    }
}
