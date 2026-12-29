<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime;

use Throwable;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Panel\ShipmentPanel;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Panel\ShipmentLabelMapper;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Workspace\OrderDeliveryWorkspace;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Workspace\OrderDeliveryLeg;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Workspace\OrderDeliveryWorkspaceReader;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup\PickupMembershipLink;
use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\{
    PickupMembership,
    PickupMembershipReader,
};
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationRecord;
use Yandex\Delivery\WooCommerce\Application\Shipment\Cancel\ShipmentCancellationStore;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\ConfirmationRejected;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\MerchantPlacePlanRuntime;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Checkout\Package\Snapshot\ResolvedPackageSnapshotCodec;
use Yandex\Delivery\WooCommerce\Domain\Dto\ResolvedPackageSnapshot;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\ContractActivationNotice;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\ShipmentConfirmationRecord;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution\ShipmentExecutionRuntime;
use Yandex\Delivery\WooCommerce\Domain\Policy\StatusPolicy;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedEvidence;
use Yandex\Delivery\WooCommerce\Ports\ShipmentRepository;

/** Read-only order-panel composition over persisted merchant state. */
final class MerchantOrderPanel
{
    /** @return array<string,array<string,bool>> */
    public static function allowedHtml(): array
    {
        $attributes = [
            'class' => true, 'id' => true, 'role' => true, 'data-*' => true,
            'aria-label' => true, 'aria-labelledby' => true, 'aria-describedby' => true, 'aria-busy' => true,
            'aria-live' => true, 'aria-atomic' => true, 'tabindex' => true, 'hidden' => true,
        ];
        $allowed = [];
        foreach (
            ['section', 'div', 'p', 'span', 'strong', 'h3', 'h4', 'h5', 'dl', 'dt', 'dd', 'ol', 'ul', 'li',
                'dialog', 'details', 'summary', 'label', 'fieldset', 'legend', 'template', 'br'] as $tag
        ) {
            $allowed[$tag] = $attributes;
        }
        $allowed['a'] = $attributes + ['href' => true, 'target' => true, 'rel' => true];
        $allowed['details']['open'] = true;
        $allowed['label']['for'] = true;
        $allowed['input'] = $attributes + [
            'type' => true, 'name' => true, 'value' => true, 'min' => true, 'max' => true,
            'step' => true, 'required' => true, 'disabled' => true, 'placeholder' => true, 'inputmode' => true,
        ];
        $allowed['button'] = $attributes + ['type' => true, 'disabled' => true];
        $allowed['select'] = $attributes + ['name' => true, 'required' => true, 'disabled' => true];
        $allowed['option'] = ['value' => true, 'selected' => true];

        return $allowed;
    }

    /** @var ShipmentRepository */ private $shipments;
    /** @var ShipmentPanel */ private $shipmentPanel;
    /** @var ShipmentStatusPollingStore */ private $shipmentStatuses;
    /** @var string */ private $siteId;
    /** @var ShipmentCancellationStore|null */ private $cancellations;
    /** @var ShipmentLabelMapper */ private $labels;
    /** @var callable|null */ private $placePlanLoader;
    /** @var PickupMembershipReader|null */ private $pickupMemberships;
    /** @var PickupMembershipLink */ private $pickupMembershipLink;
    /** @var OrderDeliveryWorkspaceReader */ private $workspaceReader;

    private ?ShipmentExecutionRuntime $execution;

    public function __construct(
        ShipmentRepository $shipments,
        ShipmentPanel $shipmentPanel,
        ShipmentStatusPollingStore $shipmentStatuses,
        string $siteId,
        ?ShipmentCancellationStore $cancellations = null,
        ?ShipmentLabelMapper $labels = null,
        ?MerchantPlacePlanRuntime $placePlans = null,
        ?callable $placePlanLoader = null,
        ?PickupMembershipReader $pickupMemberships = null,
        ?PickupMembershipLink $pickupMembershipLink = null,
        ?OrderDeliveryWorkspaceReader $workspaceReader = null,
        ?ShipmentExecutionRuntime $execution = null
    ) {
        $this->shipments        = $shipments;
        $this->shipmentPanel    = $shipmentPanel;
        $this->shipmentStatuses = $shipmentStatuses;
        $this->siteId           = $siteId;
        $this->cancellations    = $cancellations;
        $this->labels           = $labels ?? new ShipmentLabelMapper();
        $this->placePlanLoader  = $placePlanLoader ?? (null === $placePlans ? null : [ $placePlans, 'load' ]);
        $this->pickupMemberships = $pickupMemberships;
        $this->pickupMembershipLink = $pickupMembershipLink ?? new PickupMembershipLink();
        $this->workspaceReader = $workspaceReader ?? new OrderDeliveryWorkspaceReader();
        $this->execution = $execution;
    }

