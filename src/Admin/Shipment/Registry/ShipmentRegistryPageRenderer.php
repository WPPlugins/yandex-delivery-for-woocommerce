<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Actions\ShipmentActionController;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Panel\ShipmentLabelMapper;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup\PickupMembershipLink;
use Yandex\Delivery\WooCommerce\Domain\Model\ShipmentState;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

// phpcs:disable Generic.Files.LineLength.TooLong -- Translation strings remain contiguous extraction keys.

/** Accessible native WordPress table for bounded shipment pages. */
final class ShipmentRegistryPageRenderer
{
    public const PAGE_SLUG = 'yandex-delivery-shipments';
    public const POST_ACTION = 'yandex_delivery_shipment_registry_action';
    public const DOCUMENT_POST_ACTION = 'yandex_delivery_shipment_registry_documents';
    public const DOCUMENT_NONCE_ACTION = 'yandex_delivery_registry_documents';

    /** @var string */ private $actionUrl;
    /** @var callable(string):string */ private $nonce;
    /** @var callable(ShipmentRegistryFilters,int):string */ private $pageUrl;
    /** @var ShipmentLabelMapper */ private $labels;
    /** @var string|null */ private $merchantGuideUrl;
    /** @var PickupMembershipLink */ private $pickupMembershipLink;
    /** @var string|null */ private $documentFetchUrl;
    /** @var string|null */ private $ordersUrl;

    /**
     * @param callable(string):string                      $nonce
     * @param callable(ShipmentRegistryFilters,int):string $pageUrl
     */
    public function __construct(
        string $actionUrl,
        callable $nonce,
        callable $pageUrl,
        ?ShipmentLabelMapper $labels = null,
        ?string $merchantGuideUrl = null,
        ?PickupMembershipLink $pickupMembershipLink = null,
        ?string $documentFetchUrl = null,
        ?string $ordersUrl = null
    ) {
        if (
            ! SafeWebUrl::isSafe($actionUrl)
            || (null !== $merchantGuideUrl && ! SafeWebUrl::isSafe($merchantGuideUrl))
            || (null !== $ordersUrl && ! SafeWebUrl::isSafe($ordersUrl))
        ) {
            throw new InvalidArgumentException('Shipment registry action URL is invalid.');
        }
        $this->actionUrl = $actionUrl;
        $this->nonce = $nonce;
        $this->pageUrl = $pageUrl;
        $this->labels = $labels ?? new ShipmentLabelMapper();
        $this->merchantGuideUrl = $merchantGuideUrl;
        $this->pickupMembershipLink = $pickupMembershipLink ?? new PickupMembershipLink();
        $this->documentFetchUrl = null !== $documentFetchUrl && SafeWebUrl::isSafe($documentFetchUrl)
            ? $documentFetchUrl
            : null;
        $this->ordersUrl = $ordersUrl;
    }

    public function render(
        ShipmentRegistryPage $page,
        ShipmentRegistryFilters $filters,
        ?string $noticeCode = null,
        ?ShipmentRegistryDocumentBatchResult $batch = null
    ): void {
        echo '<div class="wrap ydwc-admin ydwc-shipment-registry" data-ydwc-shipment-registry>';
        echo '<h1 class="wp-heading-inline">' . esc_html(__('Orders and shipments', 'yandex-delivery-for-woocommerce')) . '</h1>';
        echo '<p class="ydwc-page-description">';
        echo esc_html(__('Manage created Yandex Delivery shipments and run only actions allowed by their current state.', 'yandex-delivery-for-woocommerce'));
        echo '</p>';
        $this->ordersHelp();
        $this->guideLink();
        $this->notice($noticeCode);
        $this->batchFeedback($batch);
        $this->presets($filters);
        $this->filters($filters);
        $this->documentActions($page);
        $this->table($page);
        $this->pagination($page, $filters);
        echo '</div>';
    }

