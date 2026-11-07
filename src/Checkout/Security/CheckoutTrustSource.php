<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Security;

/**
 * Supplies checkout facts which have already been established by WooCommerce.
 *
 * Implementations must never build a TrustedCheckoutState from a request
 * parameter. In particular, a Cart-Token must be resolved by WooCommerce
 * before it can produce a state, and nonce validation must validate the
 * wc_store_api request header.
 */
interface CheckoutTrustSource
{
    /**
     * Returns the active server-side Classic checkout state.
     */
    public function getClassicCheckoutState(): ?TrustedCheckoutState;

    /**
     * Resolves a caller-supplied Cart-Token to its WooCommerce-owned state.
     *
     * The token itself must not be copied into the returned state.
     */
    public function resolveStoreApiCartToken(string $cartToken): ?TrustedCheckoutState;

    /**
     * Returns the current cookie-backed Store API checkout state.
     */
    public function getStoreApiCookieCheckoutState(): ?TrustedCheckoutState;

    /**
     * Validates the wc_store_api header nonce with WooCommerce.
     */
    public function isStoreApiNonceValid(string $nonce): bool;
}
