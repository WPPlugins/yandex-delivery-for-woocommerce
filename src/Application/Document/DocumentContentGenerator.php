<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document;

use Yandex\Delivery\WooCommerce\Application\Document\Runtime\DocumentRequestV1;

interface DocumentContentGenerator
{
    public function generate(DocumentRequestV1 $request): string;
}