    private function ordersHelp(): void
    {
        echo '<div class="notice notice-info inline ydwc-orders-help"><p>';
        echo '<strong>' . esc_html__('Looking for an order?', 'yandex-delivery-for-woocommerce') . '</strong> ';
        echo esc_html__('Orders are stored in WooCommerce. This table contains only Yandex Delivery shipments that have already been created from an order.', 'yandex-delivery-for-woocommerce');
        echo '</p>';
        if (null !== $this->ordersUrl) {
            echo '<p><a class="button button-secondary" href="' . esc_url($this->ordersUrl) . '">';
            echo esc_html__('Open WooCommerce orders', 'yandex-delivery-for-woocommerce') . '</a> ';
            echo '<span class="description">';
            echo esc_html__('Open an order that uses Yandex Delivery to create or manage its shipment.', 'yandex-delivery-for-woocommerce');
            echo '</span></p>';
        }
        echo '</div>';
    }

    private function batchFeedback(?ShipmentRegistryDocumentBatchResult $batch): void
    {
        if (null === $batch) {
            return;
        }
        echo '<section class="ydwc-card ydwc-document-results" aria-labelledby="ydwc-document-results-title">';
        echo '<h2 id="ydwc-document-results-title">' . esc_html__('Document result', 'yandex-delivery-for-woocommerce') . '</h2>';
        $label = ShipmentRegistryDocumentBatchResult::OPERATION_LABELS === $batch->operation()
            ? __('Combined labels', 'yandex-delivery-for-woocommerce')
            : __('Handover act', 'yandex-delivery-for-woocommerce');
        echo '<p role="status"><strong>' . esc_html($label) . ':</strong> ';
        echo esc_html($this->documentStatus($batch));
        if (0 < $batch->selectedCount()) {
            echo ' <span class="description">(';
            /* translators: %d: number of shipments. */
            echo esc_html(sprintf(_n('%d shipment', '%d shipments', $batch->selectedCount(), 'yandex-delivery-for-woocommerce'), $batch->selectedCount()));
            echo ')</span>';
        }
        echo '</p>';
        if ('completed' === $batch->status() && null !== $batch->jobId()) {
            $this->documentDownload($batch->jobId());
        }
        echo '</section>';
    }

    private function documentStatus(ShipmentRegistryDocumentBatchResult $result): string
    {
        $labels = [
            'completed' => __('Ready', 'yandex-delivery-for-woocommerce'),
            'queued' => __('Queued', 'yandex-delivery-for-woocommerce'),
            'retryable_failure' => __('Retry scheduled', 'yandex-delivery-for-woocommerce'),
            'failed' => __('Failed', 'yandex-delivery-for-woocommerce'),
            'rejected' => __('Selection rejected after server revalidation', 'yandex-delivery-for-woocommerce'),
        ];

        return $labels[ $result->status() ];
    }

    private function documentDownload(string $jobId): void
    {
        if (null === $this->documentFetchUrl) {
            return;
        }
        echo ' <form class="ydwc-row-action" method="post" action="' . esc_url($this->documentFetchUrl) . '">';
        echo '<input type="hidden" name="action" value="yandex_delivery_document_fetch" />';
        echo '<input type="hidden" name="job_id" value="' . esc_attr($jobId) . '" />';
        echo '<input type="hidden" name="nonce" value="';
        echo esc_attr((string) call_user_func($this->nonce, 'yandex_delivery_document')) . '" />';
        echo '<button name="operation" value="download" type="submit" class="button button-small">';
        echo esc_html__('Download private PDF', 'yandex-delivery-for-woocommerce') . '</button> ';
        echo '<button name="operation" value="print" type="submit" class="button button-small">';
        echo esc_html__('Print private PDF', 'yandex-delivery-for-woocommerce') . '</button></form>';
    }

