<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Security;

use InvalidArgumentException;

/**
 * A non-secret checkout binding produced by CheckoutSessionGuard.
 *
 * It intentionally retains neither a Cart-Token nor a nonce.
 */
final class GuardedCheckoutContext
{
    /** @var string */
    private $bindingHash;

    /** @var string */
    private $channel;

    public function __construct(string $bindingHash, string $channel)
    {
        if (! preg_match('/^v[1-9][0-9]*:[a-f0-9]{64}$/', $bindingHash)) {
            throw new InvalidArgumentException('A versioned HMAC-SHA256 checkout binding hash is required.');
        }

        if (! in_array($channel, [ 'classic', 'store-api' ], true)) {
            throw new InvalidArgumentException('Checkout context channel is invalid.');
        }

        $this->bindingHash = $bindingHash;
        $this->channel     = $channel;
    }

    public function getBindingHash(): string
    {
        return $this->bindingHash;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function hasSameBindingAs(GuardedCheckoutContext $other): bool
    {
        return hash_equals($this->bindingHash, $other->bindingHash);
    }
}
