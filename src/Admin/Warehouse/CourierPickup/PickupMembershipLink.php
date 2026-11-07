<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup;

use Yandex\Delivery\WooCommerce\Application\CourierPickup\ReadModel\PickupMembership;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** Canonical safe link to the plugin-local pickup detail filter. */
final class PickupMembershipLink
{
    /** @var string|null */ private $adminPageUrl;

    public function __construct(?string $adminPageUrl = null)
    {
        if (null !== $adminPageUrl && ! SafeWebUrl::isSafe($adminPageUrl)) {
            throw new \InvalidArgumentException('Pickup membership admin URL is invalid.');
        }
        $this->adminPageUrl = $adminPageUrl;
    }

    public function url(PickupMembership $membership): ?string
    {
        $adminPageUrl = $this->adminPageUrl;
        if (null === $adminPageUrl && function_exists('admin_url')) {
            $adminPageUrl = admin_url('admin.php');
        }
        if (null === $adminPageUrl || ! SafeWebUrl::isSafe($adminPageUrl)) {
            return null;
        }
        $url = $adminPageUrl . (false === strpos($adminPageUrl, '?') ? '?' : '&')
            . 'page=' . rawurlencode(CourierPickupPageRenderer::PAGE_SLUG)
            . '&pickup_id=' . rawurlencode((string) $membership->pickupId());

        return SafeWebUrl::isSafe($url) ? $url : null;
    }

    public function label(PickupMembership $membership): string
    {
        return sprintf(
            /* translators: %d: local pickup numeric ID. */
            __('Included in pickup #%d.', 'yandex-delivery-for-woocommerce'),
            $membership->pickupId(),
        );
    }
}
