<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Provision;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningIdentity;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningMode;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningPhase;
use Yandex\Delivery\WooCommerce\Domain\Dto\WarehouseCatalog\Provisioning\WarehouseProvisioningReservation;

/** Immutable, validated non-secret recovery binding. */
final class WarehouseProvisioningBinding
{
    /** @var string */ private $reservationId;
    /** @var string */ private $ownerToken;
    /** @var WarehouseProvisioningIdentity */ private $identity;
    /** @var string */ private $intentHash;
    /** @var string */ private $phaseHint;
    /** @var string */ private $lastReconciledAt;

    private function __construct(
        string $reservationId,
        string $ownerToken,
        WarehouseProvisioningIdentity $identity,
        string $intentHash,
        string $phaseHint,
        string $lastReconciledAt
    ) {
        if (! self::isHash($reservationId) || ! self::isHash($ownerToken) || ! self::isHash($intentHash)) {
            throw new InvalidArgumentException('Warehouse provisioning binding contains an invalid identifier.');
        }
        $allowedPhases = [
            WarehouseProvisioningPhase::PREPARED,
            WarehouseProvisioningPhase::EXECUTING,
            WarehouseProvisioningPhase::UNKNOWN,
            WarehouseProvisioningPhase::RETRY_READY,
        ];
        if (! in_array($phaseHint, $allowedPhases, true)) {
            throw new InvalidArgumentException('Warehouse provisioning binding contains an invalid phase hint.');
        }
        if (! self::isNormalizedTimestamp($lastReconciledAt)) {
            throw new InvalidArgumentException('Warehouse provisioning binding contains an invalid timestamp.');
        }

        $this->reservationId     = $reservationId;
        $this->ownerToken        = $ownerToken;
        $this->identity          = $identity;
        $this->intentHash        = $intentHash;
        $this->phaseHint         = $phaseHint;
        $this->lastReconciledAt = $lastReconciledAt;
    }

    /** @param array<string,mixed> $binding */
    public static function fromArray(array $binding): self
    {
        $keys = [
            'reservation_id',
            'owner_token',
            'mode',
            'merchant_id',
            'client_warehouse_id',
            'station_id',
            'intent_hash',
            'phase_hint',
            'last_reconciled_at',
        ];
        if (
            count($keys) !== count($binding)
            || array_diff($keys, array_keys($binding))
            || array_diff(array_keys($binding), $keys)
        ) {
            throw new InvalidArgumentException('Warehouse provisioning binding has an unsafe shape.');
        }
        if (
            ! is_string($binding['reservation_id'])
            || ! is_string($binding['owner_token'])
            || ! is_string($binding['mode'])
            || ! is_string($binding['intent_hash'])
            || ! is_string($binding['phase_hint'])
            || ! is_string($binding['last_reconciled_at'])
        ) {
            throw new InvalidArgumentException('Warehouse provisioning binding contains unsafe values.');
        }

        if (WarehouseProvisioningMode::CREATE === $binding['mode']) {
            if (
                (null !== $binding['merchant_id'] && ! is_string($binding['merchant_id']))
                || ! is_string($binding['client_warehouse_id'])
                || '' === $binding['client_warehouse_id']
                || null !== $binding['station_id']
            ) {
                throw new InvalidArgumentException('Warehouse provisioning create binding is invalid.');
            }
            $identity = WarehouseProvisioningIdentity::create($binding['merchant_id'], $binding['client_warehouse_id']);
        } elseif (WarehouseProvisioningMode::IMPORT === $binding['mode']) {
            if (
                ! is_string($binding['station_id'])
                || '' === $binding['station_id']
                || null !== $binding['client_warehouse_id']
                || (null !== $binding['merchant_id'] && ! is_string($binding['merchant_id']))
            ) {
                throw new InvalidArgumentException('Warehouse provisioning import binding is invalid.');
            }
            $identity = WarehouseProvisioningIdentity::import($binding['station_id'], $binding['merchant_id']);
        } else {
            throw new InvalidArgumentException('Warehouse provisioning binding contains an invalid mode.');
        }

        return new self(
            $binding['reservation_id'],
            $binding['owner_token'],
            $identity,
            $binding['intent_hash'],
            $binding['phase_hint'],
            $binding['last_reconciled_at'],
        );
    }

    public static function fromReservation(
        WarehouseProvisioningReservation $reservation,
        string $phaseHint,
        string $lastReconciledAt
    ): self {
        return new self(
            $reservation->reservationId(),
            $reservation->ownerToken(),
            $reservation->request()->identity(),
            $reservation->request()->intentHash(),
            $phaseHint,
            $lastReconciledAt,
        );
    }

    public function reservationId(): string
    {
        return $this->reservationId;
    }

    public function ownerToken(): string
    {
        return $this->ownerToken;
    }

    public function identity(): WarehouseProvisioningIdentity
    {
        return $this->identity;
    }

    public function mode(): string
    {
        return $this->identity->mode();
    }

    public function merchantId(): ?string
    {
        return $this->identity->merchantId();
    }

    public function clientWarehouseId(): ?string
    {
        return $this->identity->clientWarehouseId();
    }

    public function stationId(): ?string
    {
        return $this->identity->stationId();
    }

    public function intentHash(): string
    {
        return $this->intentHash;
    }

    public function phaseHint(): string
    {
        return $this->phaseHint;
    }

    public function lastReconciledAt(): string
    {
        return $this->lastReconciledAt;
    }

    /** @return array<string,string|null> */
    public function toArray(): array
    {
        return [
            'reservation_id'     => $this->reservationId,
            'owner_token'        => $this->ownerToken,
            'mode'               => $this->identity->mode(),
            'merchant_id'        => $this->identity->merchantId(),
            'client_warehouse_id' => $this->identity->clientWarehouseId(),
            'station_id'         => $this->identity->stationId(),
            'intent_hash'        => $this->intentHash,
            'phase_hint'         => $this->phaseHint,
            'last_reconciled_at' => $this->lastReconciledAt,
        ];
    }

    private static function isHash(string $value): bool
    {
        return 1 === preg_match('/^[a-f0-9]{64}$/', $value);
    }

    private static function isNormalizedTimestamp(string $timestamp): bool
    {
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $timestamp)) {
            return false;
        }
        $seconds = strtotime($timestamp);
        return false !== $seconds && $timestamp === gmdate('Y-m-d\TH:i:s\Z', $seconds);
    }
}
