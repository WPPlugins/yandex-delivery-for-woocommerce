<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Quote\Fetch;

use Yandex\Delivery\WooCommerce\Domain\Dto\DeliveryQuote;
use Yandex\Delivery\WooCommerce\Domain\Dto\QuoteRequest;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;

/** Executes the single external quote fetch without local pricing policy. */
final class FetchDeliveryQuote
{
    /** @var DeliveryApi */
    private $deliveryApi;

    public function __construct(DeliveryApi $deliveryApi)
    {
        $this->deliveryApi = $deliveryApi;
    }

    public function fetch(QuoteRequest $request): DeliveryQuote
    {
        return $this->deliveryApi->quote($request);
    }
}
