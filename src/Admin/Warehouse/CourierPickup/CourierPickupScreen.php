<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup;

use Throwable;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCandidateReport;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\ActiveCourierPickupReader;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\CourierPickupDetail;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\CourierPickupDetailReader;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/** Dedicated read-only screen for bounded plugin-created pickup history. */
final class CourierPickupScreen
{
    /** @var CourierPickupHistoryReader */ private $reader;
    /** @var CourierPickupPageRenderer */ private $renderer;
    /** @var CourierPickupHistoryQueryParser */ private $queryParser;
    /** @var callable|null */ private $candidateReport;
    /** @var CourierPickupDetailReader|null */ private $details;
    /** @var ActiveCourierPickupReader|null */ private $active;
    /** @var string|null */ private $siteId;
    /** @var ErrorLogger|null */ private $logger;
    /** @var callable|null */ private $warehouses;

    public function __construct(
        CourierPickupHistoryReader $reader,
        CourierPickupPageRenderer $renderer,
        ?CourierPickupHistoryQueryParser $queryParser = null,
        ?callable $candidateReport = null,
        ?CourierPickupDetailReader $details = null,
        ?ActiveCourierPickupReader $active = null,
        ?string $siteId = null,
        ?ErrorLogger $logger = null,
        ?callable $warehouses = null
    ) {
        $this->reader = $reader;
        $this->renderer = $renderer;
        $this->queryParser = $queryParser ?? new CourierPickupHistoryQueryParser();
        $this->candidateReport = $candidateReport;
        $this->details = $details;
        $this->active = $active;
        $this->siteId = $siteId;
        $this->logger = $logger;
        $this->warehouses = $warehouses;
    }

    /** @param array<string,mixed> $query */
    public function render(array $query): void
    {
        $notice = null;
        try {
            $filters = $this->queryParser->parse($query);
        } catch (Throwable $exception) {
            $filters = new CourierPickupHistoryFilters();
            $notice = 'invalid_filters';
        }
        try {
            $page = $this->reader->read($filters);
        } catch (Throwable $exception) {
            $this->report('admin.courier_pickup_load_failed', 'courier_pickup_load', $exception);
            $page = new CourierPickupHistoryPage([], $filters->page(), $filters->pageSize(), 0);
            $notice = 'load_failed';
        }
        $candidateReport = null;
        if (null !== $this->candidateReport) {
            try {
                $candidateReport = call_user_func($this->candidateReport);
                if (! $candidateReport instanceof PickupCandidateReport) {
                    throw new \RuntimeException('Pickup candidate report is invalid.');
                }
            } catch (Throwable $exception) {
                $this->report('admin.courier_pickup_candidates_failed', 'courier_pickup_candidates', $exception);
                $candidateReport = null;
                $notice = 'candidates_failed';
            }
        }

        $activePickups = [];
        $activeReadFailed = false;
        $detail = null;
        if (null !== $this->siteId && null !== $this->active) {
            try {
                $activePickups = $this->active->listActive($this->siteId);
                $activeStations = [];
                foreach ($activePickups as $activePickup) {
                    if (
                        ! $activePickup instanceof CourierPickupDetail
                        || isset($activeStations[ $activePickup->stationId() ])
                    ) {
                        throw new \RuntimeException('Active courier pickup list is invalid.');
                    }
                    $activeStations[ $activePickup->stationId() ] = true;
                }
            } catch (Throwable $exception) {
                $this->report('admin.courier_pickup_active_failed', 'courier_pickup_active', $exception);
                $notice = 'active_failed';
                $activePickups = [];
                $activeReadFailed = true;
            }
        }
        if (isset($query['pickup_id']) && null !== $this->siteId && null !== $this->details) {
            $pickupId = is_string($query['pickup_id']) && 1 === preg_match('/^[1-9][0-9]*$/D', $query['pickup_id'])
                ? (int) $query['pickup_id']
                : 0;
            if (1 > $pickupId) {
                $notice = 'invalid_detail';
            } else {
                try {
                    $detail = $this->details->find($this->siteId, $pickupId);
                    if (null === $detail) {
                        $notice = 'detail_missing';
                    }
                } catch (Throwable $exception) {
                    $this->report('admin.courier_pickup_detail_failed', 'courier_pickup_detail', $exception);
                    $notice = 'detail_failed';
                }
            }
        }

        $warehouses = [];
        if (null !== $this->warehouses) {
            try {
                $warehouses = call_user_func($this->warehouses);
                if (! is_array($warehouses)) {
                    throw new \RuntimeException('Courier pickup warehouse list is invalid.');
                }
                foreach ($warehouses as $warehouse) {
                    if (! $warehouse instanceof Warehouse) {
                        throw new \RuntimeException('Courier pickup warehouse row is invalid.');
                    }
                }
            } catch (Throwable $exception) {
                $this->report('admin.courier_pickup_warehouses_failed', 'courier_pickup_warehouses', $exception);
                $warehouses = [];
                if (null === $notice) {
                    $notice = 'warehouses_failed';
                }
            }
        }

        $historyPickupIds = [];
        if (null !== $this->siteId && null !== $this->details && [] !== $page->pickups()) {
            try {
                $operatorRequestIds = array_map(static function ($pickup): string {
                    return $pickup->getOperatorRequestId();
                }, $page->pickups());
                $historyPickupIds = $this->details->localPickupIds($this->siteId, $operatorRequestIds);
            } catch (Throwable $exception) {
                $this->report('admin.courier_pickup_history_links_failed', 'courier_pickup_history_links', $exception);
                $historyPickupIds = [];
                if (null === $notice) {
                    $notice = 'history_links_failed';
                }
            }
        }

        if ($activeReadFailed) {
            $candidateReport = null;
        }

        $this->renderer->render(
            $page,
            $filters,
            $notice,
            $candidateReport,
            $activePickups,
            $detail,
            $warehouses,
            $historyPickupIds,
        );
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error($code, [
                'component'    => 'admin',
                'operation'    => $operation,
                'failure_type' => get_class($failure),
            ]);
        } catch (Throwable $loggingFailure) {
        }
    }
}
