<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Batch;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Application exceptions are never rendered output.

use Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle\CourierPickupLifecycle;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Lifecycle\CourierPickupSlotUnavailable;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatePickupRequest;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupCompositionRepository;
use Yandex\Delivery\WooCommerce\Ports\PickupCompositionSelector;

/** Coordinates selection, frozen persistence and the aggregate provider call. */
final class PickupBatchService
{
    /** @var PickupCompositionSelector */ private $selection;
    /** @var CourierPickupCompositionRepository */ private $repository;
    /** @var CourierPickupLifecycle */ private $lifecycle;

    public function __construct(
        PickupCompositionSelector $selection,
        CourierPickupCompositionRepository $repository,
        CourierPickupLifecycle $lifecycle
    ) {
        $this->selection = $selection;
        $this->repository = $repository;
        $this->lifecycle = $lifecycle;
    }

    /** @param string[] $candidateTokens */
    public function preview(string $siteId, string $context, array $candidateTokens): PickupBatchPreview
    {
        $composition = $this->selection->compose($siteId, $context, $candidateTokens);

        return new PickupBatchPreview(
            $composition,
            $this->lifecycle->getPickupOptions($composition->stationId()),
        );
    }

    /** @param string[] $candidateTokens */
    public function create(
        string $siteId,
        string $context,
        array $candidateTokens,
        string $date,
        string $interval,
        bool $loadersRequired
    ): CourierPickup {
        $candidate = $this->selection->compose($siteId, $context, $candidateTokens);
        $composition = $candidate->toPickupComposition();
        $request = new CreatePickupRequest(
            $composition->stationId(),
            $date,
            $interval,
            $composition->volumeCubicMeters(),
            $composition->totalWeightGrams(),
            $loadersRequired,
        );
        $operatorRequestId = $this->operatorRequestId(
            $siteId,
            $composition->sha256(),
            $request,
        );
        $this->repository->reserveComposition(
            CourierPickup::start($operatorRequestId, $request),
            $composition,
        );

        try {
            return $this->lifecycle->call($operatorRequestId, $request);
        } catch (\Throwable $exception) {
            if ($exception instanceof CourierPickupSlotUnavailable) {
                $stored = $this->lifecycle->find($operatorRequestId);
                if (
                    $stored instanceof CourierPickup
                    && CourierPickupState::NEW === $stored->getState()->getValue()
                ) {
                    $this->lifecycle->cancel($operatorRequestId);
                }
            }
            throw new PickupBatchCreateFailed($operatorRequestId, $exception);
        }
    }

    private function operatorRequestId(
        string $siteId,
        string $compositionSha256,
        CreatePickupRequest $request
    ): string {
        $identity = implode("\n", [
            'p65-v1',
            $siteId,
            $compositionSha256,
            $request->getDate(),
            $request->getInterval(),
            $request->hasLoaders() ? '1' : '0',
        ]);

        return 'pickup-' . hash('sha256', $identity);
    }
}