    public function render(\WC_Order $order): string
    {
        $orderId       = (int) $order->get_id();
        $shippingItems = [];
        foreach ($order->get_items('shipping') as $item) {
            if (! $this->isYandexShippingItem($item)) {
                continue;
            }
            $itemId = is_object($item) && method_exists($item, 'get_id') ? (int) $item->get_id() : 0;
            if (0 >= $itemId) {
                continue;
            }
            $shippingItems[] = $item;
        }

        if ([] === $shippingItems) {
            return '<p>' . esc_html__(
                'This order does not use Yandex Delivery.',
                'yandex-delivery-for-woocommerce',
            ) . '</p>';
        }

        $rows  = [];
        $total = count($shippingItems);
        foreach ($shippingItems as $index => $item) {
            /** @var \WC_Order_Item_Shipping $item */
            $itemId = (int) $item->get_id();
            $key    = new ShipmentKey($this->siteId, $orderId, $itemId);
            $title  = 1 === $total
                ? __('Yandex Delivery shipment', 'yandex-delivery-for-woocommerce')
                : sprintf(
                    /* translators: 1: shipment position in this order, 2: total Yandex Delivery shipments. */
                    __('Yandex Delivery shipment %1$d of %2$d', 'yandex-delivery-for-woocommerce'),
                    $index + 1,
                    $total,
                );
            $shipment = $this->shipments->find($key);
            $status = $this->shipmentStatuses->find($key->toKey());
            $cancellation = null === $this->cancellations ? null : $this->cancellations->find($key->toKey());
            $rows[] = [
                'key'          => $key,
                'item'         => $item,
                'title'        => $title,
                'shipment'     => $shipment,
                'status'       => $status,
                'cancellation' => $cancellation,
                'membership'   => $this->pickupMembership($key),
                'continuation' => null === $this->execution ? null : $this->execution->continuation($shipment),
                'actions'      => $this->actions($shipment, $status, $cancellation),
            ];
        }

        $workspace = $this->workspace($shippingItems, $order);
        $primary = $this->primaryAction($rows, $workspace);
        $html = '<div class="ydwc-order-workspace" data-ydwc-order-workspace>';
        $editable = OrderPickupEditor::canEdit($orderId)
            && OrderPickupEditor::eligible($order);
        $started = 0;
        foreach ($rows as $row) {
            if (null !== $row['shipment']) {
                ++$started;
            } elseif (null !== $row['status'] || null !== $row['cancellation']) {
                $editable = false;
            }
        }
        $canRequote = $editable && $started < $total && 'pickup' === $workspace->mode();
        $editable = $editable && 0 === $started && 'completed' !== $order->get_status();
        $html .= $this->workspaceSummary($workspace, $rows, $primary, $orderId, $editable);
        if ($editable || $canRequote) {
            $city = $order->get_shipping_city() ?: $order->get_billing_city();
            $settings = get_option(\Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema::OPTION_NAME, []);
            $browserKey = (string) ($settings['global']['maps_browser_key'] ?? '');
            $pins = plugins_url('assets/images/pins', (string) constant('YDWC_PLUGIN_FILE'));
            $html .= '<div id="ydwc-order-pickup" data-ydwc-order-pickup="' . $orderId . '"'
                . ' data-city="' . esc_attr($city) . '" data-maps-key="' . esc_attr($browserKey) . '"'
                . ' data-pins="' . esc_url($pins) . '"'
                . ' data-requote-only="' . ($editable ? '0' : '1') . '"'
                . ' data-selected="' . ('pickup' === $workspace->mode() ? '1' : '0') . '"></div>';
        }
        $html .= '<div class="ydwc-order-workspace__shipments" aria-label="'
            . esc_attr__('Shipments', 'yandex-delivery-for-woocommerce') . '">';
        foreach ($rows as $index => $row) {
            $html .= $this->shipmentSection(
                $row['key'],
                $row['shipment'],
                $orderId,
                $row['item'],
                $row['title'],
                $row['status'],
                $row['cancellation'],
                $row['membership'],
                $row['actions'],
                $primary['index'] === $index ? $primary['action'] : null,
                $workspace->isReady() ? ($workspace->legs()[ $index ] ?? null) : null,
                $workspace->hasMultipleWarehouses(),
                $row['continuation'],
            );
        }

        return $html . '</div></div>';
    }

    /** @param object $item */
    private function isYandexShippingItem($item): bool
    {
        if (! is_object($item)) {
            return false;
        }
        $method = method_exists($item, 'get_method_id') ? (string) $item->get_method_id() : '';
        $rate   = method_exists($item, 'get_meta') ? (string) $item->get_meta('_ydwc_selected_rate_id', true) : '';

        return 'yandex_delivery' === $method || 0 === strpos($rate, 'yandex_delivery_');
    }

