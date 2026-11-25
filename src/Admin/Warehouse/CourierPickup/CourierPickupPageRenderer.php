<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Model\CourierPickupState;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCandidate;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCandidateReport;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\CourierPickupDetail;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\CourierPickupDetailMember;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\CourierPickupStateEvent;

// phpcs:disable Generic.Files.LineLength.TooLong -- Translation strings remain contiguous extraction keys.

/** Native read-only page for bounded pickup history owned by this plugin. */
final class CourierPickupPageRenderer
{
    public const PAGE_SLUG = 'yandex-delivery-pickups';

    /** @var callable(CourierPickupHistoryFilters,int):string */ private $pageUrl;

    /** @param callable(CourierPickupHistoryFilters,int):string $pageUrl */
    public function __construct(callable $pageUrl)
    {
        $this->pageUrl = $pageUrl;
    }

    /**
     * @param CourierPickupDetail[] $activePickups
     * @param Warehouse[]           $warehouses
     * @param array<string,int>     $historyPickupIds
     */
    public function render(
        CourierPickupHistoryPage $page,
        CourierPickupHistoryFilters $filters,
        ?string $noticeCode = null,
        ?PickupCandidateReport $candidateReport = null,
        array $activePickups = [],
        ?CourierPickupDetail $detail = null,
        array $warehouses = [],
        array $historyPickupIds = []
    ): void {
        $activeByStation = $this->activePickupsByStation($activePickups);
        echo '<div class="wrap ydwc-admin ydwc-pickup-registry" data-ydwc-pickup-registry>';
        echo '<h1 class="wp-heading-inline">' . esc_html__('Pickups', 'yandex-delivery-for-woocommerce') . '</h1>';
        echo '<p class="ydwc-page-description">';
        echo esc_html__('This bounded local history contains only pickups created by this plugin. Provider scheduled pickups are not merged into this list.', 'yandex-delivery-for-woocommerce');
        echo '</p>';
        $this->notice($noticeCode);
        foreach ($activePickups as $activePickup) {
            $this->activePickup(
                $activePickup,
                $warehouses,
                $detail instanceof CourierPickupDetail && $detail->pickupId() === $activePickup->pickupId(),
            );
        }
        if ($candidateReport instanceof PickupCandidateReport) {
            $this->createForm($candidateReport, $warehouses, $activeByStation, $filters);
        }
        if ($detail instanceof CourierPickupDetail && ! $this->containsPickup($activePickups, $detail->pickupId())) {
            $this->detail($detail, __('Pickup details', 'yandex-delivery-for-woocommerce'), true, $warehouses);
        }
        $this->filters($filters, $warehouses);
        $this->table($page, $filters, $warehouses, $historyPickupIds);
        $this->pagination($page, $filters);
        echo '</div>';
    }

    private function notice(?string $code): void
    {
        $messages = [
            'invalid_filters' => __('Invalid pickup history filters were reset.', 'yandex-delivery-for-woocommerce'),
            'load_failed' => __('Pickup history could not be loaded. Try again later.', 'yandex-delivery-for-woocommerce'),
            'candidates_failed' => __('Ready shipments could not be loaded. Pickup creation is temporarily unavailable.', 'yandex-delivery-for-woocommerce'),
            'active_failed' => __('Active pickups could not be loaded. Pickup creation is blocked until the page can be refreshed safely.', 'yandex-delivery-for-woocommerce'),
            'invalid_detail' => __('The pickup detail link is invalid.', 'yandex-delivery-for-woocommerce'),
            'detail_missing' => __('The requested local pickup was not found.', 'yandex-delivery-for-woocommerce'),
            'detail_failed' => __('The requested pickup details could not be loaded.', 'yandex-delivery-for-woocommerce'),
            'warehouses_failed' => __('Pickup location names could not be loaded. Pickup history remains available.', 'yandex-delivery-for-woocommerce'),
            'history_links_failed' => __('Pickup details could not be linked. Pickup history remains available.', 'yandex-delivery-for-woocommerce'),
        ];
        if (null === $code || ! isset($messages[ $code ])) {
            return;
        }
        echo '<div class="notice notice-warning inline" role="status"><p>';
        echo esc_html($messages[ $code ]) . '</p></div>';
    }

