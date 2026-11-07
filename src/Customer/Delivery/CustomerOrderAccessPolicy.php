<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

/** Explicit owner/guest-key gate for public order-detail rendering. */
final class CustomerOrderAccessPolicy
{
    /** @var callable():bool */ private $loggedIn;
    /** @var callable():int */ private $userId;
    /** @var callable():?string */ private $guestKey;

    public function __construct(
        ?callable $loggedIn = null,
        ?callable $userId = null,
        ?callable $guestKey = null
    ) {
        $this->loggedIn = $loggedIn ?? static function (): bool {
            return function_exists('is_user_logged_in') && (bool) is_user_logged_in();
        };
        $this->userId = $userId ?? static function (): int {
            return function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        };
        $this->guestKey = $guestKey ?? static function (): ?string {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only key is compared to the canonical Woo order key.
            $value = isset($_GET['key']) && is_string($_GET['key'])
                ? sanitize_text_field(wp_unslash($_GET['key']))
                : null;
            // phpcs:enable WordPress.Security.NonceVerification.Recommended

            return is_string($value) && '' !== trim($value) ? trim($value) : null;
        };
    }

    /** @param object $order */
    public function canView($order): bool
    {
        if (
            ! is_object($order)
            || ! method_exists($order, 'get_user_id')
            || ! method_exists($order, 'get_order_key')
        ) {
            return false;
        }
        $ownerId = (int) $order->get_user_id();
        if ((bool) call_user_func($this->loggedIn)) {
            $current = (int) call_user_func($this->userId);

            return 0 < $ownerId && 0 < $current && $ownerId === $current;
        }
        if (0 !== $ownerId) {
            return false;
        }
        $provided = call_user_func($this->guestKey);
        $canonical = (string) $order->get_order_key();

        return is_string($provided)
            && '' !== $canonical
            && hash_equals($canonical, $provided);
    }
}
