<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Security;

use Throwable;

/**
 * Mandatory authorization gate for an administrative state-changing request.
 *
 * Controllers must call this guard before executing a mutation and may proceed
 * only when the returned result is authorized. Capability and nonce checks are
 * intentionally coupled here so an endpoint cannot accidentally omit either.
 */
final class AdminMutationGuard
{
    public const ERROR_AUTHENTICATION_REQUIRED   = 'authentication_required';
    public const ERROR_INSUFFICIENT_CAPABILITY   = 'insufficient_capability';
    public const ERROR_INVALID_NONCE             = 'invalid_nonce';
    public const ERROR_INVALID_REQUEST           = 'invalid_request';
    public const ERROR_AUTHORIZATION_UNAVAILABLE = 'authorization_unavailable';

    /**
     * Validates the full authorization contract required by an admin mutation.
     *
     * @param string $capability Capability required to make the mutation.
     * @param string $nonceAction Action used when generating the nonce.
     * @param mixed  $nonce Nonce supplied with the request.
     */
    public function authorize(string $capability, string $nonceAction, $nonce): AdminMutationGuardResult
    {
        if ('' === trim($capability) || '' === trim($nonceAction)) {
            return $this->deny(
                self::ERROR_INVALID_REQUEST,
                __('This request cannot be processed.', 'yandex-delivery-for-woocommerce'),
            );
        }

        try {
            if (! self::wordpressIsLoggedIn()) {
                return $this->deny(
                    self::ERROR_AUTHENTICATION_REQUIRED,
                    __('You must be signed in to perform this action.', 'yandex-delivery-for-woocommerce'),
                );
            }

            if (! self::wordpressCan($capability)) {
                return $this->deny(
                    self::ERROR_INSUFFICIENT_CAPABILITY,
                    __('You are not allowed to perform this action.', 'yandex-delivery-for-woocommerce'),
                );
            }

            if (
                ! is_string($nonce)
                || '' === $nonce
                || ! self::wordpressVerifiesNonce($nonceAction, $nonce)
            ) {
                return $this->deny(
                    self::ERROR_INVALID_NONCE,
                    __(
                        'This request has expired. Please refresh the page and try again.',
                        'yandex-delivery-for-woocommerce',
                    ),
                );
            }
        } catch (Throwable $exception) {
            return $this->deny(
                self::ERROR_AUTHORIZATION_UNAVAILABLE,
                __('This request cannot be processed right now.', 'yandex-delivery-for-woocommerce'),
            );
        }

        return AdminMutationGuardResult::allowed();
    }

    /**
     * Validates only the mutation nonce after a framework permission callback
     * has already established the capability boundary.
     *
     * @param mixed $nonce Nonce supplied with the request.
     */
    public function authorizeNonce(string $nonceAction, $nonce): AdminMutationGuardResult
    {
        if ('' === trim($nonceAction)) {
            return $this->deny(
                self::ERROR_INVALID_REQUEST,
                __('This request cannot be processed.', 'yandex-delivery-for-woocommerce'),
            );
        }

        try {
            if (! is_string($nonce) || '' === $nonce || ! self::wordpressVerifiesNonce($nonceAction, $nonce)) {
                return $this->deny(
                    self::ERROR_INVALID_NONCE,
                    __(
                        'This request has expired. Please refresh the page and try again.',
                        'yandex-delivery-for-woocommerce',
                    ),
                );
            }
        } catch (Throwable $exception) {
            return $this->deny(
                self::ERROR_AUTHORIZATION_UNAVAILABLE,
                __('This request cannot be processed right now.', 'yandex-delivery-for-woocommerce'),
            );
        }

        return AdminMutationGuardResult::allowed();
    }

    private function deny(string $code, string $message): AdminMutationGuardResult
    {
        return AdminMutationGuardResult::denied($code, $message);
    }

    private static function wordpressIsLoggedIn(): bool
    {
        return function_exists('is_user_logged_in') && (bool) is_user_logged_in();
    }

    private static function wordpressCan(string $capability): bool
    {
        return function_exists('current_user_can') && (bool) current_user_can($capability);
    }

    private static function wordpressVerifiesNonce(string $action, string $nonce): bool
    {
        $nonce = sanitize_text_field($nonce);

        if ('' === $nonce || ! function_exists('wp_verify_nonce')) {
            return false;
        }
        if (false === wp_verify_nonce($nonce, $action)) {
            return false;
        }

        return true;
    }
}
