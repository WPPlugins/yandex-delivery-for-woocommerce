<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout;

use Yandex\Delivery\WooCommerce\Checkout\Security\CheckoutTrustSource;
use Yandex\Delivery\WooCommerce\Checkout\Security\TrustedCheckoutState;

/** Reads checkout-owner facts only after WooCommerce has established a cart. */
final class WordPressCheckoutTrustSource implements CheckoutTrustSource
{
    /** @var callable */
    private $tokenValidator;

    /** @var string */
    private $storeSessionClass;
    /** @var callable */
    private $cartLoader;

    public function __construct(
        ?callable $tokenValidator = null,
        string $storeSessionClass = '\\Automattic\\WooCommerce\\StoreApi\\SessionHandler',
        ?callable $cartLoader = null
    ) {
        $this->tokenValidator    = $tokenValidator ?? static function (string $token) {
            $class = '\\Automattic\\WooCommerce\\StoreApi\\Utilities\\JsonWebToken';
            if (! class_exists($class) || ! function_exists('wp_salt')) {
                return null;
            }

            if (true !== $class::validate($token, '@' . wp_salt())) {
                return null;
            }
            $parts = $class::get_parts($token);

            return is_object($parts) && isset($parts->payload) && is_object($parts->payload)
                ? $parts->payload
                : null;
        };
        $this->storeSessionClass = $storeSessionClass;
        $this->cartLoader = $cartLoader ?? static function (): void {
            if (function_exists('wc_load_cart')) {
                wc_load_cart();
            }
        };
    }

    public function getClassicCheckoutState(): ?TrustedCheckoutState
    {
        return $this->currentState();
    }

    public function resolveStoreApiCartToken(string $cartToken): ?TrustedCheckoutState
    {
        $header = $this->serverHeader('HTTP_CART_TOKEN');
        if (
            '' === $cartToken
            || '' === $header
            || ! hash_equals($header, $cartToken)
            || ! $this->isNativeCartTokenRequest()
        ) {
            return null;
        }
        try {
            $payload = call_user_func($this->tokenValidator, $cartToken);
        } catch (\Throwable $exception) {
            return null;
        }
        if (
            ! is_object($payload)
            || ! isset($payload->user_id, $payload->iss)
            || ! is_scalar($payload->user_id)
            || ! is_scalar($payload->iss)
        ) {
            return null;
        }
        $owner  = trim((string) $payload->user_id);
        $issuer = (string) $payload->iss;
        if ('' === $owner || ! in_array($issuer, [ 'wc/store', 'wc/store/v1', 'store-api' ], true) || ! function_exists('WC')) {
            return null;
        }
        $wc = WC();
        if (
            ! is_object($wc)
            || ! isset($wc->session)
            || ! is_object($wc->session)
            || ! is_a($wc->session, $this->storeSessionClass)
            || ! method_exists($wc->session, 'get_customer_id')
            || ! hash_equals($owner, (string) $wc->session->get_customer_id())
        ) {
            return null;
        }
        $userId = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        if (0 < $userId && ! hash_equals((string) $userId, $owner)) {
            return null;
        }

        return $this->currentState();
    }

    public function getStoreApiCookieCheckoutState(): ?TrustedCheckoutState
    {
        if (function_exists('WC')) {
            $wc = WC();
            if (
                is_object($wc)
                && isset($wc->session)
                && is_object($wc->session)
                && is_a($wc->session, $this->storeSessionClass)
            ) {
                return null;
            }
        }

        return $this->currentState();
    }

    public function isStoreApiNonceValid(string $nonce): bool
    {
        $nonce = sanitize_text_field($nonce);

        if ('' === $nonce || ! function_exists('wp_verify_nonce')) {
            return false;
        }
        if (false === wp_verify_nonce(sanitize_text_field($nonce), 'wc_store_api')) {
            return false;
        }

        return true;
    }

    private function currentState(): ?TrustedCheckoutState
    {
        if (! function_exists('WC')) {
            return null;
        }
        $wc = WC();
        if (
            ! is_object($wc) || ! isset($wc->session, $wc->cart) || ! is_object($wc->session) || ! is_object($wc->cart)
        ) {
            try {
                call_user_func($this->cartLoader);
            } catch (\Throwable $exception) {
                return null;
            }
            $wc = WC();
        }
        if (
            ! is_object($wc)
            || ! isset($wc->session, $wc->cart)
            || ! is_object($wc->session)
            || ! is_object($wc->cart)
            || ! method_exists($wc->session, 'get_customer_id')
            || ! method_exists($wc->cart, 'get_cart_hash')
        ) {
            return null;
        }
        $sessionInitialized = false;
        $sessionId          = (string) $wc->session->get_customer_id();
        if ('' === $sessionId && method_exists($wc->session, 'init')) {
            try {
                $wc->session->init();
                $sessionInitialized = true;
                $sessionId          = (string) $wc->session->get_customer_id();
            } catch (\Throwable $exception) {
                return null;
            }
        }
        $cartHash = (string) $wc->cart->get_cart_hash();
        if ('' !== $sessionId && '' === $cartHash && method_exists($wc->cart, 'get_cart_from_session')) {
            try {
                $sessionCart = method_exists($wc->session, 'get') ? $wc->session->get('cart', null) : null;
                if (! is_array($sessionCart) && ! $sessionInitialized && method_exists($wc->session, 'init')) {
                    $wc->session->init();
                }
                $wc->cart->get_cart_from_session();
                $cartHash = (string) $wc->cart->get_cart_hash();
            } catch (\Throwable $exception) {
                return null;
            }
        }
        if ('' === $sessionId || '' === $cartHash) {
            return null;
        }
        $userId  = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        $account = 0 < $userId ? 'user:' . $userId : 'guest:' . hash('sha256', $sessionId);

        return new TrustedCheckoutState(
            function_exists('get_current_blog_id') ? (string) get_current_blog_id() : '1',
            $account,
            'session:' . hash('sha256', $sessionId),
            'owner:' . hash('sha256', $account . "\0" . $sessionId),
            $cartHash,
        );
    }

    private function isNativeCartTokenRequest(): bool
    {
        $requestUri = isset($_SERVER['REQUEST_URI'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']))
            : '';
        $path       = (string) wp_parse_url($requestUri, PHP_URL_PATH);
        $pathPattern = '#(?:^|/)(?:wc/store/v1/(?:cart/extensions|checkout)|yandex-delivery/v1/pickup-points/search)$#';
        if (1 === preg_match($pathPattern, rtrim($path, '/'))) {
            return true;
        }
        $query = (string) wp_parse_url($requestUri, PHP_URL_QUERY);
        parse_str($query, $parameters);
        $route = is_string($parameters['rest_route'] ?? null) ? $parameters['rest_route'] : '';

        $routePattern = '#^/?(?:wc/store/v1/(?:cart/extensions|checkout)|yandex-delivery/v1/pickup-points/search)$#';

        return 1 === preg_match($routePattern, rtrim($route, '/'));
    }

    private function serverHeader(string $key): string
    {
        $value = isset($_SERVER[$key]) ? sanitize_text_field(wp_unslash($_SERVER[$key])) : null;

        return is_string($value) ? trim($value) : '';
    }
}
