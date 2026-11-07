<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Batch;

use Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection\PickupCompositionCandidate;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupOption;

/** Revalidated server-owned composition together with current official slots. */
final class PickupBatchPreview
{
    /** @var PickupCompositionCandidate */ private $composition;
    /** @var PickupOption[] */ private $options;

    /** @param PickupOption[] $options */
    public function __construct(PickupCompositionCandidate $composition, array $options)
    {
        foreach ($options as $option) {
            if (! $option instanceof PickupOption) {
                throw new \InvalidArgumentException('Pickup options are invalid.');
            }
        }
        $this->composition = $composition;
        $this->options = array_values($options);
    }

    public function composition(): PickupCompositionCandidate
    {
        return $this->composition;
    }

    /** @return PickupOption[] */
    public function options(): array
    {
        return $this->options;
    }
}
