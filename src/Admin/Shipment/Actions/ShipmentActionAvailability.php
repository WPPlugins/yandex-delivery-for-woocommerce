<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Actions;

/**
 * Server-derived action set. It contains no client-provided lifecycle claims.
 */
final class ShipmentActionAvailability
{
    /** @var bool */
    private $create;

    /** @var bool */
    private $retry;

    /** @var bool */
    private $cancel;

    /** @var bool */
    private $manualActionRequired;

    /** @var bool */
    private $refresh;

    public function __construct(
        bool $create,
        bool $retry,
        bool $cancel,
        bool $manualActionRequired = false,
        bool $refresh = false
    ) {
        $this->create               = $create;
        $this->retry                = $retry;
        $this->cancel               = $cancel;
        $this->manualActionRequired = $manualActionRequired;
        $this->refresh              = $refresh;
    }

    public function canCreate(): bool
    {
        return $this->create;
    }

    public function canRetry(): bool
    {
        return $this->retry;
    }

    public function canCancel(): bool
    {
        return $this->cancel;
    }

    public function requiresManualAction(): bool
    {
        return $this->manualActionRequired;
    }

    public function canRefresh(): bool
    {
        return $this->refresh;
    }
}
