<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session;

use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedGroupSelection;
use Yandex\Delivery\WooCommerce\Ports\Clock;

/** Stores the complete checkout group as one Woo session value and write. */
final class WooSessionGroupSelectionStore
{
    public const KEY = 'ydwc_group_selection_v1';

    /** @var \WC_Session */
    private $session;

    /** @var Clock */
    private $clock;

    /** @var PreparedGroupSelectionCodec */
    private $codec;

    public function __construct(
        \WC_Session $session,
        Clock $clock,
        PreparedGroupSelectionCodec $codec
    ) {
        $this->session = $session;
        $this->clock   = $clock;
        $this->codec   = $codec;
    }

    public function get(CustomerDeliveryGroup $currentGroup): ?PreparedGroupSelection
    {
        $selection = $this->getIncludingExpired($currentGroup);
        if (null === $selection) {
            return null;
        }
        if ($selection->isExpiredAt($this->clock->now())) {
            $this->remove();

            return null;
        }

        return $selection;
    }

    public function getIncludingExpired(CustomerDeliveryGroup $currentGroup): ?PreparedGroupSelection
    {
        $payload = $this->session->get(self::KEY, null);
        if (null === $payload) {
            return null;
        }
        if (! is_array($payload)) {
            $this->remove();

            return null;
        }
        try {
            $selection = $this->codec->decode($payload);
            $selection->assertMatchesGroup($currentGroup);

            return $selection;
        } catch (\Throwable $failure) {
            $this->remove();

            return null;
        }
    }

    public function save(PreparedGroupSelection $selection): void
    {
        $this->session->set(self::KEY, $this->codec->encode($selection));
    }

    public function remove(): void
    {
        if (null === $this->session->get(self::KEY, null)) {
            return;
        }
        $this->session->set(self::KEY, null);
    }
}