    /**
     * @param CourierPickupDetail[] $activePickups
     * @return array<string,CourierPickupDetail>
     */
    private function activePickupsByStation(array $activePickups): array
    {
        $byStation = [];
        foreach ($activePickups as $pickup) {
            if (! $pickup instanceof CourierPickupDetail || isset($byStation[ $pickup->stationId() ])) {
                throw new InvalidArgumentException('Active courier pickup list is invalid.');
            }
            $byStation[ $pickup->stationId() ] = $pickup;
        }

        return $byStation;
    }

    /** @param CourierPickupDetail[] $pickups */
    private function containsPickup(array $pickups, int $pickupId): bool
    {
        foreach ($pickups as $pickup) {
            if ($pickup->pickupId() === $pickupId) {
                return true;
            }
        }

        return false;
    }

    /** @param Warehouse[] $warehouses */
    private function activePickup(CourierPickupDetail $pickup, array $warehouses, bool $requested): void
    {
        echo '<section class="ydwc-card ydwc-pickup-active" id="';
        echo esc_attr($this->detailAnchor($pickup->pickupId())) . '" data-ydwc-merchant-panel';
        if ($requested) {
            echo ' data-ydwc-requested-pickup aria-current="true"';
        }
        echo '>';
        if ($requested) {
            echo '<p class="ydwc-pickup-active__context"><strong>';
            echo esc_html__('Pickup details', 'yandex-delivery-for-woocommerce') . '</strong></p>';
        }
        $this->detail($pickup, __('Active pickup', 'yandex-delivery-for-woocommerce'), false, $warehouses);
        $state = $pickup->state();
        if (CourierPickupState::CALL_SENT === $state) {
            echo '<div class="notice notice-warning inline"><p>';
            echo esc_html__('The create result is uncertain. Do not create or replay another pickup; review this operation manually.', 'yandex-delivery-for-woocommerce');
            echo '</p></div>';
        } elseif (CourierPickupState::CANCEL_SENT === $state) {
            echo '<div class="notice notice-warning inline"><p>';
            echo esc_html__('The cancellation result is uncertain. Refresh the known pickup; cancellation is not replayed.', 'yandex-delivery-for-woocommerce');
            echo '</p></div>';
        }
        echo '<div class="ydwc-merchant-actions">';
        if (in_array($state, [ CourierPickupState::ACTIVE, CourierPickupState::CANCEL_SENT ], true)) {
            $this->pickupAction($pickup->pickupId(), 'refresh', __('Refresh pickup', 'yandex-delivery-for-woocommerce'));
        }
        if (in_array($state, [ CourierPickupState::NEW, CourierPickupState::ACTIVE ], true)) {
            $this->pickupAction($pickup->pickupId(), 'cancel', __('Cancel pickup', 'yandex-delivery-for-woocommerce'), true);
        }
        echo '</div><div class="notice inline" data-ydwc-merchant-result role="status" tabindex="-1" hidden><p data-ydwc-merchant-message></p></div></section>';
    }

    /** @param Warehouse[] $warehouses */
    private function detail(CourierPickupDetail $pickup, string $heading, bool $section = true, array $warehouses = []): void
    {
        if ($section) {
            echo '<section class="ydwc-card ydwc-pickup-detail" id="';
            echo esc_attr($this->detailAnchor($pickup->pickupId())) . '">';
        }
        echo '<h2>' . esc_html($heading . ' #' . $pickup->pickupId()) . '</h2>';
        echo '<p><strong>' . esc_html__('Pickup location:', 'yandex-delivery-for-woocommerce') . '</strong> ';
        echo esc_html($this->warehouseLabel($pickup->stationId(), $warehouses));
        echo ' · <strong>' . esc_html__('State:', 'yandex-delivery-for-woocommerce') . '</strong> ';
        echo esc_html($this->stateLabel($pickup->state())) . '</p><p>';
        echo esc_html($pickup->scheduledDate() . ', ' . $pickup->interval()) . ' · ';
        echo esc_html(sprintf(
            /* translators: %d: number of shipments. */
            _n('%d shipment', '%d shipments', $pickup->shipmentCount(), 'yandex-delivery-for-woocommerce'),
            $pickup->shipmentCount(),
        )) . ' · ';
        echo esc_html($pickup->totalWeightGrams() . ' g; ' . $this->volumeM3($pickup->totalVolumeCubicMillimeters()) . ' m³');
        if ($pickup->hasLoaders()) {
            echo ' · ' . esc_html__('Loaders required', 'yandex-delivery-for-woocommerce');
        }
        echo '</p>';
        $this->members($pickup->members());
        $this->timeline($pickup->events());
        if ($section) {
            echo '</section>';
        }
    }