    private function presets(ShipmentRegistryFilters $filters): void
    {
        $labels = [
            ShipmentRegistryRow::CATEGORY_ATTENTION => __('Requires attention', 'yandex-delivery-for-woocommerce'),
            ShipmentRegistryRow::CATEGORY_READY => __('Ready to create', 'yandex-delivery-for-woocommerce'),
            ShipmentRegistryRow::CATEGORY_IN_TRANSIT => __('In transit', 'yandex-delivery-for-woocommerce'),
            ShipmentRegistryRow::CATEGORY_DELIVERED => __('Delivered', 'yandex-delivery-for-woocommerce'),
            ShipmentRegistryRow::CATEGORY_CANCELLED => __('Cancelled', 'yandex-delivery-for-woocommerce'),
        ];
        echo '<nav class="ydwc-registry-presets" aria-label="' . esc_attr__('Shipment task filters', 'yandex-delivery-for-woocommerce') . '">';
        foreach ($labels as $category => $label) {
            $url = $this->pageUrl($filters->withCategory($category), 1);
            if (null === $url) {
                continue;
            }
            echo '<a class="button' . ($filters->category() === $category ? ' button-primary' : '') . '" href="';
            echo esc_url($url) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    private function guideLink(): void
    {
        if (null === $this->merchantGuideUrl) {
            return;
        }
        echo '<p class="ydwc-registry-help"><a href="' . esc_url($this->merchantGuideUrl);
        echo '" target="_blank" rel="noopener noreferrer">';
        echo esc_html__('Open merchant guide (version 0.1.0)', 'yandex-delivery-for-woocommerce') . '</a></p>';
    }

    private function notice(?string $code): void
    {
        $messages = [
            'updated' => [ 'success', __('Shipment updated.', 'yandex-delivery-for-woocommerce') ],
            'not_changed' => [ 'info', __('Shipment was not changed.', 'yandex-delivery-for-woocommerce') ],
            'action_unavailable' => [ 'warning', __('This action is not available for the current shipment state.', 'yandex-delivery-for-woocommerce') ],
            'forbidden' => [ 'error', __('You do not have permission to manage this delivery.', 'yandex-delivery-for-woocommerce') ],
            'invalid_request' => [ 'error', __('The shipment action request is invalid.', 'yandex-delivery-for-woocommerce') ],
            'readback_failed' => [ 'error', __('The shipment changed, but its current row could not be loaded.', 'yandex-delivery-for-woocommerce') ],
            'provider_failure' => [ 'error', __('Yandex Delivery could not complete the shipment action. Try again later.', 'yandex-delivery-for-woocommerce') ],
            'invalid_filters' => [ 'warning', __('Invalid shipment filters were reset.', 'yandex-delivery-for-woocommerce') ],
            'load_failed' => [ 'error', __('Shipments could not be loaded. Try again later.', 'yandex-delivery-for-woocommerce') ],
            'claim_conflict' => [ 'warning', __('Another request is already updating this shipment.', 'yandex-delivery-for-woocommerce') ],
            'cancellation_rejected' => [ 'warning', __('Yandex Delivery did not accept the cancellation.', 'yandex-delivery-for-woocommerce') ],
            'manual_action_required' => [ 'warning', __('This shipment requires manual review.', 'yandex-delivery-for-woocommerce') ],
            'handoff_rejected' => [ 'error', __('Shipment handoff could not be completed.', 'yandex-delivery-for-woocommerce') ],
            'documents_pending' => [ 'info', __('The document job was accepted and is still being prepared.', 'yandex-delivery-for-woocommerce') ],
            'documents_ready' => [ 'success', __('The selected document is ready.', 'yandex-delivery-for-woocommerce') ],
            'documents_rejected' => [ 'error', __('No document was created because the selected shipments are no longer eligible.', 'yandex-delivery-for-woocommerce') ],
            'documents_failed' => [ 'error', __('Yandex Delivery could not prepare the selected document.', 'yandex-delivery-for-woocommerce') ],
        ];
        if (null === $code || ! isset($messages[ $code ])) {
            return;
        }
        echo '<div class="notice notice-' . esc_attr($messages[ $code ][0]);
        echo ' inline" role="status"><p>' . esc_html($messages[ $code ][1]) . '</p></div>';
    }

    private function filters(ShipmentRegistryFilters $filters): void
    {
        echo '<form method="get" action="" class="ydwc-registry-filters" role="search">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '" />';
        if (null !== $filters->category()) {
            echo '<input type="hidden" name="category" value="' . esc_attr($filters->category()) . '" />';
        }
        $this->textInput('ydwc-order-id', 'order_id', __('Order ID', 'yandex-delivery-for-woocommerce'), $filters->orderId());
        $this->searchInput('request', 'request_id', __('Yandex request ID', 'yandex-delivery-for-woocommerce'), $filters->requestId(), $filters->requestIdMatch());
        echo '<label for="ydwc-shipment-state">' . esc_html(__('Shipment state', 'yandex-delivery-for-woocommerce')) . '</label>';
        echo '<select id="ydwc-shipment-state" name="shipment_state"><option value="">';
        echo esc_html(__('Any state', 'yandex-delivery-for-woocommerce')) . '</option>';
        foreach ($this->states() as $state) {
            $this->option($state, $this->labels->shipmentState($state), $filters->shipmentState());
        }
        echo '</select>';
        $this->searchInput('logistics', 'logistics_status', __('Logistics status', 'yandex-delivery-for-woocommerce'), $filters->logisticsStatus(), $filters->logisticsStatusMatch());
        echo '<label for="ydwc-error-presence">' . esc_html(__('Error', 'yandex-delivery-for-woocommerce')) . '</label>';
        echo '<select id="ydwc-error-presence" name="error_presence">';
        $this->option(ShipmentRegistryFilters::ERROR_ANY, __('Any', 'yandex-delivery-for-woocommerce'), $filters->errorPresence());
        $this->option(ShipmentRegistryFilters::ERROR_PRESENT, __('Has error', 'yandex-delivery-for-woocommerce'), $filters->errorPresence());
        $this->option(ShipmentRegistryFilters::ERROR_ABSENT, __('No error', 'yandex-delivery-for-woocommerce'), $filters->errorPresence());
        echo '</select>';
        $this->dateInput('updated-from', 'updated_from', __('Updated from', 'yandex-delivery-for-woocommerce'), $filters->updatedFrom());
        $this->dateInput('updated-to', 'updated_to', __('Updated to', 'yandex-delivery-for-woocommerce'), $filters->updatedTo());
        echo '<label for="ydwc-page-size">' . esc_html(__('Rows per page', 'yandex-delivery-for-woocommerce')) . '</label>';
        echo '<select id="ydwc-page-size" name="per_page">';
        foreach ([ 10, 25, 50 ] as $size) {
            $this->option((string) $size, (string) $size, (string) $filters->pageSize());
        }
        echo '</select><button class="button" type="submit">';
        echo esc_html(__('Filter', 'yandex-delivery-for-woocommerce')) . '</button></form>';
    }

    private function documentActions(ShipmentRegistryPage $page): void
    {
        $eligible = false;
        foreach ($page->rows() as $row) {
            $eligible = $eligible || $row->isDocumentEligible();
        }
        if (! $eligible) {
            echo '<p class="ydwc-document-batch description">';
            echo esc_html__('No rows on this page are currently eligible for document creation.', 'yandex-delivery-for-woocommerce');
            echo '</p>';
            return;
        }
        echo '<form id="ydwc-document-batch" class="ydwc-document-batch" method="post" action="';
        echo esc_url($this->actionUrl) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::DOCUMENT_POST_ACTION) . '" />';
        echo '<input type="hidden" name="nonce" value="';
        echo esc_attr((string) call_user_func($this->nonce, self::DOCUMENT_NONCE_ACTION)) . '" />';
        echo '<strong>' . esc_html__('Documents for selected shipments', 'yandex-delivery-for-woocommerce') . '</strong> ';
        echo '<button class="button button-secondary" name="operation" value="prepare_labels" type="submit"';
        echo '>' . esc_html__('Prepare labels', 'yandex-delivery-for-woocommerce') . '</button> ';
        echo '<button class="button button-secondary" name="operation" value="prepare_handover_act" type="submit"';
        echo '>' . esc_html__('Prepare handover act', 'yandex-delivery-for-woocommerce') . '</button></form>';
    }

    private function table(ShipmentRegistryPage $page): void
    {
        echo '<div class="ydwc-table-scroll"><table class="widefat fixed striped" data-ydwc-shipment-table>';
        echo '<caption class="screen-reader-text">' . esc_html(__('Yandex Delivery shipments', 'yandex-delivery-for-woocommerce')) . '</caption>';
        echo '<thead><tr><th scope="col" class="check-column"><span class="screen-reader-text">';
        echo esc_html__('Select for documents', 'yandex-delivery-for-woocommerce') . '</span></th>';
        echo '<th scope="col">' . esc_html(__('Order', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('Delivery', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('Status', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('Due / last activity', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('Next step', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('Actions', 'yandex-delivery-for-woocommerce')) . '</th></tr></thead><tbody>';
        if ([] === $page->rows()) {
            echo '<tr><td colspan="7">' . esc_html(__('No created shipments match these filters. WooCommerce orders are available from the link above.', 'yandex-delivery-for-woocommerce')) . '</td></tr>';
        }
        foreach ($page->rows() as $row) {
            $this->row($row);
        }
        echo '</tbody></table></div>';
    }

    private function row(ShipmentRegistryRow $row): void
    {
        $order = $row->order();
        echo '<tr data-shipment-category="' . esc_attr($row->category()) . '"><td class="check-column">';
        if ($row->isDocumentEligible()) {
            $key = new ShipmentKey($row->siteId(), $row->order()->orderId(), $row->shippingItemId());
            echo '<input form="ydwc-document-batch" type="checkbox" name="shipment_keys[]" value="';
            echo esc_attr($key->toKey()) . '" aria-label="';
            /* translators: %s: order number. */
            echo esc_attr(sprintf(__('Select order %s for documents', 'yandex-delivery-for-woocommerce'), (string) ($order->number() ?? $order->orderId()))) . '" />';
        } else {
            echo '<span aria-hidden="true">—</span><span class="screen-reader-text">';
            echo esc_html($this->eligibilityReason($row->documentEligibilityReason())) . '</span>';
        }
        echo '</td><th scope="row">';
        if ($order->exists() && null !== $order->editUrl()) {
            echo '<a href="' . esc_url($order->editUrl()) . '">#' . esc_html((string) $order->number()) . '</a>';
        } else {
            echo '#' . esc_html((string) ($order->number() ?? $order->orderId()));
        }
        $this->pickupMembership($row);
        echo wp_kses_post($this->advancedDetails($row));
        echo '</th><td><strong>' . esc_html($this->methodLabel($row->deliveryMethod())) . '</strong><br />';
        echo '<span class="description">' . esc_html($row->warehouse() ?? __('Warehouse unavailable', 'yandex-delivery-for-woocommerce')) . '</span>';
        echo '</td><td>' . wp_kses_post($this->statusBadge($row)) . '<br /><span class="description">';
        echo esc_html($this->shortReason($row)) . '</span></td><td>';
        if (null !== $row->deadline()) {
            echo '<time datetime="' . esc_attr($row->deadline()->format(DATE_ATOM)) . '">' . esc_html($this->localTime($row->deadline())) . '</time>';
        } else {
            echo esc_html__('Due date unavailable', 'yandex-delivery-for-woocommerce');
        }
        echo '<br /><span class="description">' . esc_html__('Last activity:', 'yandex-delivery-for-woocommerce') . ' ';
        echo '<time datetime="' . esc_attr($row->updatedAt()->format(DATE_ATOM)) . '">' . esc_html($this->localTime($row->updatedAt())) . '</time></span>';
        echo '</td><td>' . esc_html($this->nextStepLabel($row->nextStep())) . '</td><td>';
        $this->actions($row);
        echo '</td></tr>';
    }

    private function advancedDetails(ShipmentRegistryRow $row): string
    {
        return '<details class="ydwc-registry-advanced"><summary>'
            . esc_html__('Advanced details', 'yandex-delivery-for-woocommerce') . '</summary><dl><dt>'
            . esc_html__('Shipping item', 'yandex-delivery-for-woocommerce') . '</dt><dd>#'
            . esc_html((string) $row->shippingItemId()) . '</dd><dt>'
            . esc_html__('Request ID', 'yandex-delivery-for-woocommerce') . '</dt><dd>'
            . esc_html($row->requestId() ?? '—') . '</dd><dt>'
            . esc_html__('Internal state', 'yandex-delivery-for-woocommerce') . '</dt><dd>'
            . esc_html($row->shipmentState()) . '</dd></dl></details>';
    }

    private function pickupMembership(ShipmentRegistryRow $row): void
    {
        $membership = $row->pickupMembership();
        if (null === $membership) {
            return;
        }
        $url = $this->pickupMembershipLink->url($membership);
        if (null === $url) {
            return;
        }
        echo '<br /><a class="ydwc-pickup-membership" data-ydwc-pickup-state="';
        echo esc_attr($membership->state()) . '" href="' . esc_url($url) . '">';
        echo esc_html($this->pickupMembershipLink->label($membership)) . '</a>';
    }

    private function actions(ShipmentRegistryRow $row): void
    {
        $actions = $row->actions();
        $rendered = false;
        foreach (
            [
                'retry' => [ $actions->canRetry(), __('Retry', 'yandex-delivery-for-woocommerce') ],
                'refresh' => [ $actions->canRefresh(), __('Refresh', 'yandex-delivery-for-woocommerce') ],
                'cancel' => [ $actions->canCancel(), __('Cancel', 'yandex-delivery-for-woocommerce') ],
            ] as $operation => $definition
        ) {
            if (! $definition[0]) {
                continue;
            }
            $rendered = true;
            $this->actionForm($row, $operation, (string) $definition[1]);
        }
        if (! $rendered) {
            echo '<span class="description">';
            echo esc_html(
                $actions->requiresManualAction()
                    ? __('Manual review required', 'yandex-delivery-for-woocommerce')
                    : __('No actions available', 'yandex-delivery-for-woocommerce'),
            );
            echo '</span>';
        }
    }

    private function actionForm(ShipmentRegistryRow $row, string $operation, string $label): void
    {
        $key = new ShipmentKey($row->siteId(), $row->order()->orderId(), $row->shippingItemId());
        echo '<form class="ydwc-row-action" method="post" action="' . esc_url($this->actionUrl) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::POST_ACTION) . '" />';
        echo '<input type="hidden" name="operation" value="' . esc_attr($operation) . '" />';
        echo '<input type="hidden" name="shipment_key" value="' . esc_attr($key->toKey()) . '" />';
        echo '<input type="hidden" name="nonce" value="';
        echo esc_attr((string) call_user_func($this->nonce, $this->nonceAction($operation)));
        echo '" /><button class="button button-small" type="submit" aria-label="';
        echo esc_attr($label . ' #' . (string) ($row->order()->number() ?? $row->order()->orderId()));
        echo '">' . esc_html($label) . '</button></form>';
    }

    private function pagination(ShipmentRegistryPage $page, ShipmentRegistryFilters $filters): void
    {
        $pages = $page->totalPages();
        echo '<nav class="tablenav" aria-label="' . esc_attr(__('Shipment pages', 'yandex-delivery-for-woocommerce')) . '">';
        echo '<span class="displaying-num">';
        /* translators: %d: number of shipments. */
        echo esc_html(sprintf(_n('%d shipment', '%d shipments', $page->totalItems(), 'yandex-delivery-for-woocommerce'), $page->totalItems()));
        echo '</span><span class="pagination-links">';
        if (1 < $page->page()) {
            $previous = $this->pageUrl($filters, $page->page() - 1);
            if (null !== $previous) {
                echo '<a class="button" href="' . esc_url($previous);
                echo '"><span aria-hidden="true">‹</span><span class="screen-reader-text">';
                echo esc_html(__('Previous page', 'yandex-delivery-for-woocommerce')) . '</span></a>';
            }
        }
        echo '<span class="paging-input">';
        /* translators: 1: current page number, 2: total number of pages. */
        echo esc_html(sprintf(__('Page %1$d of %2$d', 'yandex-delivery-for-woocommerce'), $page->page(), max(1, $pages)));
        echo '</span>';
        if ($page->page() < $pages) {
            $next = $this->pageUrl($filters, $page->page() + 1);
            if (null !== $next) {
                echo '<a class="button" href="' . esc_url($next);
                echo '"><span aria-hidden="true">›</span><span class="screen-reader-text">';
                echo esc_html(__('Next page', 'yandex-delivery-for-woocommerce')) . '</span></a>';
            }
        }
        echo '</span></nav>';
    }

    /** @param int|null $value */
    private function textInput(string $id, string $name, string $label, $value): void
    {
        echo '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
        echo '<input id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" inputmode="numeric" value="';
        echo esc_attr(null === $value ? '' : (string) $value) . '" />';
    }

    private function searchInput(
        string $key,
        string $name,
        string $label,
        ?string $value,
        string $match
    ): void {
        $id = 'ydwc-' . $key;
        echo '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
        echo '<input id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="';
        echo esc_attr($value ?? '') . '" />';
        echo '<label class="screen-reader-text" for="' . esc_attr($id . '-match') . '">';
        /* translators: %s: filter field label. */
        echo esc_html(sprintf(__('%s match mode', 'yandex-delivery-for-woocommerce'), $label)) . '</label>';
        echo '<select id="' . esc_attr($id . '-match') . '" name="' . esc_attr($name . '_match') . '">';
        $this->option(ShipmentRegistryFilters::MATCH_EXACT, __('Exact', 'yandex-delivery-for-woocommerce'), $match);
        $this->option(ShipmentRegistryFilters::MATCH_PREFIX, __('Prefix', 'yandex-delivery-for-woocommerce'), $match);
        echo '</select>';
    }

    private function dateInput(string $id, string $name, string $label, ?\DateTimeImmutable $value): void
    {
        echo '<label for="ydwc-' . esc_attr($id) . '">' . esc_html($label) . '</label>';
        echo '<input type="date" id="ydwc-' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="';
        echo esc_attr(null === $value ? '' : $value->format('Y-m-d')) . '" />';
    }

    private function option(string $value, string $label, ?string $selected): void
    {
        echo '<option value="' . esc_attr($value) . '"';
        if ($value === $selected) {
            echo ' selected="selected"';
        }
        echo '>' . esc_html($label) . '</option>';
    }

    /** @return string[] */
    private function states(): array
    {
        return [
            ShipmentState::NEW,
            ShipmentState::CREATE_SENT,
            ShipmentState::OFFER_RECEIVED,
            ShipmentState::CONFIRM_SENT,
            ShipmentState::CONFIRMED,
            ShipmentState::MANUAL_ACTION_REQUIRED,
        ];
    }

    private function errorLabel(?string $code): string
    {
        $labels = [
            'shipment_manual_action_required' => __('Shipment requires manual review', 'yandex-delivery-for-woocommerce'),
            'status_poll_retry' => __('Status refresh must be retried', 'yandex-delivery-for-woocommerce'),
            'cancellation_rejected' => __('Cancellation was rejected', 'yandex-delivery-for-woocommerce'),
            'cancellation_outcome_unknown' => __('Cancellation outcome is unknown', 'yandex-delivery-for-woocommerce'),
        ];

        return null === $code ? '—' : ($labels[ $code ] ?? __('Error details unavailable', 'yandex-delivery-for-woocommerce'));
    }

    private function statusBadge(ShipmentRegistryRow $row): string
    {
        $badges = [
            ShipmentRegistryRow::CATEGORY_ATTENTION => [ '⚠', __('Requires attention', 'yandex-delivery-for-woocommerce') ],
            ShipmentRegistryRow::CATEGORY_READY => [ '●', __('Ready to create', 'yandex-delivery-for-woocommerce') ],
            ShipmentRegistryRow::CATEGORY_IN_TRANSIT => [ '→', __('In transit', 'yandex-delivery-for-woocommerce') ],
            ShipmentRegistryRow::CATEGORY_DELIVERED => [ '✓', __('Delivered', 'yandex-delivery-for-woocommerce') ],
            ShipmentRegistryRow::CATEGORY_CANCELLED => [ '×', __('Cancelled', 'yandex-delivery-for-woocommerce') ],
        ];
        $badge = $badges[ $row->category() ];
        if ('RETURNED' === $row->terminalOutcome() && ShipmentRegistryRow::CATEGORY_CANCELLED === $row->category()) {
            $badge = [ '↩', $this->labels->terminalOutcome($row->terminalOutcome()) ];
        }

        return '<span class="ydwc-status-badge ydwc-status-badge--' . esc_attr($row->category()) . '">'
            . '<span aria-hidden="true">' . esc_html($badge[0]) . '</span> '
            . esc_html($badge[1]) . '</span>';
    }

    private function shortReason(ShipmentRegistryRow $row): string
    {
        if (null !== $row->lastErrorCode()) {
            return $this->errorLabel($row->lastErrorCode());
        }
        if (null !== $row->terminalOutcome()) {
            return $this->labels->terminalOutcome($row->terminalOutcome());
        }

        return $this->labels->providerStatus($row->logisticsStatus());
    }

    private function nextStepLabel(string $step): string
    {
        $labels = [
            'review_problem' => __('Review the reason and open the order.', 'yandex-delivery-for-woocommerce'),
            'create_shipment' => __('Open the order and create the shipment.', 'yandex-delivery-for-woocommerce'),
            'prepare_documents' => __('Select the row to prepare a label.', 'yandex-delivery-for-woocommerce'),
            'track_shipment' => __('Wait for or refresh the delivery status.', 'yandex-delivery-for-woocommerce'),
            'no_action' => __('No action is required.', 'yandex-delivery-for-woocommerce'),
        ];

        return $labels[ $step ] ?? __('Review the shipment.', 'yandex-delivery-for-woocommerce');
    }

    private function eligibilityReason(string $reason): string
    {
        $labels = [
            'eligible' => __('Ready for a label.', 'yandex-delivery-for-woocommerce'),
            'not_confirmed' => __('The shipment is not confirmed.', 'yandex-delivery-for-woocommerce'),
            'request_missing' => __('The confirmed request identity is missing.', 'yandex-delivery-for-woocommerce'),
            'cancellation_ambiguous' => __('Cancellation is still being resolved.', 'yandex-delivery-for-woocommerce'),
            'cancelled' => __('The shipment is cancelled.', 'yandex-delivery-for-woocommerce'),
        ];

        return $labels[ $reason ] ?? __('The shipment is not eligible for documents.', 'yandex-delivery-for-woocommerce');
    }

    private function methodLabel(?string $method): string
    {
        if ('courier' === $method) {
            return __('Courier delivery', 'yandex-delivery-for-woocommerce');
        }
        if ('pickup' === $method) {
            return __('Pickup point delivery', 'yandex-delivery-for-woocommerce');
        }

        return __('Delivery method unavailable', 'yandex-delivery-for-woocommerce');
    }

    private function localTime(\DateTimeImmutable $value): string
    {
        $timestamp = $value->getTimestamp();
        if (function_exists('wp_date')) {
            $timezone = function_exists('wp_timezone') ? wp_timezone() : null;
            $formatted = wp_date('Y-m-d H:i', $timestamp, $timezone);
            if (is_string($formatted) && '' !== $formatted) {
                return $formatted;
            }
        }

        return $value->format('Y-m-d H:i T');
    }

    private function nonceAction(string $operation): string
    {
        if ('retry' === $operation) {
            return ShipmentActionController::RETRY_NONCE_ACTION;
        }
        if ('cancel' === $operation) {
            return ShipmentActionController::CANCEL_NONCE_ACTION;
        }

        return ShipmentActionController::REFRESH_NONCE_ACTION;
    }

    private function pageUrl(ShipmentRegistryFilters $filters, int $page): ?string
    {
        $url = (string) call_user_func($this->pageUrl, $filters, $page);

        return SafeWebUrl::isSafe($url) ? $url : null;
    }
}
