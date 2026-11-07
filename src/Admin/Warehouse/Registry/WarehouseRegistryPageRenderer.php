<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\Registry;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

// phpcs:disable Generic.Files.LineLength.TooLong -- Translation strings remain contiguous extraction keys.

/** Accessible native WordPress warehouse table; no Woo inventory surface is rendered. */
final class WarehouseRegistryPageRenderer
{
    public const PAGE_SLUG = 'yandex-delivery-warehouses';
    public const POST_ACTION = 'yandex_delivery_warehouse_registry_action';
    private const PICKUPS_PAGE_URL = 'admin.php?page=yandex-delivery-pickups';

    /** @var string */ private $actionUrl;
    /** @var callable(string):string */ private $nonce;
    /** @var callable(WarehouseRegistryFilters,int):string */ private $pageUrl;
    /** @var string|null */ private $merchantGuideUrl;

    /**
     * @param callable(string):string                       $nonce
     * @param callable(WarehouseRegistryFilters,int):string $pageUrl
     */
    public function __construct(
        string $actionUrl,
        callable $nonce,
        callable $pageUrl,
        ?string $merchantGuideUrl = null
    ) {
        if (
            ! SafeWebUrl::isSafe($actionUrl)
            || (null !== $merchantGuideUrl && ! SafeWebUrl::isSafe($merchantGuideUrl))
        ) {
            throw new InvalidArgumentException('Warehouse registry action URL is invalid.');
        }
        $this->actionUrl = $actionUrl;
        $this->nonce = $nonce;
        $this->pageUrl = $pageUrl;
        $this->merchantGuideUrl = $merchantGuideUrl;
    }

