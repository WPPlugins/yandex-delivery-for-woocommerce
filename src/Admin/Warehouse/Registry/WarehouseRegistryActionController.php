<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use DomainException;
use InvalidArgumentException;
use Throwable;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Dropoff\Endpoint\MerchantDropoffEndpoint;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\Form\WarehouseForm;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Dropoff\MerchantDropoffReadinessResult;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\ManageWarehouse;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Manage\WarehouseManagementException;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Sync\SyncWarehouses;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\WarehouseRepository;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/** Guarded single-action adapter over the canonical warehouse services. */
final class WarehouseRegistryActionController
{
    public const CAPABILITY = 'manage_woocommerce';
    public const NONCE_ACTION = 'yandex_delivery_warehouse_registry';

    /** @var AdminMutationGuard */ private $guard;
    /** @var WarehouseRepository */ private $warehouses;
    /** @var ManageWarehouse */ private $manager;
    /** @var SyncWarehouses */ private $sync;
    /** @var WarehouseRegistryReader */ private $reader;
    /** @var MerchantDropoffEndpoint|null */ private $dropoff;
    /** @var callable(bool):void|null */ private $saveAutoSync;

    public function __construct(
        AdminMutationGuard $guard,
        WarehouseRepository $warehouses,
        ManageWarehouse $manager,
        SyncWarehouses $sync,
        WarehouseRegistryReader $reader,
        ?MerchantDropoffEndpoint $dropoff = null,
        ?callable $saveAutoSync = null
    ) {
        $this->guard = $guard;
        $this->warehouses = $warehouses;
        $this->manager = $manager;
        $this->sync = $sync;
        $this->reader = $reader;
        $this->dropoff = $dropoff;
        $this->saveAutoSync = $saveAutoSync;
    }

    /** @param array<string,mixed> $request */
    public function execute(array $request): WarehouseRegistryActionResult
    {
        $access = $this->guard->authorize(self::CAPABILITY, self::NONCE_ACTION, $request['nonce'] ?? null);
        if ($access->isDenied()) {
            return new WarehouseRegistryActionResult(false, false, 'forbidden', null);
        }

        try {
            $operation = $this->requiredString($request, 'operation', 32);
            if ('save_auto_sync' === $operation) {
                $enabled = $request['auto_sync'] ?? '0';
                if (null === $this->saveAutoSync || ! in_array($enabled, [ '0', '1' ], true)) {
                    throw new InvalidArgumentException('Warehouse automatic synchronization setting is invalid.');
                }
                ($this->saveAutoSync)('1' === $enabled);
                return new WarehouseRegistryActionResult(true, true, null, null);
            }
            if ('sync' === $operation) {
                $this->sync->sync();

                return new WarehouseRegistryActionResult(true, true, null, null);
            }

            $stationId = $this->requiredString($request, 'station_id', 191);
            if ('revalidate_dropoff' === $operation) {
                return $this->revalidateDropoff($stationId);
            }
            if ('set_default' === $operation) {
                $this->manager->setDefault($stationId);
            } elseif ('activate' === $operation) {
                $this->manager->activate($stationId);
            } elseif ('deactivate' === $operation) {
                $this->manager->deactivate(
                    $stationId,
                    $this->optionalString($request, 'replacement_station_id', 191),
                );
            } elseif ('delete' === $operation) {
                $this->manager->delete(
                    $stationId,
                    $this->optionalString($request, 'replacement_station_id', 191),
                );
            } elseif ('update' === $operation) {
                $this->update($stationId, $request);
            } else {
                return new WarehouseRegistryActionResult(true, false, 'invalid_request', null);
            }

            if ('delete' === $operation) {
                if (null !== $this->reader->find($stationId)) {
                    return new WarehouseRegistryActionResult(true, true, 'readback_failed', null);
                }

                return new WarehouseRegistryActionResult(true, true, null, null);
            }
            $row = $this->reader->find($stationId);
            if (null === $row) {
                return new WarehouseRegistryActionResult(true, true, 'readback_failed', null);
            }

            return new WarehouseRegistryActionResult(true, true, null, $row);
        } catch (WarehouseManagementException $exception) {
            return new WarehouseRegistryActionResult(true, false, $exception->getErrorCode(), null);
        } catch (InvalidArgumentException $exception) {
            return new WarehouseRegistryActionResult(true, false, 'invalid_request', null);
        } catch (DomainException $exception) {
            return new WarehouseRegistryActionResult(true, false, 'warehouse_conflict', null);
        } catch (Throwable $exception) {
            return new WarehouseRegistryActionResult(true, false, 'warehouse_request_failed', null);
        }
    }

