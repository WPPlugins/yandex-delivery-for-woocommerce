<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationRejected;
use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;

/** The only value returned by the merchant execution seam. */
final class ShipmentExecutionRuntimeResult
{
    public const COMPLETED = 'completed';
    public const MANUAL_ACTION_REQUIRED = 'manual_action_required';
    public const REJECTED = 'rejected';
    public const RETRYABLE_FAILURE = 'retryable_failure';

    /** @var string */
    private $status;
    /** @var string|null */
    private $errorCode;
    /** @var ShipmentExecutionResult|null */
    private $executionResult;

    public function __construct(
        string $status,
        ?string $errorCode = null,
        ?ShipmentExecutionResult $executionResult = null
    ) {
        if (
            ! in_array(
                $status,
                [
                    self::COMPLETED, self::MANUAL_ACTION_REQUIRED, self::REJECTED, self::RETRYABLE_FAILURE,
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException('Unknown shipment execution runtime status.');
        }
        if (
            null !== $errorCode
            && ! in_array(
                $errorCode,
                [
                    'input_rejected',
                    'state_conflict',
                    'claim_conflict',
                    'provider_failure_before_send',
                    'provider_outcome_unknown',
                    'persistence_failure',
                    'account_changed',
                    'offer_review',
                    'offer_refresh_failed',
                    'offer_terms_unavailable',
                    ...ConfirmationRejected::reasons(),
                ],
                true,
            )
        ) {
            throw new InvalidArgumentException('Unknown shipment execution runtime error code.');
        }
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->executionResult = $executionResult;
    }

    public function getStatus(): string
    {
        return $this->status;
    }
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
    public function getExecutionResult(): ?ShipmentExecutionResult
    {
        return $this->executionResult;
    }
}
