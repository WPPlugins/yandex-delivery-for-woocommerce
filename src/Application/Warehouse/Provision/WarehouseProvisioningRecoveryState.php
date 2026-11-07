<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Provision;

/** Closed, safe view of durable setup recovery state. */
final class WarehouseProvisioningRecoveryState
{
    /** @var string */ private $phase;
    /** @var string|null */ private $mode;
    /** @var string[] */ private $allowedActions;
    /** @var string|null */ private $errorCode;
    /** @var string|null */ private $configuredStationId;

    /** @param string[] $allowedActions */
    public function __construct(
        string $phase,
        ?string $mode,
        array $allowedActions,
        ?string $errorCode = null,
        ?string $configuredStationId = null
    ) {
        $this->phase = $phase;
        $this->mode = $mode;
        $this->allowedActions = array_values(array_unique($allowedActions));
        $this->errorCode = $errorCode;
        $this->configuredStationId = $configuredStationId;
    }
    public function phase(): string
    {
        return $this->phase;
    }
    public function mode(): ?string
    {
        return $this->mode;
    }
    /** @return string[] */ public function allowedActions(): array
    {
        return $this->allowedActions;
    }
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }
    public function configuredStationId(): ?string
    {
        return $this->configuredStationId;
    }
}
