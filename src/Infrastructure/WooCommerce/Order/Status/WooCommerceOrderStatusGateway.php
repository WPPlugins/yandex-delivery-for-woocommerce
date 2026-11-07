<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Order\Status;

interface WooCommerceOrderStatusGateway
{
    public function getStatus(string $orderId): string;

    public function updateStatus(string $orderId, string $status): void;
}
