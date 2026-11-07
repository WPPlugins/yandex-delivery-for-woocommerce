<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Shipment\Registry\{
    ShipmentRegistryFilters,
    ShipmentRegistryPageRenderer,
};
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** Builds canonical bounded registry links without carrying mutation inputs. */
final class ShipmentRegistryPageUrl
{
    /** @var string */ private $adminUrl;

    public function __construct(string $adminUrl)
    {
        if (! SafeWebUrl::isSafe($adminUrl)) {
            throw new InvalidArgumentException('Shipment registry admin URL is invalid.');
        }
        $this->adminUrl = $adminUrl;
    }

    public function __invoke(ShipmentRegistryFilters $filters, int $page): string
    {
        $query = [
            'page' => ShipmentRegistryPageRenderer::PAGE_SLUG,
            'paged' => $page,
            'per_page' => $filters->pageSize(),
        ];
        $this->optional($query, 'order_id', $filters->orderId());
        $this->optional($query, 'request_id', $filters->requestId());
        $this->optional($query, 'shipment_state', $filters->shipmentState());
        $this->optional($query, 'logistics_status', $filters->logisticsStatus());
        $this->optional($query, 'category', $filters->category());
        if (null !== $filters->requestId()) {
            $query['request_id_match'] = $filters->requestIdMatch();
        }
        if (null !== $filters->logisticsStatus()) {
            $query['logistics_status_match'] = $filters->logisticsStatusMatch();
        }
        if (ShipmentRegistryFilters::ERROR_ANY !== $filters->errorPresence()) {
            $query['error_presence'] = $filters->errorPresence();
        }
        if (null !== $filters->updatedFrom()) {
            $query['updated_from'] = $filters->updatedFrom()->format('Y-m-d');
        }
        if (null !== $filters->updatedTo()) {
            $query['updated_to'] = $filters->updatedTo()->format('Y-m-d');
        }

        return $this->adminUrl . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string,int|string> $query
     * @param int|string|null          $value
     */
    private function optional(array &$query, string $key, $value): void
    {
        if (null !== $value) {
            $query[ $key ] = $value;
        }
    }
}