    private function revalidateDropoff(string $stationId): WarehouseRegistryActionResult
    {
        if (null === $this->dropoff) {
            return new WarehouseRegistryActionResult(true, false, 'invalid_request', null);
        }
        $readiness = $this->dropoff->revalidate($stationId);
        $notice = [
            MerchantDropoffReadinessResult::UNASSIGNED => 'dropoff_unassigned',
            MerchantDropoffReadinessResult::READY => 'dropoff_ready',
            MerchantDropoffReadinessResult::STALE_RESET => 'dropoff_stale_reset',
            MerchantDropoffReadinessResult::TEMPORARY_FAILURE => 'dropoff_temporary_failure',
        ][ $readiness->status() ];

        return new WarehouseRegistryActionResult(
            true,
            $readiness->assignmentWasReset(),
            $notice,
            $this->reader->find($stationId),
        );
    }

    /** @param array<string,mixed> $request */
    private function update(string $stationId, array $request): void
    {
        $existing = $this->warehouses->find($stationId);
        if (! $existing instanceof Warehouse) {
            throw WarehouseManagementException::notFound();
        }
        $name = $this->requiredString($request, 'name', 255);
        if (Warehouse::PROVENANCE_MANUAL === $existing->getProvenance()) {
            $name = sanitize_text_field($name);
        }
        $sort = $request['sort'] ?? null;
        if (! is_int($sort) && (! is_string($sort) || 1 !== preg_match('/^-?[0-9]+$/D', $sort))) {
            throw new InvalidArgumentException('Warehouse sort is invalid.');
        }
        $this->manager->update(
            $stationId,
            WarehouseForm::fromRequest(
                [
                    'platform_station_id' => $stationId,
                    'name' => $name,
                    'address' => $existing->getAddress(),
                    'geo' => $existing->getGeo(),
                    'contact' => $existing->getContact(),
                    'active' => $existing->isActive(),
                    'is_default' => $existing->isDefault(),
                    'sort' => (int) $sort,
                    'dropoff_point_id' => $existing->getDropoffPointId(),
                ],
                $existing,
            ),
        );
    }

    /** @param array<string,mixed> $request */
    private function requiredString(array $request, string $key, int $maximumLength): string
    {
        $value = $this->optionalString($request, $key, $maximumLength);
        if (null === $value) {
            throw new InvalidArgumentException('A warehouse registry field is required.');
        }

        return $value;
    }

    /** @param array<string,mixed> $request */
    private function optionalString(array $request, string $key, int $maximumLength): ?string
    {
        if (! array_key_exists($key, $request) || null === $request[ $key ] || '' === $request[ $key ]) {
            return null;
        }
        if (! is_string($request[ $key ])) {
            throw new InvalidArgumentException('Warehouse registry fields must be strings.');
        }
        if ('name' !== $key && ! PlainTextIdentifier::isValid($request[$key], $maximumLength)) {
            throw new InvalidArgumentException('Warehouse registry field is invalid.');
        }
        $value = trim($request[ $key ]);
        if ('' === $value || strlen($value) > $maximumLength) {
            throw new InvalidArgumentException('Warehouse registry field length is invalid.');
        }

        return $value;
    }
}
