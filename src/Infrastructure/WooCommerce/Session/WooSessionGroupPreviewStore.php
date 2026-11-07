<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Session;

use Yandex\Delivery\WooCommerce\Checkout\DeliveryGroup\CustomerDeliveryGroup;
use Yandex\Delivery\WooCommerce\Module\Checkout\PreparedGroupSelection;
use Yandex\Delivery\WooCommerce\Ports\Clock;

/** Stores one unconfirmed exact pickup preview without changing checkout selection. */
final class WooSessionGroupPreviewStore
{
    public const KEY = 'ydwc_group_preview_v1';
    public const ESTIMATE_KEY = 'ydwc_group_estimate_v1';

    /** @var \WC_Session */ private $session;
    /** @var Clock */ private $clock;
    /** @var PreparedGroupSelectionCodec */ private $codec;
    /** @var string */ private $key;

    public function __construct(
        \WC_Session $session,
        Clock $clock,
        PreparedGroupSelectionCodec $codec,
        bool $estimate = false
    ) {
        $this->session = $session;
        $this->clock   = $clock;
        $this->codec   = $codec;
        $this->key = $estimate ? self::ESTIMATE_KEY : self::KEY;
    }

    public function get(CustomerDeliveryGroup $group): ?PreparedGroupSelection
    {
        $payload = $this->session->get($this->key, null);
        if (! is_array($payload)) {
            $this->remove();

            return null;
        }
        try {
            $preview = $this->codec->decode($payload);
            $preview->assertMatchesGroup($group);
            if ($preview->isExpiredAt($this->clock->now())) {
                $this->remove();

                return null;
            }

            return $preview;
        } catch (\Throwable $failure) {
            $this->remove();

            return null;
        }
    }

    public function save(PreparedGroupSelection $preview): void
    {
        $this->session->set($this->key, $this->codec->encode($preview));
    }

    public function remove(): void
    {
        if (null !== $this->session->get($this->key, null)) {
            $this->session->set($this->key, null);
        }
    }
}
