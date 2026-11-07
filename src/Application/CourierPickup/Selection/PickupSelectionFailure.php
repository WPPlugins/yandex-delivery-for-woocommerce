<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

use DomainException;

/** Safe, machine-readable failure without shipment or provider payload data. */
final class PickupSelectionFailure extends DomainException
{
    public const INVALID_CONTEXT = 'invalid_context';
    public const EMPTY_SELECTION = 'empty_selection';
    public const SELECTION_LIMIT = 'selection_limit';
    public const TOKEN_INVALID = 'token_invalid';
    public const TOKEN_EXPIRED = 'token_expired';
    public const TOKEN_CONTEXT_MISMATCH = 'token_context_mismatch';
    public const CANDIDATE_MISSING = 'candidate_missing';
    public const CANDIDATE_CHANGED = 'candidate_changed';
    public const DUPLICATE_CANDIDATE = 'duplicate_candidate';
    public const SHIPMENT_NOT_CONFIRMED = 'shipment_not_confirmed';
    public const SHIPMENT_IDENTITY_MISSING = 'shipment_identity_missing';
    public const WAREHOUSE_MISSING = 'warehouse_missing';
    public const WAREHOUSE_INACTIVE = 'warehouse_inactive';
    public const POLLING_MISSING = 'polling_missing';
    public const STATUS_TERMINAL = 'status_terminal';
    public const STATUS_MISSING = 'status_missing';
    public const STATUS_UNKNOWN = 'status_unknown';
    public const STATUS_NOT_READY = 'status_not_ready';
    public const CANCELLATION_PRESENT = 'cancellation_present';
    public const ACTIVE_MEMBERSHIP = 'active_membership';
    public const PHYSICAL_EVIDENCE_MISSING = 'physical_evidence_missing';
    public const SOURCE_MISMATCH = 'source_mismatch';
    public const PHYSICAL_OVERFLOW = 'physical_overflow';
    public const MIXED_WAREHOUSE = 'mixed_warehouse';

    /** @var string */
    private $reasonCode;

    public function __construct(string $reasonCode)
    {
        $this->reasonCode = $reasonCode;
        parent::__construct('Courier pickup selection is unavailable: ' . $reasonCode . '.');
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }
}
