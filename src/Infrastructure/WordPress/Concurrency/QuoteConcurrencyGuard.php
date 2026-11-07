<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency;

use InvalidArgumentException;

/**
 * Limits concurrent quote work with connection-owned shared locks. Their
 * ownership does not expire while a callback is active and is recovered by the
 * database when a worker connection dies. This class adds only quote capacity
 * policy and always returns the slot in a finally block.
 */
final class QuoteConcurrencyGuard
{
    /** @var SharedCallbackLock */
    private $lock;

    /** @var int */
    private $capacity;

    /** @var string */
    private $scope;

    public function __construct(SharedCallbackLock $lock, int $capacity = 2, string $scope = 'default')
    {
        if ($capacity < 1 || $scope === '') {
            throw new InvalidArgumentException('Quote concurrency capacity and scope must be valid.');
        }

        $this->lock     = $lock;
        $this->capacity = $capacity;
        $this->scope    = $scope;
    }

    /**
     * @return mixed
     */
    public function run(callable $operation)
    {
        $slot = $this->acquireSlot();

        try {
            return call_user_func($operation);
        } finally {
            $this->lock->release($slot);
        }
    }

    /**
     * Alias that reads naturally at call sites which describe the guarded work.
     *
     * @return mixed
     */
    public function withSlot(callable $operation)
    {
        return $this->run($operation);
    }

    private function acquireSlot(): string
    {
        for ($slot = 1; $slot <= $this->capacity; $slot++) {
            $key = 'quote-concurrency:' . $this->scope . ':' . $slot;
            if ($this->lock->acquire($key)) {
                return $key;
            }
        }

        throw new QuoteConcurrencyLimitExceeded('The quote concurrency limit has been reached.');
    }
}
