<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Checkout;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\SharedCallbackLock;

/** Serializes one checkout group and accepts only its newest request revision. */
final class CheckoutGroupMutationCoordinator
{
    public const SESSION_KEY = 'ydwc_group_mutation_revision_v1';

    /** @var \WC_Session */
    private $session;

    /** @var SharedCallbackLock|null */
    private $lock;

    public function __construct(\WC_Session $session, ?SharedCallbackLock $lock = null)
    {
        $this->session = $session;
        $this->lock    = $lock;
    }

    /**
     * @return mixed
     */
    public function run(
        string $groupFingerprint,
        int $requestRevision,
        string $checkoutBinding,
        callable $operation
    ) {
        if (
            1 !== preg_match('/^[a-f0-9]{64}$/', $groupFingerprint)
            || 1 > $requestRevision
            || 1 !== preg_match('/^v[1-9][0-9]*:[a-f0-9]{64}$/', $checkoutBinding)
        ) {
            throw new InvalidArgumentException('Checkout group mutation revision is invalid.');
        }

        $sessionOwner = method_exists($this->session, 'get_customer_id')
            ? trim((string) $this->session->get_customer_id())
            : '';
        if ('' === $sessionOwner) {
            $sessionOwner = $checkoutBinding;
        }

        // The owner is deliberately independent of the checkout surface so
        // Classic and Blocks serialize the same WooCommerce cart generation.
        $lockKey  = 'checkout-group-mutation:' . hash('sha256', $sessionOwner . ':' . $groupFingerprint);
        $acquired = false;
        if (null !== $this->lock) {
            $acquired = $this->lock->acquire($lockKey);
            if (! $acquired) {
                throw new InvalidArgumentException('Checkout group mutation is busy.');
            }
        }

        try {
            $current = $this->session->get(self::SESSION_KEY, null);
            if (
                is_array($current)
                && [ 'group_fingerprint', 'request_revision' ] === array_keys($current)
                && is_string($current['group_fingerprint'])
                && is_int($current['request_revision'])
                && hash_equals($groupFingerprint, $current['group_fingerprint'])
                && $requestRevision <= $current['request_revision']
            ) {
                throw new InvalidArgumentException('Checkout group mutation is stale.');
            }

            // Claim the revision before any aggregate/session/rate write. A
            // failed operation leaves business state untouched and the next
            // browser request advances the monotonic revision.
            $this->session->set(
                self::SESSION_KEY,
                [
                    'group_fingerprint' => $groupFingerprint,
                    'request_revision'  => $requestRevision,
                ],
            );

            return call_user_func($operation);
        } finally {
            if ($acquired && null !== $this->lock) {
                $this->lock->release($lockKey);
            }
        }
    }
}
