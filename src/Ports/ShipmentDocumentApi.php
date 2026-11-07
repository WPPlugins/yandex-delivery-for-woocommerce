<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Domain\Dto\Document\DocumentPayload;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\HandoverActRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\LabelDocumentRequest;

interface ShipmentDocumentApi
{
    public function fetchLabels(LabelDocumentRequest $request): DocumentPayload;

    public function fetchHandoverAct(HandoverActRequest $request): DocumentPayload;
}
