<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Warehouse\Manage;

use DomainException;

/** Stable server-side failure codes for local warehouse mutations. */
final class WarehouseManagementException extends DomainException
{
    public const WAREHOUSE_NOT_FOUND = 'warehouse_not_found';
    public const STATION_ID_MISMATCH = 'station_id_mismatch';
    public const DEFAULT_DELETE_FORBIDDEN = 'default_delete_forbidden';
    public const DEFAULT_REPLACEMENT_REQUIRED = 'default_replacement_required';
    public const WAREHOUSE_IN_USE = 'warehouse_in_use';

    /** @var string */
    private $errorCode;

    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public static function notFound(): self
    {
        return new self(self::WAREHOUSE_NOT_FOUND, 'Warehouse does not exist in this site catalog.');
    }

    public static function stationIdMismatch(): self
    {
        return new self(self::STATION_ID_MISMATCH, 'Warehouse station_id is immutable.');
    }

    public static function defaultDeleteForbidden(): self
    {
        return new self(self::DEFAULT_DELETE_FORBIDDEN, 'The default warehouse cannot be deleted.');
    }

    public static function defaultReplacementRequired(): self
    {
        return new self(
            self::DEFAULT_REPLACEMENT_REQUIRED,
            'Choose an active replacement before changing the default warehouse.',
        );
    }

    public static function inUse(): self
    {
        return new self(self::WAREHOUSE_IN_USE, 'The warehouse is referenced by an order or shipment.');
    }
}
