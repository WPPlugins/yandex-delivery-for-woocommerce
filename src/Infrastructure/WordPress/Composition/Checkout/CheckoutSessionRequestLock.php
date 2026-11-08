<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout;

use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\SharedCallbackLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpAdvisoryLock;

/** Keeps native cart/order writes and the shutdown session save in one critical section. */
final class CheckoutSessionRequestLock
{
    /** @var SharedCallbackLock|null */
    private $lock;

    /** @var array<string, bool> */
    private $held = [];

    public function __construct(?SharedCallbackLock $lock = null)
    {
        $this->lock = $lock;
    }

    public function register(): void
    {
        add_filter('woocommerce_session_handler', [ $this, 'beforeSessionLoad' ], PHP_INT_MAX);
    }

    public function beforeSessionLoad(string $handler): string
    {
        $owner = '';
        if (SessionHandler::class === $handler) {
            $token = isset($_SERVER['HTTP_CART_TOKEN']) && is_string($_SERVER['HTTP_CART_TOKEN'])
                ? sanitize_text_field(wp_unslash($_SERVER['HTTP_CART_TOKEN']))
                : '';
            if ('' !== $token && JsonWebToken::validate($token, '@' . wp_salt())) {
                $payload = JsonWebToken::get_parts($token)->payload;
                $owner = isset($payload->user_id) && is_scalar($payload->user_id) ? (string) $payload->user_id : '';
            }
        } elseif ('WC_Session_Handler' === ltrim($handler, '\\')) {
            $session = new \WC_Session_Handler();
            $cookie = $session->get_session_cookie();
            $userId = get_current_user_id();
            $owner = 0 < $userId ? (string) $userId : (is_array($cookie) ? (string) $cookie[0] : '');
        }

        if ('' === $owner) {
            return $handler;
        }
        $key = 'checkout-session:' . hash('sha256', $owner);
        if (isset($this->held[$key])) {
            return $handler;
        }
        if (null === $this->lock) {
            $this->lock = new WpAdvisoryLock(null, null, 30);
        }
        if (! $this->lock->acquire($key)) {
            wp_die('Checkout is busy. Please try again.', '', [ 'response' => 503 ]);
        }
        $this->held[$key] = true;
        // WooCommerce saves at priority 20. Keep ownership through that save,
        // not just through the REST callback that changed the cart.
        add_action('shutdown', [ $this, 'release' ], PHP_INT_MAX);

        // Cart-Token sessions share the table but do not update the cookie
        // handler's cache. Read the canonical session after obtaining the lock.
        wp_cache_delete(\WC_Cache_Helper::get_cache_prefix(WC_SESSION_CACHE_GROUP) . $owner, WC_SESSION_CACHE_GROUP);

        return $handler;
    }

    public function release(): void
    {
        foreach ($this->held as $key => $unused) {
            if (null !== $this->lock) {
                $this->lock->release($key);
            }
            unset($this->held[$key]);
        }
    }
}
