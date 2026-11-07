<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatedPickup;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatePickupRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupOption;

/** Narrow provider boundary for officially supported courier pickup actions. */
interface CourierPickupApi
{
    /** @return PickupOption[] */
    public function getPickupOptions(string $stationId): array;

    public function createPickup(CreatePickupRequest $request): CreatedPickup;

    public function cancelPickup(string $pickupId): void;

    /** @return array<string, CourierPickup> keyed by provider pickup ID */
    public function listScheduledPickups(string $stationId): array;

    public function retrievePickup(string $pickupId): CourierPickup;
}