    /** @param object[] $shippingItems */
    private function workspace(array $shippingItems, \WC_Order $order): OrderDeliveryWorkspace
    {
        $workspace = $this->workspaceReader->read($shippingItems);
        $issues = $workspace->readinessIssues();
        if (method_exists($order, 'get_payment_method') && '' === trim((string) $order->get_payment_method())) {
            $issues[] = OrderDeliveryWorkspaceReader::ISSUE_PAYMENT;
        }

        return new OrderDeliveryWorkspace($workspace->legs(), $issues);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array{index:int,action:string|null}
     */
    private function primaryAction(array $rows, OrderDeliveryWorkspace $workspace): array
    {
        foreach ($rows as $index => $row) {
            if (null !== $row['continuation']) {
                return ['index' => $index, 'action' => 'continue'];
            }
        }
        foreach ($rows as $index => $row) {
            if ($row['actions']['manual']) {
                return [ 'index' => $index, 'action' => 'manual' ];
            }
        }
        if ($workspace->isReady()) {
            foreach ($rows as $index => $row) {
                if ($row['actions']['create']) {
                    return [ 'index' => $index, 'action' => 'create' ];
                }
            }
        }
        return [ 'index' => -1, 'action' => null ];
    }

    /**
     * @param array<int,array<string,mixed>>       $rows
     * @param array{index:int,action:string|null} $primary
     */
    private function workspaceSummary(
        OrderDeliveryWorkspace $workspace,
        array $rows,
        array $primary,
        int $orderId,
        bool $editable
    ): string {
        $html = '<section class="ydwc-order-workspace__summary" aria-labelledby="ydwc-delivery-summary">';
        $html .= '<h3 id="ydwc-delivery-summary">' . esc_html__(
            'Delivery',
            'yandex-delivery-for-woocommerce',
        ) . '</h3>';
        $html .= '<dl class="ydwc-delivery-summary">';
        if (null !== $workspace->mode()) {
            $mode = 'pickup' === $workspace->mode()
                ? __('Pickup point', 'yandex-delivery-for-woocommerce')
                : __('Courier delivery', 'yandex-delivery-for-woocommerce');
            $html .= $this->definition(__('Method', 'yandex-delivery-for-woocommerce'), $mode);
        }
        if (null !== $workspace->destination()) {
            $html .= $this->definition(__('Destination', 'yandex-delivery-for-woocommerce'), $workspace->destination());
        }
        if ([] !== $workspace->legs()) {
            $html .= $this->definition(
                __('Price and delivery time', 'yandex-delivery-for-woocommerce'),
                $this->money($workspace->totalPriceMinorUnits()) . ' · ' . $this->eta($workspace->estimatedDays()),
            );
        }
        $html .= $this->definition(
            __('Delivery status', 'yandex-delivery-for-woocommerce'),
            $this->workspaceStatus($rows),
        );
        if ('continue' !== $primary['action']) {
            $html .= $this->definition(
                __('Next step', 'yandex-delivery-for-woocommerce'),
                $this->workspaceNextStep($workspace, $rows, $primary),
                'data-ydwc-next-step',
            );
        }
        $html .= '</dl>' . $this->trackingSummary($rows);
        if (! $workspace->isReady() && $this->hasCreateAction($rows)) {
            $html .= $this->readinessChecklist($workspace, $editable);
        }
        if ('manual' === $primary['action']) {
            $url = $this->adminUrl('admin.php?page=yandex-delivery-shipments&order_id=' . $orderId);
            $html .= '<p class="ydwc-order-workspace__primary"><a class="button button-primary"';
            $html .= ' data-ydwc-manual-review href="' . $this->escape($url) . '">';
            $html .= esc_html__('Open manual review', 'yandex-delivery-for-woocommerce') . '</a></p>';
        }

        return $html . '</section>';
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function workspaceStatus(array $rows): string
    {
        $hasShipment = false;
        $allTerminal = [] !== $rows;
        $terminalOutcomes = [];
        foreach ($rows as $row) {
            if (null !== $row['continuation']) {
                return __('Shipment paused', 'yandex-delivery-for-woocommerce');
            }
            if ($row['actions']['manual']) {
                return __('Needs manual review', 'yandex-delivery-for-woocommerce');
            }
            if (null !== $row['shipment']) {
                $hasShipment = true;
            }
            if (null !== $row['status'] && $row['status']->isTerminal()) {
                $outcome = $row['status']->getTerminalOutcome();
                if (null !== $outcome && '' !== trim($outcome)) {
                    $terminalOutcomes[] = strtoupper(trim($outcome));
                }
            } elseif (null === $row['status'] && null !== $row['cancellation'] && $row['cancellation']->isConfirmed()) {
                $terminalOutcomes[] = StatusPolicy::CANCELLED;
            } else {
                $allTerminal = false;
            }
        }
        if (! $hasShipment) {
            return __('Not created', 'yandex-delivery-for-woocommerce');
        }
        if ($allTerminal) {
            $terminalOutcomes = array_values(array_unique($terminalOutcomes));
            if (1 === count($terminalOutcomes)) {
                return $this->labels->terminalOutcome($terminalOutcomes[0]);
            }

            return __('Completed', 'yandex-delivery-for-woocommerce');
        }

        return __('In progress', 'yandex-delivery-for-woocommerce');
    }

    /**
     * @param array<int,array<string,mixed>>       $rows
     * @param array{index:int,action:string|null} $primary
     */
    private function workspaceNextStep(OrderDeliveryWorkspace $workspace, array $rows, array $primary): string
    {
        if ('manual' === $primary['action']) {
            return __('Review the saved shipment state; do not create it again.', 'yandex-delivery-for-woocommerce');
        }
        if (! $workspace->isReady() && $this->hasCreateAction($rows)) {
            return __('Fix the readiness items below before creating the shipment.', 'yandex-delivery-for-woocommerce');
        }
        if ('create' === $primary['action']) {
            return __('Create the next shipment.', 'yandex-delivery-for-woocommerce');
        }
        foreach ($rows as $row) {
            if ($row['actions']['rejected']) {
                return __('Review the latest delivery status.', 'yandex-delivery-for-woocommerce');
            }
        }

        return __('No action is required.', 'yandex-delivery-for-woocommerce');
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function trackingSummary(array $rows): string
    {
        $links = [];
        foreach ($rows as $index => $row) {
            if (null === $row['status']) {
                continue;
            }
            $label = 1 === count($rows)
                    ? __('Track shipment', 'yandex-delivery-for-woocommerce')
                    : sprintf(
                        /* translators: %d: shipment position. */
                        __('Track shipment %d', 'yandex-delivery-for-woocommerce'),
                        $index + 1,
                    );
            $details = $this->trackingDetails($row['status'], $label);
            if ('' !== $details) {
                $links[] = $details;
            }
        }
        if ([] === $links) {
            return '';
        }

        return '<p class="ydwc-delivery-tracking"><strong>' . esc_html__('Tracking:', 'yandex-delivery-for-woocommerce')
            . '</strong> ' . implode(' · ', $links) . '</p>';
    }

    private function readinessChecklist(OrderDeliveryWorkspace $workspace, bool $editable): string
    {
        $labels = [
            OrderDeliveryWorkspaceReader::ISSUE_PACKAGE => [
                __('Package data is incomplete.', 'yandex-delivery-for-woocommerce'),
                '#woocommerce-order-items',
            ],
            OrderDeliveryWorkspaceReader::ISSUE_DESTINATION => [
                __('The courier address or pickup point evidence is incomplete.', 'yandex-delivery-for-woocommerce'),
                '#order_data',
            ],
            OrderDeliveryWorkspaceReader::ISSUE_WAREHOUSE => [
                __('The frozen source warehouse is unavailable.', 'yandex-delivery-for-woocommerce'),
                $this->adminUrl('admin.php?page=yandex-delivery-warehouses'),
            ],
            OrderDeliveryWorkspaceReader::ISSUE_PAYMENT => [
                __('The order payment method is not ready for handoff.', 'yandex-delivery-for-woocommerce'),
                '#order_data',
            ],
            OrderDeliveryWorkspaceReader::ISSUE_HANDOFF => [
                __('Frozen delivery evidence is missing or invalid.', 'yandex-delivery-for-woocommerce'),
                '#woocommerce-order-items',
            ],
        ];
        $html = '<div class="notice notice-warning inline ydwc-readiness" data-ydwc-order-readiness><p><strong>'
            . esc_html__('Before creating the shipment', 'yandex-delivery-for-woocommerce') . '</strong></p><ul>';
        if ($editable) {
            $labels[OrderDeliveryWorkspaceReader::ISSUE_HANDOFF][1] = '#ydwc-order-pickup';
            $labels[OrderDeliveryWorkspaceReader::ISSUE_DESTINATION][1] = '#ydwc-order-pickup';
        }
        foreach ($workspace->readinessIssues() as $issue) {
            if (! isset($labels[ $issue ])) {
                continue;
            }
            $html .= '<li>' . $this->escape($labels[ $issue ][0]) . ' <a href="'
                . $this->escape($labels[ $issue ][1]) . '">'
                . esc_html__('Fix this', 'yandex-delivery-for-woocommerce') . '</a></li>';
        }

        return $html . '</ul></div>';
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function hasCreateAction(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['actions']['create']) {
                return true;
            }
        }

        return false;
    }

    private function definition(string $term, string $value, string $attribute = ''): string
    {
        return '<dt>' . $this->escape($term) . '</dt><dd' . ('' === $attribute ? '' : ' ' . $attribute) . '>'
            . $this->escape($value) . '</dd>';
    }

    private function money(int $minorUnits): string
    {
        return sprintf('%d.%02d ₽', intdiv($minorUnits, 100), $minorUnits % 100);
    }

    private function eta(?int $days): string
    {
        if (null === $days) {
            return __('Delivery time to be confirmed', 'yandex-delivery-for-woocommerce');
        }

        return sprintf(
            /* translators: %d: estimated number of delivery days. */
            _n('%d day', '%d days', $days, 'yandex-delivery-for-woocommerce'),
            $days,
        );
    }

    private function adminUrl(string $path): string
    {
        return function_exists('admin_url') ? (string) admin_url($path) : $path;
    }

    /**
     * @param object                                                        $shippingItem
     * @param array{create:bool,retry:bool,cancel:bool,manual:bool,rejected:bool} $actions
     */
    private function shipmentSection(
        ShipmentKey $key,
        ?Shipment $shipment,
        int $orderId,
        $shippingItem,
        string $title,
        ?ShipmentStatusPollingAttempt $status,
        ?ShipmentCancellationRecord $cancellation,
        ?PickupMembership $pickupMembership,
        array $actions,
        ?string $primaryAction,
        ?OrderDeliveryLeg $deliveryLeg,
        bool $showWarehouse,
        ?ShipmentConfirmationRecord $continuation = null
    ): string {
        $shipmentKey  = $this->escape($key->toKey());
        $sectionId    = 'ydwc-shipment-' . $orderId . '-' . $key->getShippingItemId();
        $currentState = null === $shipment
            ? __('Not created', 'yandex-delivery-for-woocommerce')
            : $this->labels->shipmentState($shipment->getState()->getValue());
        if (null !== $status && $status->isTerminal() && null !== $status->getTerminalOutcome()) {
            $currentState = $this->labels->terminalOutcome($status->getTerminalOutcome());
        } elseif (null !== $status && $status->hasObservedCancellation()) {
            $history = $status->getProviderStatusHistory();
            $currentState = $this->labels->providerStatus($history[count($history) - 1] ?? 'cancelled');
        } elseif (null !== $cancellation && $cancellation->isConfirmed()) {
            $currentState = $this->labels->terminalOutcome(StatusPolicy::CANCELLED);
        }
        if (null !== $continuation) {
            $currentState = __('Shipment paused', 'yandex-delivery-for-woocommerce');
        } elseif (
            null !== $shipment && $shipment->getState()->isConfirmed()
            && (null === $status || ([] === $status->getProviderStatusHistory() && ! $status->isTerminal()))
            && (null === $cancellation || ! $cancellation->isConfirmed())
        ) {
            $currentState = __('Waiting for the first status', 'yandex-delivery-for-woocommerce');
        }
        $html         = '<section class="ydwc-merchant-section ydwc-merchant-shipment" data-ydwc-merchant-panel';
        $html        .= ' data-shipment-key="' . $shipmentKey . '" data-order-id="' . $orderId . '"';
        $html        .= ' aria-labelledby="' . $this->escape($sectionId) . '" aria-busy="false">';
        $html        .= '<h3 id="' . $this->escape($sectionId) . '">' . $this->escape($title) . '</h3>';
        if (null !== $deliveryLeg) {
            $html .= '<dl class="ydwc-delivery-leg-summary">';
            if ($showWarehouse && null !== $deliveryLeg->warehouse()) {
                $html .= $this->definition(
                    __('Pickup location', 'yandex-delivery-for-woocommerce'),
                    $deliveryLeg->warehouse(),
                );
            }
            $html .= $this->definition(
                __('Frozen price and delivery time', 'yandex-delivery-for-woocommerce'),
                $this->money($deliveryLeg->priceMinorUnits()) . ' · ' . $this->eta($deliveryLeg->estimatedDays()),
            );
            $html .= '</dl>';
        }
        $html        .= '<div class="ydwc-merchant-overview">';
        $html        .= '<p class="ydwc-merchant-current-state"><strong>';
        $html        .= esc_html__('Delivery status:', 'yandex-delivery-for-woocommerce') . '</strong> ';
        $html        .= '<span data-ydwc-current-state>' . $this->escape($currentState) . '</span></p>';
        $html        .= $this->statusOverview($status);
        if (null !== $status && ! $status->isTerminal() && $status->getRetryCount() > 0) {
            $html .= '<p>' . esc_html__(
                'The shipment was created. Its status will update automatically.',
                'yandex-delivery-for-woocommerce',
            ) . '</p>';
        }
        $html        .= $this->pickupMembershipMarkup($pickupMembership) . '</div>';
        if ($actions['manual'] && null === $continuation) {
            $html .= '<div class="notice notice-warning inline" data-ydwc-manual-action><p>';
            $html .= esc_html__(
                'The delivery result is uncertain. Do not repeat the action; review the shipment manually.',
                'yandex-delivery-for-woocommerce',
            ) . '</p></div>';
        }
        if ($actions['rejected']) {
            $html .= '<div class="notice notice-error inline" data-ydwc-cancellation-rejected><p>';
            $html .= esc_html__(
                'Yandex Delivery did not accept the cancellation. Review the status before another action.',
                'yandex-delivery-for-woocommerce',
            ) . '</p></div>';
        }
        $html       .= '<div class="ydwc-merchant-actions" data-ydwc-merchant-actions role="group" aria-label="';
        $html       .= esc_attr__('Shipment actions', 'yandex-delivery-for-woocommerce') . '">';
        $html       .= '<div class="ydwc-merchant-actions__primary">';
        if ('create' === $primaryAction && $actions['create']) {
            $html .= '<button type="button" class="button button-primary"';
            $html .= ' data-ydwc-shipment-action="create">';
            $html .= esc_html__('Create shipment', 'yandex-delivery-for-woocommerce') . '</button>';
        }
        if ('continue' === $primaryAction && null !== $continuation) {
            $html .= $this->continuationButton($continuation, $sectionId);
        }
        $html .= '</div><div class="ydwc-merchant-actions__secondary">';
        if (
            null !== $status
            && ! $status->isTerminal()
            && (
                $status->hasObservedCancellation()
                || (null !== $cancellation && ! $cancellation->isRejected())
            )
            && ! $actions['retry']
        ) {
            $html .= '<button type="button" class="button" data-ydwc-shipment-action="refresh">';
            $html .= esc_html__('Refresh', 'yandex-delivery-for-woocommerce') . '</button>';
        }
        $html .= '</div><div class="ydwc-merchant-actions__destructive">';
        if ($actions['cancel']) {
            $html .= '<button type="button" class="button-link-delete ydwc-button-destructive"';
            $html .= ' data-ydwc-shipment-action="cancel" data-ydwc-confirm="';
            $html .= esc_attr__(
                'Cancel this shipment? This action cannot be undone.',
                'yandex-delivery-for-woocommerce',
            ) . '">';
            $html .= esc_html__('Cancel shipment', 'yandex-delivery-for-woocommerce') . '</button>';
        }
        $html .= '</div></div>' . $this->resultRegion();
        if (null !== $shipment || null !== $status) {
            $html .= '<details class="ydwc-merchant-disclosure ydwc-status-history"><summary>';
            $html .= esc_html__('Status history', 'yandex-delivery-for-woocommerce') . '</summary>';
            if (null !== $shipment) {
                $html .= $this->shipmentPanel->renderHistory($shipment);
            }
            $html .= $this->statusHistory($status) . '</details>';
        }
        if (null === $shipment) {
            $html .= $this->placesForm($key, $shippingItem);
        }
        $requestId = null === $shipment || ! $shipment->getState()->isConfirmed()
            ? null
            : $shipment->getRequestId();
        $html     .= $this->documentForm($shipmentKey, $requestId);
        if (null !== $shipment) {
            $html .= '<details class="ydwc-merchant-disclosure ydwc-technical-details"><summary>'
                . esc_html__('Technical details', 'yandex-delivery-for-woocommerce') . '</summary>'
                . $this->shipmentPanel->renderTechnical($shipment) . '</details>';
        }

        return $html . '</section>';
    }

    private function continuationHint(ShipmentConfirmationRecord $record): string
    {
        $expiresAt = null === $record->getOffer() ? null : $record->getOffer()->getExpiresAt();
        $expired = null !== $expiresAt && $expiresAt <= time();
        if (ShipmentConfirmationRecord::REVIEW === $record->getState()) {
            return $expired
                ? __(
                    'The offer expired. Continuing requests a new offer using the saved shipment.',
                    'yandex-delivery-for-woocommerce',
                )
                : __('Review the new terms below. Continuing confirms this offer.', 'yandex-delivery-for-woocommerce');
        }
        switch ($record->getEvidenceCode()) {
            case ConfirmationRejected::BALANCE:
                return $expired
                    ? __(
                        'Insufficient funds. Top up your Yandex Delivery account. Continuing requests a new offer.',
                        'yandex-delivery-for-woocommerce',
                    )
                    : __(
                        'Insufficient funds. Top up your Yandex Delivery account. Continuing retries confirmation.',
                        'yandex-delivery-for-woocommerce',
                    );
            case ConfirmationRejected::PAYMENT:
                return __(
                    'Yandex Delivery rejected the payment method. Check payment in your account before continuing.',
                    'yandex-delivery-for-woocommerce',
                );
            case ConfirmationRejected::EXPIRED:
                return __(
                    'The offer expired. Continuing requests a new offer using the saved shipment.',
                    'yandex-delivery-for-woocommerce',
                );
            default:
                return __(
                    'Continuing checks whether Yandex Delivery already created the shipment.',
                    'yandex-delivery-for-woocommerce',
                );
        }
    }

    private function continuationButton(ShipmentConfirmationRecord $record, string $sectionId): string
    {
        $hintId = $this->escape($sectionId . '-continuation');
        $html = ShipmentConfirmationRecord::REJECTED === $record->getState()
            && ConfirmationRejected::CONTRACT === $record->getEvidenceCode()
            ? ContractActivationNotice::html($sectionId . '-continuation')
            : '<p id="' . $hintId . '">' . $this->escape($this->continuationHint($record)) . '</p>';
        $offer = $record->getOffer();
        if (ShipmentConfirmationRecord::REVIEW === $record->getState() && null !== $offer) {
            $html .= '<dl>';
            if (null !== $offer->getPrice()) {
                $html .= $this->definition(
                    __('New delivery cost', 'yandex-delivery-for-woocommerce'),
                    $this->money($offer->getPrice()->getMinorUnits()),
                );
            }
            foreach ($offer->getIntervals() as $kind => [$min, $max]) {
                $html .= $this->definition(
                    'pickup_interval' === $kind
                        ? __('New pickup window (UTC)', 'yandex-delivery-for-woocommerce')
                        : __('New delivery window (UTC)', 'yandex-delivery-for-woocommerce'),
                    gmdate('d.m.Y H:i', $min) . ' – ' . gmdate('d.m.Y H:i', $max),
                );
            }
            $html .= '</dl>';
        }
        $html .= '<button type="button" class="button button-primary" aria-describedby="' . $hintId . '"';
        $html .= ' data-ydwc-shipment-action="continue" data-ydwc-version="' . $record->getRowVersion() . '">';
        return $html . esc_html__('Continue shipment', 'yandex-delivery-for-woocommerce') . '</button>';
    }

    private function pickupMembership(ShipmentKey $key): ?PickupMembership
    {
        if (null === $this->pickupMemberships) {
            return null;
        }
        try {
            return $this->pickupMemberships->find(
                $key->getSiteId(),
                $key->getOrderId(),
                $key->getShippingItemId(),
            );
        } catch (Throwable $exception) {
            return null;
        }
    }

    private function pickupMembershipMarkup(?PickupMembership $membership): string
    {
        if (null === $membership) {
            return '';
        }
        $url = $this->pickupMembershipLink->url($membership);
        if (null === $url) {
            return '';
        }

        return '<p class="ydwc-pickup-membership" data-ydwc-pickup-state="'
            . $this->escape($membership->state()) . '"><a href="' . $this->escape($url) . '">'
            . $this->escape($this->pickupMembershipLink->label($membership)) . '</a></p>';
    }

    private function statusOverview(?ShipmentStatusPollingAttempt $status): string
    {
        if (null === $status) {
            return '';
        }

        $html     = '<div class="yandex-delivery-shipment-status">';
        $history  = $status->getProviderStatusHistory();
        $hasFinalStatus = $status->isTerminal() && null !== $status->getTerminalOutcome();
        if ([] !== $history && ! $hasFinalStatus) {
            $latest = $history[ count($history) - 1 ];
            $html  .= '<p><strong>' . esc_html__(
                'Current delivery status:',
                'yandex-delivery-for-woocommerce',
            ) . '</strong> ';
            $html  .= $this->escape($this->labels->providerStatus($latest)) . '</p>';
        }
        $tracking = $this->trackingDetails($status, __('Track shipment', 'yandex-delivery-for-woocommerce'));
        if ('' !== $tracking) {
            $html .= '<p>' . $tracking . '</p>';
        }
        if ($hasFinalStatus) {
            $html .= '<p><strong>' . esc_html__(
                'Final delivery status:',
                'yandex-delivery-for-woocommerce',
            ) . '</strong> ';
            $html .= $this->escape($this->labels->terminalOutcome((string) $status->getTerminalOutcome())) . '</p>';
        }
        return $html . '</div>';
    }

    private function statusHistory(?ShipmentStatusPollingAttempt $status): string
    {
        if (null === $status) {
            return '';
        }

        $history = $status->getProviderStatusHistory();
        $html    = '';
        if ([] !== $history) {
            $html .= '<h4>' . esc_html__('Delivery status history', 'yandex-delivery-for-woocommerce');
            $html .= '</h4><ol data-ydwc-status-history>';
            foreach ($history as $entry) {
                if ('' !== trim($entry)) {
                    $html .= '<li>' . $this->escape($this->labels->providerStatus($entry)) . '</li>';
                }
            }
            $html .= '</ol>';
        }

        return $html;
    }

    /** @param object $shippingItem */
    private function placesForm(ShipmentKey $shipmentKey, $shippingItem): string
    {
        $resolved = $this->preparedPackage($shippingItem);
        $html     = '<details class="ydwc-merchant-disclosure ydwc-place-plan"><summary>';
        $html    .= esc_html__('Packaging', 'yandex-delivery-for-woocommerce') . '</summary>';
        if (null === $resolved) {
            $html .= '<div class="notice notice-warning inline" data-ydwc-place-plan-unavailable><p>';
            $html .= esc_html__(
                'Package details are unavailable. Refresh the order before editing shipment packages.',
                'yandex-delivery-for-woocommerce',
            ) . '</p></div>';

            return $html . '</details>';
        }

        $lines = [];
        foreach ($resolved->getLines() as $index => $line) {
            if ($line->isShippable()) {
                $lines[ $index ] = $line;
            }
        }
        if ([] === $lines) {
            return $html . '<div class="notice notice-warning inline" data-ydwc-place-plan-unavailable><p>'
                . esc_html__(
                    'No shippable order items are available for package editing.',
                    'yandex-delivery-for-woocommerce',
                ) . '</p></div></details>';
        }

        $manual = null;
        $places = $resolved->getPlaces();
        if (null !== $this->placePlanLoader) {
            try {
                $manual = call_user_func($this->placePlanLoader, $shipmentKey, $resolved->getPackage());
                if (null !== $manual) {
                    $places = $manual->getPlaces();
                }
            } catch (Throwable $exception) {
                return $html . '<div class="notice notice-warning inline" data-ydwc-place-plan-unavailable><p>'
                    . esc_html__(
                        'Saved package details could not be loaded. Refresh the order before editing shipment packages.',
                        'yandex-delivery-for-woocommerce',
                    ) . '</p></div></details>';
            }
        }

        $html .= '<p>' . esc_html__(
            'Check each parcel and assign every shippable order item before creating the shipment.',
            'yandex-delivery-for-woocommerce',
        ) . '</p>';
        $html .= '<div data-ydwc-merchant-operation="places" data-ydwc-place-editor data-ydwc-package-label="';
        $html .= esc_attr__('Package', 'yandex-delivery-for-woocommerce') . '" role="group" aria-label="';
        $html .= esc_attr__('Shipment package editor', 'yandex-delivery-for-woocommerce') . '">';
        $html .= '<input type="hidden" data-ydwc-payload-field="shipment_key" value="'
            . $this->escape($shipmentKey->toKey())
            . '">';
        $html .= '<input type="hidden" data-ydwc-payload-field="operation" value="save">';
        $html .= PackingControls::render($lines);
        $html .= '<div class="ydwc-place-list" data-ydwc-place-list data-ydwc-saved="'
            . (null === $manual ? '0' : '1') . '">';
        foreach ($places as $index => $place) {
            $html .= $this->placeFields($place, $lines, $index + 1);
        }
        $html .= '</div><template data-ydwc-place-template>' . $this->placeFields(null, $lines, null) . '</template>';
        $html .= '<p><button type="button" data-ydwc-submit class="button">';
        $html .= esc_html__(
            'Save shipment packages',
            'yandex-delivery-for-woocommerce',
        ) . '</button></p></div></details>';

        return $html;
    }

    private function documentForm(string $shipmentKey, ?string $requestId): string
    {
        if (null === $requestId || '' === trim($requestId)) {
            return '';
        }

        return '<details class="ydwc-merchant-disclosure"><summary>' . esc_html__(
            'Documents',
            'yandex-delivery-for-woocommerce',
        )
            . '</summary><div data-ydwc-merchant-operation="document" role="group" aria-label="'
            . esc_attr__('Shipment documents', 'yandex-delivery-for-woocommerce') . '">'
            . '<input type="hidden" data-ydwc-payload-field="shipment_key" value="' . $shipmentKey . '">'
            . '<p>' . esc_html__(
                'Prepare shipping labels or the handover act for this confirmed shipment.',
                'yandex-delivery-for-woocommerce',
            ) . '</p>'
            . '<p class="ydwc-merchant-actions"><button type="button" data-ydwc-submit'
            . ' data-ydwc-document-operation="request_labels" class="button button-secondary">'
            . esc_html__('Prepare labels', 'yandex-delivery-for-woocommerce') . '</button>'
            . '<button type="button" data-ydwc-submit data-ydwc-document-operation="request_handover_act"'
            . ' class="button button-secondary">'
            . esc_html__('Prepare handover act', 'yandex-delivery-for-woocommerce') . '</button></p></div></details>';
    }

    /** @param object $shippingItem */
    private function preparedPackage($shippingItem): ?ResolvedPackageSnapshot
    {
        if (! is_object($shippingItem) || ! method_exists($shippingItem, 'get_meta')) {
            return null;
        }

        $json = (string) $shippingItem->get_meta('_ydwc_prepared_evidence_v1', true);
        $hash = (string) $shippingItem->get_meta('_ydwc_prepared_evidence_sha256', true);
        if ('' === $json || '' === $hash) {
            return null;
        }

        try {
            $evidence = PreparedEvidence::fromCanonical($json, $hash);
            $payload  = $evidence->payload();

            return (new ResolvedPackageSnapshotCodec())->decode($payload['resolved']);
        } catch (Throwable $exception) {
            return null;
        }
    }

    /**
     * @param \Yandex\Delivery\WooCommerce\Checkout\Package\Place\EffectivePlace|null $place
     * @param array<int, \Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedItem> $lines
     */
    private function placeFields($place, array $lines, ?int $position): string
    {
        $parcel      = null === $place ? null : $place->getEffectiveParcel();
        $allocations = null === $place ? [ null ] : $place->getAllocations();
        $legend      = null === $position
            ? __('New package', 'yandex-delivery-for-woocommerce')
            : sprintf(
                /* translators: %d: package position in the shipment. */
                __('Package %d', 'yandex-delivery-for-woocommerce'),
                $position,
            );
        $html        = '<fieldset class="ydwc-place" data-ydwc-place><legend>' . $this->escape($legend) . '</legend>';
        $html       .= '<div class="ydwc-place__parcel-fields">';
        $html       .= $this->placeInput(
            __('Package barcode', 'yandex-delivery-for-woocommerce'),
            'text',
            'barcode',
            null === $place ? '' : $place->getBarcode(),
        );
        $html       .= $this->placeInput(
            __('Length (mm)', 'yandex-delivery-for-woocommerce'),
            'number',
            'length_mm',
            null === $parcel ? '' : (string) $parcel->getLengthMillimeters(),
        );
        $html       .= $this->placeInput(
            __('Width (mm)', 'yandex-delivery-for-woocommerce'),
            'number',
            'width_mm',
            null === $parcel ? '' : (string) $parcel->getWidthMillimeters(),
        );
        $html       .= $this->placeInput(
            __('Height (mm)', 'yandex-delivery-for-woocommerce'),
            'number',
            'height_mm',
            null === $parcel ? '' : (string) $parcel->getHeightMillimeters(),
        );
        $html       .= $this->placeInput(
            __('Packed weight (g)', 'yandex-delivery-for-woocommerce'),
            'number',
            'weight_g',
            null === $parcel ? '' : (string) $parcel->getWeightGrams(),
        );
        $html .= '</div><button type="button" class="button-link" data-ydwc-recalculate>'
            . esc_html__('Use item dimensions and weight', 'yandex-delivery-for-woocommerce') . '</button>';
        $html .= '<div class="ydwc-place__allocations">';
        $html       .= '<h5>' . esc_html__('Order items in this package', 'yandex-delivery-for-woocommerce') . '</h5>';
        $html       .= '<div data-ydwc-allocation-list>';
        foreach ($allocations as $allocation) {
            $html .= $this->allocationFields($allocation, $lines);
        }
        $html .= '</div><template data-ydwc-allocation-template>';
        $html .= $this->allocationFields(null, $lines) . '</template>';
        $html .= '</div>';
        $html .= '<p class="ydwc-place__remove"><button type="button" class="button-link-delete"'
            . ' data-ydwc-remove-place>';
        $html .= esc_html__('Remove package', 'yandex-delivery-for-woocommerce') . '</button></p></fieldset>';

        return $html;
    }

    private function placeInput(string $label, string $type, string $field, string $value): string
    {
        $class = 'text' === $type ? 'regular-text' : 'small-text';

        return '<label class="ydwc-place-field"><span>' . $this->escape($label) . '</span>'
            . '<input type="' . $type . '" class="' . $class . '" data-ydwc-place-field="' . $field . '"'
            . ('number' === $type ? ' min="1" step="1" inputmode="numeric"' : '')
            . ' value="' . $this->escape($value) . '"></label>';
    }

    /**
     * @param \Yandex\Delivery\WooCommerce\Domain\Model\PlaceAllocation|null $allocation
     * @param array<int, \Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedItem> $lines
     */
    private function allocationFields($allocation, array $lines): string
    {
        $selected = null === $allocation ? null : $allocation->getItemIndex();
        $quantity = null === $allocation ? '' : (string) $allocation->getQuantity();
        $html = '<div class="ydwc-allocation" data-ydwc-allocation>'
            . '<span class="ydwc-packing-grip" data-ydwc-grip>⠿</span><label><span>';
        $html    .= esc_html__('Order item', 'yandex-delivery-for-woocommerce') . '</span>';
        $html    .= '<select data-ydwc-allocation-field="item_index">';
        foreach ($lines as $index => $line) {
            $lineLabel = sprintf(
                /* translators: 1: order item name, 2: item quantity in the order. */
                _n('%1$s — %2$d unit', '%1$s — %2$d units', $line->getQuantity(), 'yandex-delivery-for-woocommerce'),
                $line->getName(),
                $line->getQuantity(),
            );
            $html .= '<option value="' . $index . '"' . ($selected === $index ? ' selected' : '') . '>';
            $html .= $this->escape($lineLabel) . '</option>';
        }
        $html .= '</select></label><label><span>' . esc_html__(
            'Quantity in package',
            'yandex-delivery-for-woocommerce',
        );
        $html .= '</span><input type="number" class="small-text" min="1" step="1" inputmode="numeric"';
        $html .= ' data-ydwc-allocation-field="quantity" value="' . $this->escape($quantity) . '"></label>';
        $html .= '<button type="button" class="button-link" data-ydwc-move>'
            . esc_html__('Move', 'yandex-delivery-for-woocommerce') . '</button>';
        $html .= '<button type="button" class="button-link-delete" data-ydwc-remove-allocation>';
        $html .= esc_html__('Remove order item', 'yandex-delivery-for-woocommerce') . '</button></div>';

        return $html;
    }

    private function resultRegion(): string
    {
        return '<div class="notice inline ydwc-merchant-result" data-ydwc-merchant-result'
            . ' role="status" aria-live="polite" aria-atomic="true" tabindex="-1" hidden>'
            . '<p data-ydwc-merchant-message></p></div>';
    }

    /**
     * @return array{create:bool,retry:bool,cancel:bool,manual:bool,rejected:bool}
     */
    private function actions(
        ?Shipment $shipment,
        ?ShipmentStatusPollingAttempt $status,
        ?ShipmentCancellationRecord $cancellation
    ): array {
        if (null !== $status && ($status->isTerminal() || $status->hasObservedCancellation())) {
            return $this->actionSet(false, $status->needsRetry(), false, false, false);
        }
        if (null !== $cancellation) {
            if ($cancellation->requiresManualAction()) {
                return $this->actionSet(false, false, false, true, false);
            }
            if ($cancellation->isConfirmed()) {
                return $this->actionSet(false, false, false, false, false);
            }
            if ($cancellation->isRejected()) {
                return $this->actionSet(false, false, false, false, true);
            }

            return $this->actionSet(false, null !== $status && $status->needsRetry(), false, false, false);
        }
        if (null === $shipment) {
            return $this->actionSet(true, false, false, false, false);
        }
        if (
            $shipment->getState()->requiresManualAction()
            || in_array($shipment->getState()->getValue(), [ 'CREATE_SENT', 'CONFIRM_SENT' ], true)
        ) {
            return $this->actionSet(false, false, false, true, false);
        }
        if (! $shipment->getState()->isConfirmed()) {
            $canCreate = in_array($shipment->getState()->getValue(), [ 'NEW', 'OFFER_RECEIVED' ], true);

            return $this->actionSet($canCreate, false, false, false, false);
        }
        if (null !== $status && $status->isTerminal()) {
            return $this->actionSet(false, false, false, false, false);
        }

        return $this->actionSet(false, null !== $status && $status->needsRetry(), true, false, false);
    }

    /** @return array{create:bool,retry:bool,cancel:bool,manual:bool,rejected:bool} */
    private function actionSet(bool $create, bool $retry, bool $cancel, bool $manual, bool $rejected): array
    {
        return compact('create', 'retry', 'cancel', 'manual', 'rejected');
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function safeUrl(?string $url): ?string
    {
        if (null === $url || '' === trim($url)) {
            return null;
        }
        $url    = trim($url);
        $scheme = wp_parse_url($url, PHP_URL_SCHEME);

        $validScheme = is_string($scheme) && in_array(strtolower($scheme), [ 'http', 'https' ], true);

        return $validScheme && false !== filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    private function trackingDetails(ShipmentStatusPollingAttempt $status, string $linkLabel): string
    {
        $parts = [];
        $number = trim((string) $status->getTrackingNumber());
        if ($this->isSafeTrackingNumber($number)) {
            // The API returns the operator number without the recipient-facing LO- prefix.
            $number = ctype_digit($number) ? 'LO-' . $number : $number;
            $parts[] = '<span data-ydwc-tracking><span data-ydwc-tracking-number>'
                . $this->escape($number) . '</span> <button type="button" class="button-link" data-ydwc-copy-tracking>'
                . esc_html__('Copy tracking number', 'yandex-delivery-for-woocommerce')
                . '</button> <span role="status" aria-live="polite" data-ydwc-copy-status></span></span>';
        }
        $url = $this->safeUrl($status->getTrackingUrl());
        if (null !== $url) {
            $parts[] = '<a href="' . $this->escape($url) . '" target="_blank" rel="noopener noreferrer">'
                . $this->escape($linkLabel) . '</a>';
        }
        return implode(' · ', $parts);
    }

    private function isSafeTrackingNumber(string $value): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', $value);
    }
}
