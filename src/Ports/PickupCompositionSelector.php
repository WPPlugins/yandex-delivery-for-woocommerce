<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Ports;

use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCompositionCandidate;

/** Submit-time server-owned selection and eligibility boundary. */
interface PickupCompositionSelector
{
    /** @param string[] $candidateTokens */
    public function compose(string $siteId, string $context, array $candidateTokens): PickupCompositionCandidate;
}
