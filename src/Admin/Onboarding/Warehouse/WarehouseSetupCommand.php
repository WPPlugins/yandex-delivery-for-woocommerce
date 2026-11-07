<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\CreateWarehouseRequest;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/** Typed warehouse mutation after transport parsing and before application dispatch. */
final class WarehouseSetupCommand
{
    public const CREATE = 'create';
    public const IMPORT = 'import';
    public const RECONCILE = 'reconcile';
    public const RETRY = 'retry';

    /** @var string */ private $operation;
    /** @var CreateWarehouseRequest|null */ private $request;
    /** @var string|null */ private $stationId;
    /** @var string|null */ private $merchantId;

    private function __construct(
        string $operation,
        ?CreateWarehouseRequest $request = null,
        ?string $stationId = null,
        ?string $merchantId = null
    ) {
        $this->operation  = $operation;
        $this->request    = $request;
        $this->stationId  = $stationId;
        $this->merchantId = $merchantId;
    }

    public static function create(CreateWarehouseRequest $request): self
    {
        return new self(self::CREATE, $request);
    }

    public static function import(string $stationId, ?string $merchantId): self
    {
        if (
            ! PlainTextIdentifier::isValid($stationId)
            || (null !== $merchantId && '' !== trim($merchantId) && ! PlainTextIdentifier::isValid($merchantId))
        ) {
            throw new InvalidArgumentException('A warehouse station ID is required.');
        }

        return new self(self::IMPORT, null, $stationId, $merchantId);
    }

    public static function reconcile(): self
    {
        return new self(self::RECONCILE);
    }

    public static function retry(CreateWarehouseRequest $request): self
    {
        return new self(self::RETRY, $request);
    }

    public function operation(): string
    {
        return $this->operation;
    }

    public function request(): CreateWarehouseRequest
    {
        if (null === $this->request) {
            throw new InvalidArgumentException('A warehouse request is unavailable for this operation.');
        }

        return $this->request;
    }

    public function stationId(): string
    {
        if (null === $this->stationId) {
            throw new InvalidArgumentException('A warehouse station ID is unavailable for this operation.');
        }

        return $this->stationId;
    }

    public function merchantId(): ?string
    {
        return $this->merchantId;
    }
}
