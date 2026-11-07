<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Security;

use InvalidArgumentException;

/**
 * Immutable, server-trusted checkout facts used to bind a checkout context.
 *
 * This value deliberately has no token or nonce field. Adapters may create it
 * only after WooCommerce has established every fact from its active session,
 * customer and cart state.
 */
final class TrustedCheckoutState
{
    /** @var string */
    private $siteId;

    /** @var string */
    private $accountBinding;

    /** @var string */
    private $sessionBinding;

    /** @var string */
    private $cartOwnerBinding;

    /** @var string */
    private $cartHash;

    public function __construct(
        string $siteId,
        string $accountBinding,
        string $sessionBinding,
        string $cartOwnerBinding,
        string $cartHash
    ) {
        foreach (
            [
                'site ID'             => $siteId,
                'account binding'     => $accountBinding,
                'session binding'     => $sessionBinding,
                'cart owner binding'  => $cartOwnerBinding,
                'current cart hash'   => $cartHash,
            ] as $label => $value
        ) {
            if ('' === $value) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception data is internal; presentation adapters escape output.
                throw new InvalidArgumentException('Trusted checkout ' . $label . ' is required.');
            }
        }

        $this->siteId           = $siteId;
        $this->accountBinding   = $accountBinding;
        $this->sessionBinding   = $sessionBinding;
        $this->cartOwnerBinding = $cartOwnerBinding;
        $this->cartHash         = $cartHash;
    }

    /** @return array<string, string> */
    public function getBindingParts(): array
    {
        return [
            'site_id'            => $this->siteId,
            'account_binding'    => $this->accountBinding,
            'session_binding'    => $this->sessionBinding,
            'cart_owner_binding' => $this->cartOwnerBinding,
            'cart_hash'          => $this->cartHash,
        ];
    }
}