    public function render(
        WarehouseRegistryPage $page,
        WarehouseRegistryFilters $filters,
        ?string $noticeCode = null
    ): void {
        echo '<div class="wrap ydwc-admin ydwc-warehouse-registry" data-ydwc-warehouse-registry>';
        echo '<h1 class="wp-heading-inline">' . esc_html(__('Warehouses', 'yandex-delivery-for-woocommerce')) . '</h1>';
        echo '<p class="ydwc-page-description">';
        echo esc_html(__('Choose which Yandex Delivery warehouse is used for new shipments. These logistics warehouses never change WooCommerce product stock.', 'yandex-delivery-for-woocommerce'));
        echo '</p>';
        $this->guideLink();
        $this->notice($noticeCode);
        $this->setup([] === $page->rows());
        $this->workflowHelp();
        $this->toolbar();
        $this->pageSize($filters);
        $this->table($page);
        $this->pagination($page, $filters);
        echo '</div>';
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
            'updated' => [ 'success', __('Warehouse registry updated.', 'yandex-delivery-for-woocommerce') ],
            'not_changed' => [ 'info', __('Warehouse registry was not changed.', 'yandex-delivery-for-woocommerce') ],
            'forbidden' => [ 'error', __('You do not have permission to manage warehouses.', 'yandex-delivery-for-woocommerce') ],
            'invalid_request' => [ 'error', __('The warehouse action request is invalid.', 'yandex-delivery-for-woocommerce') ],
            'warehouse_not_found' => [ 'error', __('The warehouse could not be found.', 'yandex-delivery-for-woocommerce') ],
            'station_id_mismatch' => [ 'error', __('The warehouse identifier cannot be changed.', 'yandex-delivery-for-woocommerce') ],
            'default_delete_forbidden' => [ 'warning', __('Choose another source for new shipments before deleting this warehouse.', 'yandex-delivery-for-woocommerce') ],
            'default_replacement_required' => [ 'warning', __('Choose an active replacement source for new shipments before changing this warehouse.', 'yandex-delivery-for-woocommerce') ],
            'warehouse_in_use' => [ 'warning', __('This warehouse is used by an order or shipment and cannot be deleted.', 'yandex-delivery-for-woocommerce') ],
            'warehouse_conflict' => [ 'warning', __('The warehouse state changed. Reload the page and try again.', 'yandex-delivery-for-woocommerce') ],
            'warehouse_request_failed' => [ 'error', __('The warehouse request could not be completed. Try again later.', 'yandex-delivery-for-woocommerce') ],
            'readback_failed' => [ 'error', __('The warehouse changed, but its current row could not be loaded.', 'yandex-delivery-for-woocommerce') ],
            'dropoff_unassigned' => [ 'warning', __('Choose a self drop-off point before validating this optional handoff route.', 'yandex-delivery-for-woocommerce') ],
            'dropoff_ready' => [ 'success', __('The assigned self drop-off point is currently eligible for handoff.', 'yandex-delivery-for-woocommerce') ],
            'dropoff_stale_reset' => [ 'warning', __('The assigned self drop-off point is missing or no longer eligible, so the local assignment was cleared.', 'yandex-delivery-for-woocommerce') ],
            'dropoff_temporary_failure' => [ 'warning', __('The self drop-off point could not be validated temporarily. The assignment was preserved and this optional route remains blocked.', 'yandex-delivery-for-woocommerce') ],
            'invalid_filters' => [ 'warning', __('Invalid warehouse pagination was reset.', 'yandex-delivery-for-woocommerce') ],
            'load_failed' => [ 'error', __('Warehouses could not be loaded. Try again later.', 'yandex-delivery-for-woocommerce') ],
        ];
        if (null === $code || ! isset($messages[ $code ])) {
            return;
        }
        echo '<div class="notice notice-' . esc_attr($messages[ $code ][0]);
        echo ' inline" role="status"><p>' . esc_html($messages[ $code ][1]) . '</p></div>';
    }

    private function toolbar(): void
    {
        echo '<div class="ydwc-registry-toolbar">';
        echo '<form method="post" action="' . esc_url($this->actionUrl) . '">';
        $this->hiddenAction('sync');
        echo '<button class="button button-secondary" type="submit">';
        echo esc_html(__('Synchronize warehouses', 'yandex-delivery-for-woocommerce')) . '</button></form>';
        echo '<p class="description">';
        echo esc_html(__('Synchronization imports and refreshes Yandex source stations; it never deletes a remote warehouse.', 'yandex-delivery-for-woocommerce'));
        echo '</p></div>';
    }

    private function setup(bool $open): void
    {
        echo '<details class="card ydwc-card ydwc-warehouse-setup-card" id="ydwc-warehouse-add"';
        echo $open ? ' open' : '';
        echo '><summary>' . esc_html(__('Add or import a warehouse', 'yandex-delivery-for-woocommerce')) . '</summary>';
        echo '<div class="ydwc-warehouse-setup-card__body">';
        echo '<p>' . esc_html(__('Create a local source warehouse or import one from Yandex Delivery. The guarded flow keeps a stable operation identity.', 'yandex-delivery-for-woocommerce')) . '</p>';
        echo '<div data-ydwc-warehouse-setup aria-live="polite" aria-atomic="false"></div></div></details>';
    }

    private function workflowHelp(): void
    {
        echo '<div class="notice notice-info inline ydwc-registry-help" id="ydwc-warehouse-roles-help">';
        echo '<p><strong>' . esc_html__('How warehouse selection works.', 'yandex-delivery-for-woocommerce');
        echo '</strong> ' . esc_html__('The warehouse marked “Selected for new shipments” is used automatically. To switch warehouses, open another row and choose “Select for new shipments”.', 'yandex-delivery-for-woocommerce');
        echo '</p><p><strong>' . esc_html__('Self drop-off is optional.', 'yandex-delivery-for-woocommerce') . '</strong> ';
        echo esc_html__('Courier pickup does not require a self drop-off point and is managed separately.', 'yandex-delivery-for-woocommerce');
        echo ' <a data-ydwc-courier-pickups-link href="' . esc_url(self::PICKUPS_PAGE_URL) . '">';
        echo esc_html__('Open courier pickups', 'yandex-delivery-for-woocommerce') . '</a>.</p></div>';
    }

    private function pageSize(WarehouseRegistryFilters $filters): void
    {
        echo '<form method="get" action="" class="ydwc-registry-page-size">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '" />';
        echo '<label for="ydwc-warehouse-page-size">' . esc_html(__('Rows per page', 'yandex-delivery-for-woocommerce')) . '</label>';
        echo '<select id="ydwc-warehouse-page-size" name="per_page">';
        foreach ([ 10, 25, 50 ] as $size) {
            echo '<option value="' . esc_attr((string) $size) . '"';
            echo $filters->pageSize() === $size ? ' selected' : '';
            echo '>' . esc_html((string) $size) . '</option>';
        }
        echo '</select><button class="button" type="submit">';
        echo esc_html(__('Apply', 'yandex-delivery-for-woocommerce')) . '</button></form>';
    }

    private function table(WarehouseRegistryPage $page): void
    {
        echo '<div class="ydwc-table-scroll"><table class="widefat fixed striped" data-ydwc-warehouse-table ';
        echo 'aria-describedby="ydwc-warehouse-roles-help">';
        echo '<caption class="screen-reader-text">' . esc_html(__('Yandex Delivery logistics warehouses', 'yandex-delivery-for-woocommerce')) . '</caption>';
        echo '<thead><tr><th scope="col">' . esc_html(__('Warehouse / dispatch station', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('How this warehouse is used', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('Optional self drop-off', 'yandex-delivery-for-woocommerce')) . '</th>';
        echo '<th scope="col">' . esc_html(__('Warehouse settings', 'yandex-delivery-for-woocommerce')) . '</th></tr></thead><tbody>';
        if ([] === $page->rows()) {
            echo '<tr><td colspan="4">' . esc_html(__('No logistics warehouse is configured.', 'yandex-delivery-for-woocommerce')) . '</td></tr>';
        }
        foreach ($page->rows() as $row) {
            $this->row($row);
        }
        echo '</tbody></table></div>';
    }

    private function row(WarehouseRegistryRow $row): void
    {
        echo '<tr data-station-id="' . esc_attr($row->stationId()) . '"><th scope="row" data-label="';
        echo esc_attr(__('Warehouse / dispatch station', 'yandex-delivery-for-woocommerce')) . '">';
        echo esc_html($row->name()) . '<br /><code>' . esc_html($row->stationId()) . '</code></th><td data-label="';
        echo esc_attr(__('How this warehouse is used', 'yandex-delivery-for-woocommerce')) . '">';
        $this->status($row);
        echo '</td><td data-label="';
        echo esc_attr(__('Optional self drop-off', 'yandex-delivery-for-woocommerce')) . '">';
        $this->handoff($row);
        echo '</td><td data-label="' . esc_attr(__('Warehouse settings', 'yandex-delivery-for-woocommerce')) . '">';
        $this->actions($row);
        echo '</td></tr>';
    }

    private function status(WarehouseRegistryRow $row): void
    {
        echo '<ul class="ydwc-warehouse-status">';
        echo '<li><span>' . esc_html(__('Created in', 'yandex-delivery-for-woocommerce')) . ':</span> ';
        echo esc_html(
            Warehouse::PROVENANCE_API === $row->provenance()
                ? __('Yandex Delivery; imported automatically', 'yandex-delivery-for-woocommerce')
                : __('this WooCommerce store', 'yandex-delivery-for-woocommerce'),
        );
        echo '</li><li>';
        echo esc_html(
            $row->isActive()
                ? __('Available for shipments', 'yandex-delivery-for-woocommerce')
                : __('Disabled and not used for shipments', 'yandex-delivery-for-woocommerce'),
        );
        echo '</li><li>';
        echo esc_html(
            $row->isDefault()
                ? __('Selected for new shipments', 'yandex-delivery-for-woocommerce')
                : __('Not selected for new shipments', 'yandex-delivery-for-woocommerce'),
        );
        echo '</li><li><span>' . esc_html(__('List order (ascending)', 'yandex-delivery-for-woocommerce')) . ':</span> ';
        echo esc_html((string) $row->sort()) . '</li></ul>';
    }

    private function handoff(WarehouseRegistryRow $row): void
    {
        $assigned = null !== $row->dropoffPointId();
        echo '<div class="ydwc-dropoff-readiness" data-ydwc-dropoff-readiness="';
        echo esc_attr($assigned ? 'validation_required' : 'unassigned') . '" role="status">';
        echo esc_html(
            $assigned
                ? __('Self drop-off assigned; validate before using this route.', 'yandex-delivery-for-woocommerce')
                : __('Optional self drop-off is not configured.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</div>';
        if ($assigned) {
            $this->actionForm(
                $row,
                'revalidate_dropoff',
                __('Validate self drop-off', 'yandex-delivery-for-woocommerce'),
            );
        }
        echo '<div class="ydwc-dropoff-picker" data-ydwc-merchant-dropoff data-station-id="';
        echo esc_attr($row->stationId()) . '" data-dropoff-point-id="';
        echo esc_attr((string) $row->dropoffPointId()) . '" data-warehouse-name="';
        echo esc_attr($row->name()) . '"></div>';
    }

    private function actions(WarehouseRegistryRow $row): void
    {
        echo '<details class="ydwc-warehouse-row-actions"><summary>';
        echo esc_html(__('Configure warehouse', 'yandex-delivery-for-woocommerce'));
        echo '<span class="screen-reader-text"> ' . esc_html($row->name()) . '</span></summary><div>';
        $this->updateForm($row);
        if ($row->canActivate()) {
            $this->actionForm($row, 'activate', __('Activate', 'yandex-delivery-for-woocommerce'));
        }
        if ($row->canSetDefault()) {
            $this->actionForm($row, 'set_default', __('Select for new shipments', 'yandex-delivery-for-woocommerce'));
        }
        if ($row->isDefault() && $row->canDeactivate()) {
            $this->replacementActions($row);
        } else {
            if ($row->canDeactivate()) {
                $this->actionForm($row, 'deactivate', __('Deactivate', 'yandex-delivery-for-woocommerce'));
            }
        }
        echo '</div></details>';
    }

    private function replacementActions(WarehouseRegistryRow $row): void
    {
        echo '<form class="ydwc-row-action ydwc-warehouse-replacement-form" method="post" action="';
        echo esc_url($this->actionUrl) . '">';
        $this->hiddenRequest($row->stationId());
        echo '<p class="description">';
        echo esc_html__('This warehouse is selected for new shipments. Before disabling it, choose the warehouse that will be used instead.', 'yandex-delivery-for-woocommerce');
        echo '</p><label><span>' . esc_html(__('Warehouse for new shipments after disabling this one', 'yandex-delivery-for-woocommerce')) . '</span>';
        echo '<select name="replacement_station_id" required>';
        foreach ($row->replacementWarehouses() as $replacement) {
            echo '<option value="' . esc_attr($replacement['station_id']) . '">';
            echo esc_html($replacement['name'] . ' — ' . $replacement['station_id']) . '</option>';
        }
        echo '</select></label><div class="ydwc-warehouse-replacement-actions">';
        if ($row->canDeactivate()) {
            echo '<button class="button button-small" type="submit" name="operation" value="deactivate">';
            echo esc_html__('Deactivate', 'yandex-delivery-for-woocommerce') . '</button>';
        }
        echo '</div></form>';
    }

    private function updateForm(WarehouseRegistryRow $row): void
    {
        echo '<form class="ydwc-warehouse-row-form" method="post" action="' . esc_url($this->actionUrl) . '">';
        $this->hiddenAction('update', $row->stationId());
        $nameLabel = Warehouse::PROVENANCE_API === $row->provenance()
            ? __('Name in Yandex Delivery (read-only)', 'yandex-delivery-for-woocommerce')
            : __('Warehouse name', 'yandex-delivery-for-woocommerce');
        echo '<label><span class="ydwc-warehouse-field-label">' . esc_html($nameLabel) . '</span>';
        echo '<input class="regular-text" name="name" value="' . esc_attr($row->name()) . '"';
        echo Warehouse::PROVENANCE_API === $row->provenance() ? ' readonly' : '';
        echo ' /></label><label><span class="ydwc-warehouse-field-label">' . esc_html(__('List order (ascending)', 'yandex-delivery-for-woocommerce')) . '</span>';
        echo '<input class="small-text" type="number" name="sort" value="' . esc_attr((string) $row->sort()) . '" />';
        echo '</label><button class="button button-small" type="submit">';
        echo esc_html(__('Save warehouse settings', 'yandex-delivery-for-woocommerce')) . '</button></form>';
    }

    private function actionForm(WarehouseRegistryRow $row, string $operation, string $label): void
    {
        echo '<form class="ydwc-row-action" method="post" action="' . esc_url($this->actionUrl) . '">';
        $this->hiddenAction($operation, $row->stationId());
        $class = 'delete' === $operation ? 'button-link-delete ydwc-button-destructive' : 'button button-small';
        echo '<button class="' . esc_attr($class) . '" type="submit">' . esc_html($label) . '</button></form>';
    }

    private function hiddenAction(string $operation, ?string $stationId = null): void
    {
        $this->hiddenRequest($stationId);
        echo '<input type="hidden" name="operation" value="' . esc_attr($operation) . '" />';
    }

    private function hiddenRequest(?string $stationId = null): void
    {
        echo '<input type="hidden" name="action" value="' . esc_attr(self::POST_ACTION) . '" />';
        if (null !== $stationId) {
            echo '<input type="hidden" name="station_id" value="' . esc_attr($stationId) . '" />';
        }
        echo '<input type="hidden" name="nonce" value="';
        echo esc_attr((string) call_user_func($this->nonce, WarehouseRegistryActionController::NONCE_ACTION));
        echo '" />';
    }

    private function pagination(WarehouseRegistryPage $page, WarehouseRegistryFilters $filters): void
    {
        $pages = $page->totalPages();
        echo '<nav class="tablenav" aria-label="' . esc_attr(__('Warehouse pages', 'yandex-delivery-for-woocommerce')) . '">';
        echo '<span class="displaying-num">';
        /* translators: %d: number of warehouses. */
        echo esc_html(sprintf(_n('%d warehouse', '%d warehouses', $page->totalItems(), 'yandex-delivery-for-woocommerce'), $page->totalItems()));
        echo '</span><span class="pagination-links">';
        if (1 < $page->page()) {
            $this->pageLink($filters, $page->page() - 1, '‹', __('Previous page', 'yandex-delivery-for-woocommerce'));
        }
        echo '<span class="paging-input">';
        /* translators: 1: current page number, 2: total number of pages. */
        echo esc_html(sprintf(__('Page %1$d of %2$d', 'yandex-delivery-for-woocommerce'), $page->page(), max(1, $pages)));
        echo '</span>';
        if ($page->page() < $pages) {
            $this->pageLink($filters, $page->page() + 1, '›', __('Next page', 'yandex-delivery-for-woocommerce'));
        }
        echo '</span></nav>';
    }

    private function pageLink(WarehouseRegistryFilters $filters, int $page, string $symbol, string $label): void
    {
        $url = call_user_func($this->pageUrl, $filters, $page);
        if (! is_string($url) || ! SafeWebUrl::isSafe($url)) {
            return;
        }
        echo '<a class="button" href="' . esc_url($url) . '"><span aria-hidden="true">';
        echo esc_html($symbol) . '</span><span class="screen-reader-text">';
        echo esc_html($label) . '</span></a>';
    }
}
