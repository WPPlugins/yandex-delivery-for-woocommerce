<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

/**
 * Transport boundary kept independent from the Delivery API response mapping.
 */
interface HttpTransport
{
    public function request(HttpRequest $request): HttpResponse;
}
