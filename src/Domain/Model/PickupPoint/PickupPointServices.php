<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint;

/** Only customer-facing services; provider paperless capability is deliberately absent. */
final class PickupPointServices
{
    /** @var bool|null */
    private $fittingAllowed;

    /** @var bool|null */
    private $partialRefuseAllowed;

    /** @var bool|null */
    private $unboxingAllowed;

    public function __construct(?bool $fittingAllowed, ?bool $partialRefuseAllowed, ?bool $unboxingAllowed)
    {
        $this->fittingAllowed       = $fittingAllowed;
        $this->partialRefuseAllowed = $partialRefuseAllowed;
        $this->unboxingAllowed      = $unboxingAllowed;
    }

    public function isFittingAllowed(): ?bool
    {
        return $this->fittingAllowed;
    }

    public function isPartialRefuseAllowed(): ?bool
    {
        return $this->partialRefuseAllowed;
    }

    public function isUnboxingAllowed(): ?bool
    {
        return $this->unboxingAllowed;
    }
}