    /** @param CourierPickupDetailMember[] $members */
    private function members(array $members): void
    {
        echo '<table class="widefat striped"><caption class="screen-reader-text">';
        echo esc_html__('Frozen pickup composition', 'yandex-delivery-for-woocommerce') . '</caption><thead><tr>';
        echo '<th scope="col">' . esc_html__('Order', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Shipping item', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Frozen totals', 'yandex-delivery-for-woocommerce') . '</th></tr></thead><tbody>';
        foreach ($members as $member) {
            echo '<tr><th scope="row">#' . esc_html((string) $member->orderId()) . '</th><td>';
            echo esc_html((string) $member->shippingItemId()) . '</td><td>';
            echo esc_html($member->totalWeightGrams() . ' g; ' . $this->volumeM3($member->totalVolumeCubicMillimeters()) . ' m³');
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /** @param CourierPickupStateEvent[] $events */
    private function timeline(array $events): void
    {
        echo '<h3>' . esc_html__('Local timeline', 'yandex-delivery-for-woocommerce') . '</h3><ol class="ydwc-pickup-timeline">';
        foreach ($events as $event) {
            echo '<li><strong>' . esc_html($this->stateLabel($event->state())) . '</strong> — ';
            echo esc_html($event->createdAt()->format('Y-m-d H:i:s') . ' UTC') . '</li>';
        }
        echo '</ol>';
    }

    private function pickupAction(int $pickupId, string $operation, string $label, bool $destructive = false): void
    {
        echo '<div data-ydwc-merchant-operation="courier">';
        echo '<input type="hidden" data-ydwc-payload-field="operation" value="' . esc_attr($operation) . '">';
        echo '<input type="hidden" data-ydwc-payload-field="pickup_id" value="' . esc_attr((string) $pickupId) . '">';
        $class = $destructive ? 'button-link-delete ydwc-button-destructive' : 'button button-secondary';
        echo '<button type="button" data-ydwc-submit class="' . esc_attr($class) . '"';
        if ($destructive) {
            echo ' data-ydwc-confirm="' . esc_attr__('Cancel this pickup? This action cannot be undone.', 'yandex-delivery-for-woocommerce') . '"';
        }
        echo '>' . esc_html($label) . '</button></div>';
    }

    /**
     * @param Warehouse[]                       $warehouses
     * @param array<string,CourierPickupDetail> $activeByStation
     */
    private function createForm(
        PickupCandidateReport $report,
        array $warehouses,
        array $activeByStation,
        CourierPickupHistoryFilters $filters
    ): void {
        echo '<section class="ydwc-card ydwc-pickup-create" data-ydwc-merchant-panel>';
        echo '<h2>' . esc_html__('Create pickup', 'yandex-delivery-for-woocommerce') . '</h2>';
        echo '<div id="ydwc-pickup-warehouse-help"><p>';
        echo esc_html__('A courier pickup is created in four steps:', 'yandex-delivery-for-woocommerce');
        echo '</p><ol class="ydwc-pickup-create__steps"><li>';
        echo esc_html__('Choose where the courier should collect the orders.', 'yandex-delivery-for-woocommerce');
        echo '</li><li>';
        echo esc_html__('Select ready shipments assigned to that pickup location.', 'yandex-delivery-for-woocommerce');
        echo '</li><li>';
        echo esc_html__('Load and choose an official pickup slot.', 'yandex-delivery-for-woocommerce');
        echo '</li><li>';
        echo esc_html__('Confirm the server-calculated weight and volume, then create the pickup.', 'yandex-delivery-for-woocommerce');
        echo '</li></ol><p>';
        echo esc_html__('Shipments from different pickup locations cannot be combined in one pickup.', 'yandex-delivery-for-woocommerce');
        echo '</p></div>';
        $this->blockedReasons($report->blockedReasonCounts());
        $candidates = $report->candidates();
        if ([] === $candidates) {
            echo '<p>' . esc_html__('No shipments are currently ready for pickup.', 'yandex-delivery-for-woocommerce') . '</p></section>';
            return;
        }

        $groups = [];
        foreach ($candidates as $candidate) {
            $groups[ $candidate->stationId() ][] = $candidate;
        }
        $availableStations = array_diff_key($groups, $activeByStation);
        if ([] === $availableStations) {
            echo '<p>';
            echo esc_html__('Every pickup location with ready shipments already has an active pickup.', 'yandex-delivery-for-woocommerce');
            echo '</p>';
            $this->activeWarehouseLinks($groups, $activeByStation, $filters, $warehouses);
            echo '</section>';
            return;
        }

        echo '<div data-ydwc-merchant-operation="courier" data-ydwc-pickup-batch-form>';
        echo '<p><label for="ydwc-pickup-create-warehouse"><strong>';
        echo esc_html__('Where should the courier collect these orders?', 'yandex-delivery-for-woocommerce') . '</strong></label><br>';
        echo '<select id="ydwc-pickup-create-warehouse" data-ydwc-pickup-warehouse-select ';
        echo 'aria-describedby="ydwc-pickup-warehouse-help"><option value="">';
        echo esc_html__('Choose a pickup location', 'yandex-delivery-for-woocommerce') . '</option>';
        foreach ($groups as $stationId => $stationCandidates) {
            $active = $activeByStation[ $stationId ] ?? null;
            $label = sprintf(
                /* translators: 1: warehouse name, 2: number of ready shipments. */
                _n('%1$s — %2$d ready shipment', '%1$s — %2$d ready shipments', count($stationCandidates), 'yandex-delivery-for-woocommerce'),
                $this->warehouseLabel($stationId, $warehouses),
                count($stationCandidates),
            );
            if ($active instanceof CourierPickupDetail) {
                $label .= ' — ' . sprintf(
                    /* translators: %d: local pickup numeric ID. */
                    __('active pickup #%d', 'yandex-delivery-for-woocommerce'),
                    $active->pickupId(),
                );
            }
            echo '<option value="' . esc_attr($stationId) . '"';
            echo $active instanceof CourierPickupDetail ? ' disabled="disabled"' : '';
            echo '>' . esc_html($label) . '</option>';
        }
        echo '</select></p>';
        $this->activeWarehouseLinks($groups, $activeByStation, $filters, $warehouses);
        echo '<input type="hidden" data-ydwc-payload-field="operation" value="options">';
        echo '<input type="hidden" data-ydwc-payload-field="date" value="" disabled>';
        echo '<input type="hidden" data-ydwc-payload-field="interval" value="" disabled>';
        echo '<fieldset aria-describedby="ydwc-pickup-warehouse-help" data-ydwc-pickup-candidates hidden>';
        echo '<legend>' . esc_html__('Ready shipments for the selected pickup location', 'yandex-delivery-for-woocommerce') . '</legend>';
        echo '<div class="ydwc-table-scroll"><table class="widefat striped"><thead><tr>';
        echo '<th scope="col">' . esc_html__('Select', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Order', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Pickup location', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Calculated totals', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($candidates as $candidate) {
            $this->candidateRow($candidate, $warehouses);
        }
        echo '</tbody></table></div></fieldset>';
        echo '<p data-ydwc-pickup-server-totals aria-live="polite"></p>';
        echo '<div class="ydwc-courier-fields"><label><input type="checkbox" value="1" data-ydwc-payload-field="loaders_required"> ';
        echo esc_html__('Loaders required', 'yandex-delivery-for-woocommerce') . '</label>';
        echo '<label data-ydwc-courier-slot-field hidden>' . esc_html__('Official pickup slot', 'yandex-delivery-for-woocommerce');
        echo '<select data-ydwc-courier-slot disabled></select></label></div>';
        echo '<p><button type="button" data-ydwc-submit class="button button-primary"';
        echo ' data-ydwc-options-label="' . esc_attr__('Load pickup slots', 'yandex-delivery-for-woocommerce') . '"';
        echo ' data-ydwc-call-label="' . esc_attr__('Create pickup', 'yandex-delivery-for-woocommerce') . '" disabled>';
        echo esc_html__('Load pickup slots', 'yandex-delivery-for-woocommerce') . '</button></p></div>';
        echo '<div class="notice inline" data-ydwc-merchant-result role="status" tabindex="-1" hidden><p data-ydwc-merchant-message></p></div>';
        echo '</section>';
    }

    /** @param Warehouse[] $warehouses */
    private function candidateRow(PickupCandidate $candidate, array $warehouses): void
    {
        echo '<tr data-ydwc-pickup-candidate-row data-ydwc-pickup-station="';
        echo esc_attr($candidate->stationId()) . '" hidden><td><label><span class="screen-reader-text">';
        /* translators: %d: order ID. */
        echo esc_html(sprintf(__('Select order #%d', 'yandex-delivery-for-woocommerce'), $candidate->orderId()));
        echo '</span><input type="checkbox" data-ydwc-payload-field="candidate_tokens[]" data-ydwc-pickup-station="';
        echo esc_attr($candidate->stationId()) . '" value="';
        echo esc_attr($candidate->token()) . '" disabled></label></td><th scope="row">#';
        echo esc_html((string) $candidate->orderId()) . ' / ';
        /* translators: %d: shipping item ID. */
        echo esc_html(sprintf(__('shipping item %d', 'yandex-delivery-for-woocommerce'), $candidate->shippingItemId()));
        echo '</th><td>';
        $this->warehouseCell($candidate->stationId(), $warehouses);
        echo '</td><td>';
        echo esc_html(sprintf(
            /* translators: 1: parcel weight in grams, 2: parcel volume in cubic metres. */
            __('%1$d g; %2$s m³', 'yandex-delivery-for-woocommerce'),
            $candidate->weightGrams(),
            $this->volumeM3($candidate->volumeMm3()),
        ));
        echo '</td></tr>';
    }

    /**
     * @param array<string,PickupCandidate[]>     $candidateGroups
     * @param array<string,CourierPickupDetail>   $activeByStation
     * @param Warehouse[]                         $warehouses
     */
    private function activeWarehouseLinks(
        array $candidateGroups,
        array $activeByStation,
        CourierPickupHistoryFilters $filters,
        array $warehouses
    ): void {
        foreach (array_intersect_key($activeByStation, $candidateGroups) as $pickup) {
            $url = $this->detailUrl($filters, 1, $pickup->pickupId());
            echo '<p class="description" data-ydwc-active-pickup-station="';
            echo esc_attr($pickup->stationId()) . '">';
            echo esc_html(sprintf(
                /* translators: %s: warehouse name. */
                __('Pickup creation is blocked for %s while its current pickup is active.', 'yandex-delivery-for-woocommerce'),
                $this->warehouseLabel($pickup->stationId(), $warehouses),
            ));
            if (null !== $url) {
                echo ' <a href="' . esc_url($url) . '">';
                echo esc_html(sprintf(
                    /* translators: %d: local pickup numeric ID. */
                    __('Open pickup #%d', 'yandex-delivery-for-woocommerce'),
                    $pickup->pickupId(),
                ));
                echo '</a>';
            }
            echo '</p>';
        }
    }

    /** @param array<string,int> $counts */
    private function blockedReasons(array $counts): void
    {
        if ([] === $counts) {
            return;
        }
        echo '<details class="ydwc-pickup-blocked"><summary>';
        echo esc_html__('Some shipments are not eligible', 'yandex-delivery-for-woocommerce') . '</summary><ul>';
        foreach ($counts as $reason => $count) {
            echo '<li>' . esc_html(sprintf('%1$d — %2$s', $count, $this->blockedReasonLabel($reason))) . '</li>';
        }
        echo '</ul></details>';
    }

    private function blockedReasonLabel(string $reason): string
    {
        $physical = [ 'physical_evidence_missing', 'physical_overflow' ];
        $status = [ 'polling_missing', 'status_missing', 'status_unknown', 'status_not_ready', 'status_terminal' ];
        if (in_array($reason, $physical, true)) {
            return __('Dimensions or weight are incomplete.', 'yandex-delivery-for-woocommerce');
        }
        if (in_array($reason, $status, true)) {
            return __('Shipment is not in the ready state.', 'yandex-delivery-for-woocommerce');
        }
        if ('warehouse_inactive' === $reason || 'warehouse_missing' === $reason) {
            return __('Pickup location is unavailable.', 'yandex-delivery-for-woocommerce');
        }
        if ('source_mismatch' === $reason) {
            return __('The pickup location differs from the one saved with the shipment.', 'yandex-delivery-for-woocommerce');
        }
        if ('cancellation_present' === $reason || 'active_membership' === $reason) {
            return __('Shipment is cancelled or already included in an active pickup.', 'yandex-delivery-for-woocommerce');
        }

        return __('Shipment does not satisfy the pickup eligibility rules.', 'yandex-delivery-for-woocommerce');
    }

    private function volumeM3(int $volumeMm3): string
    {
        $whole = intdiv($volumeMm3, 1000000000);
        $fraction = $volumeMm3 % 1000000000;

        return 0 === $fraction ? (string) $whole : $whole . '.' . rtrim(str_pad((string) $fraction, 9, '0', STR_PAD_LEFT), '0');
    }

    /** @param Warehouse[] $warehouses */
    private function filters(CourierPickupHistoryFilters $filters, array $warehouses): void
    {
        echo '<form method="get" action="" class="ydwc-registry-filters ydwc-courier-history-filters">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '" />';
        echo '<label>' . esc_html__('Pickup location', 'yandex-delivery-for-woocommerce');
        if ([] === $warehouses) {
            echo '<input name="pickup_station_id" value="' . esc_attr((string) $filters->stationId()) . '" />';
        } else {
            echo '<select name="pickup_station_id"><option value="">';
            echo esc_html__('All pickup locations', 'yandex-delivery-for-woocommerce') . '</option>';
            $knownFilter = null === $filters->stationId();
            foreach ($warehouses as $warehouse) {
                $stationId = $warehouse->getPlatformStationId();
                $selected = $filters->stationId() === $stationId;
                $knownFilter = $knownFilter || $selected;
                echo '<option value="' . esc_attr($stationId) . '"' . ($selected ? ' selected="selected"' : '') . '>';
                echo esc_html($this->warehouseLabel($stationId, $warehouses)) . '</option>';
            }
            if (! $knownFilter) {
                echo '<option value="' . esc_attr((string) $filters->stationId()) . '" selected="selected">';
                echo esc_html((string) $filters->stationId()) . '</option>';
            }
            echo '</select>';
        }
        echo '</label>';
        echo '<label>' . esc_html__('Rows per page', 'yandex-delivery-for-woocommerce');
        echo '<select name="pickup_per_page">';
        foreach ([ 10, 25, 50 ] as $size) {
            echo '<option value="' . esc_attr((string) $size) . '"';
            echo $filters->pageSize() === $size ? ' selected="selected"' : '';
            echo '>' . esc_html((string) $size) . '</option>';
        }
        echo '</select></label><button class="button" type="submit">';
        echo esc_html__('Apply', 'yandex-delivery-for-woocommerce') . '</button></form>';
    }

    /**
     * @param Warehouse[]       $warehouses
     * @param array<string,int> $historyPickupIds
     */
    private function table(
        CourierPickupHistoryPage $page,
        CourierPickupHistoryFilters $filters,
        array $warehouses,
        array $historyPickupIds
    ): void {
        echo '<div class="ydwc-table-scroll"><table class="widefat fixed striped" data-ydwc-pickup-history-table>';
        echo '<caption class="screen-reader-text">' . esc_html__('Plugin-created pickups', 'yandex-delivery-for-woocommerce') . '</caption>';
        echo '<thead><tr><th scope="col">' . esc_html__('Pickup', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Pickup location', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Pickup slot', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Total volume', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('Total weight', 'yandex-delivery-for-woocommerce') . '</th>';
        echo '<th scope="col">' . esc_html__('State', 'yandex-delivery-for-woocommerce') . '</th></tr></thead><tbody>';
        if ([] === $page->pickups()) {
            echo '<tr><td colspan="6">' . esc_html__('No local pickup history.', 'yandex-delivery-for-woocommerce') . '</td></tr>';
        }
        foreach ($page->pickups() as $pickup) {
            $pickupId = $this->historyPickupId($pickup, $historyPickupIds);
            $this->row($pickup, $pickupId, $filters, $page->page(), $warehouses);
        }
        echo '</tbody></table></div>';
    }

    /** @param Warehouse[] $warehouses */
    private function row(
        CourierPickup $pickup,
        ?int $pickupId,
        CourierPickupHistoryFilters $filters,
        int $page,
        array $warehouses
    ): void {
        $request = $pickup->getRequest();
        echo '<tr';
        if (null !== $pickupId) {
            echo ' data-pickup-id="' . esc_attr((string) $pickupId) . '"';
        }
        echo '><th scope="row">';
        $url = null === $pickupId ? null : $this->detailUrl($filters, $page, $pickupId);
        if (null !== $pickupId && null !== $url) {
            echo '<a href="' . esc_url($url) . '">#' . esc_html((string) $pickupId) . '</a>';
        } else {
            echo '<span aria-hidden="true">—</span><span class="screen-reader-text">';
            echo esc_html__('Pickup details unavailable', 'yandex-delivery-for-woocommerce') . '</span>';
        }
        echo '</th><td>';
        $this->warehouseCell($pickup->getStationId(), $warehouses);
        echo '</td><td>';
        echo esc_html($request->getDate() . ', ' . $request->getInterval()) . '</td><td>';
        echo esc_html($request->getVolumeM3() . ' m³') . '</td><td>';
        echo esc_html((string) $request->getWeight() . ' g') . '</td><td>';
        echo esc_html($this->stateLabel($pickup->getState()->getValue())) . '</td></tr>';
    }

    /** @param array<string,int> $historyPickupIds */
    private function historyPickupId(CourierPickup $pickup, array $historyPickupIds): ?int
    {
        $operatorRequestId = $pickup->getOperatorRequestId();
        if (! array_key_exists($operatorRequestId, $historyPickupIds)) {
            return null;
        }
        $pickupId = $historyPickupIds[ $operatorRequestId ];
        if (! is_int($pickupId) || 1 > $pickupId) {
            throw new InvalidArgumentException('Courier pickup history local ID is invalid.');
        }

        return $pickupId;
    }

    /** @param Warehouse[] $warehouses */
    private function warehouseLabel(string $stationId, array $warehouses): string
    {
        $warehouse = $this->warehouse($stationId, $warehouses);
        if ($warehouse instanceof Warehouse) {
            $label = (string) $warehouse->getName();
            if ($warehouse->isDefault()) {
                $label .= ' — ' . __('Default', 'yandex-delivery-for-woocommerce');
            }

            return $label;
        }

        return $stationId;
    }

    /** @param Warehouse[] $warehouses */
    private function warehouseCell(string $stationId, array $warehouses): void
    {
        if (! $this->warehouse($stationId, $warehouses) instanceof Warehouse) {
            echo '<code>' . esc_html($stationId) . '</code>';
            return;
        }
        echo '<strong>' . esc_html($this->warehouseLabel($stationId, $warehouses)) . '</strong>';
        echo '<br><code>' . esc_html($stationId) . '</code>';
    }

    /** @param Warehouse[] $warehouses */
    private function warehouse(string $stationId, array $warehouses): ?Warehouse
    {
        foreach ($warehouses as $warehouse) {
            if (hash_equals($stationId, $warehouse->getPlatformStationId())) {
                return $warehouse;
            }
        }

        return null;
    }

    private function pagination(CourierPickupHistoryPage $page, CourierPickupHistoryFilters $filters): void
    {
        $pages = $page->totalPages();
        echo '<nav class="tablenav" aria-label="' . esc_attr__('Pickup history pages', 'yandex-delivery-for-woocommerce') . '">';
        echo '<span class="displaying-num">' . esc_html(sprintf(
            /* translators: %d: number of courier pickups. */
            _n('%d pickup', '%d pickups', $page->totalItems(), 'yandex-delivery-for-woocommerce'),
            $page->totalItems(),
        )) . '</span><span class="pagination-links">';
        if (1 < $page->page()) {
            $this->pageLink($filters, $page->page() - 1, '‹', __('Previous page', 'yandex-delivery-for-woocommerce'));
        }
        echo '<span class="paging-input">' . esc_html(sprintf(
            /* translators: 1: current page number, 2: total number of pages. */
            __('Page %1$d of %2$d', 'yandex-delivery-for-woocommerce'),
            $page->page(),
            max(1, $pages),
        )) . '</span>';
        if ($page->page() < $pages) {
            $this->pageLink($filters, $page->page() + 1, '›', __('Next page', 'yandex-delivery-for-woocommerce'));
        }
        echo '</span></nav>';
    }

    private function pageLink(
        CourierPickupHistoryFilters $filters,
        int $page,
        string $symbol,
        string $label
    ): void {
        $url = call_user_func($this->pageUrl, $filters, $page);
        if (! is_string($url) || ! SafeWebUrl::isSafe($url)) {
            return;
        }
        echo '<a class="button" href="' . esc_url($url) . '"><span aria-hidden="true">';
        echo esc_html($symbol) . '</span><span class="screen-reader-text">';
        echo esc_html($label) . '</span></a>';
    }

    private function detailUrl(CourierPickupHistoryFilters $filters, int $page, int $pickupId): ?string
    {
        if (1 > $page || 1 > $pickupId) {
            throw new InvalidArgumentException('Courier pickup detail link identity is invalid.');
        }
        $base = call_user_func($this->pageUrl, $filters, $page);
        if (! is_string($base) || ! SafeWebUrl::isSafe($base)) {
            return null;
        }
        $url = $base . (false === strpos($base, '?') ? '?' : '&')
            . 'pickup_id=' . rawurlencode((string) $pickupId)
            . '#' . rawurlencode($this->detailAnchor($pickupId));

        return SafeWebUrl::isSafe($url) ? $url : null;
    }

    private function detailAnchor(int $pickupId): string
    {
        if (1 > $pickupId) {
            throw new InvalidArgumentException('Courier pickup detail anchor identity is invalid.');
        }

        return 'ydwc-pickup-' . $pickupId;
    }

    private function stateLabel(string $state): string
    {
        switch ($state) {
            case CourierPickupState::NEW:
                return __('Draft', 'yandex-delivery-for-woocommerce');
            case CourierPickupState::CALL_SENT:
                return __('Create result uncertain', 'yandex-delivery-for-woocommerce');
            case CourierPickupState::ACTIVE:
                return __('Active', 'yandex-delivery-for-woocommerce');
            case CourierPickupState::CANCEL_SENT:
                return __('Cancellation result uncertain', 'yandex-delivery-for-woocommerce');
            case CourierPickupState::CANCELLED:
                return __('Cancelled', 'yandex-delivery-for-woocommerce');
            case CourierPickupState::COMPLETED:
                return __('Completed', 'yandex-delivery-for-woocommerce');
        }

        throw new InvalidArgumentException('Courier pickup state is invalid.');
    }
}
