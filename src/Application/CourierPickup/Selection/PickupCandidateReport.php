<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

/** Bounded listing result with aggregate safe reasons and no rejected identities. */
final class PickupCandidateReport
{
    /** @var PickupCandidate[] */ private $candidates;
    /** @var array<string,int> */ private $blockedReasonCounts;

    /**
     * @param PickupCandidate[] $candidates
     * @param array<string, int> $blockedReasonCounts
     */
    public function __construct(array $candidates, array $blockedReasonCounts)
    {
        ksort($blockedReasonCounts, SORT_STRING);
        $this->candidates = array_values($candidates);
        $this->blockedReasonCounts = $blockedReasonCounts;
    }

    /** @return PickupCandidate[] */
    public function candidates(): array
    {
        return $this->candidates;
    }
    /** @return array<string,int> */
    public function blockedReasonCounts(): array
    {
        return $this->blockedReasonCounts;
    }
}
