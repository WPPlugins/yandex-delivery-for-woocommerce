<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

use DateTimeImmutable;
use InvalidArgumentException;

/** Internal allowlisted status input; provider identities and payloads are deliberately absent. */
final class CustomerShipmentSnapshot
{
    /** @var string */ private $state;
    /** @var string|null */ private $logisticsStatus;
    /** @var string|null */ private $trackingValue;
    /** @var string|null */ private $pollingTracking;
    /** @var string|null */ private $terminalOutcome;
    /** @var bool */ private $terminal;
    /** @var DateTimeImmutable */ private $observedAt;
    /** @var string[] */ private $statusHistory;

    /** @param string[] $statusHistory */
    public function __construct(
        string $state,
        ?string $logisticsStatus,
        ?string $trackingValue,
        ?string $pollingTracking,
        ?string $terminalOutcome,
        bool $terminal,
        DateTimeImmutable $observedAt,
        array $statusHistory = []
    ) {
        $this->state = self::requiredCode($state, 32);
        $this->logisticsStatus = self::code($logisticsStatus, 191, true);
        $this->trackingValue = self::text($trackingValue, 2048);
        $this->pollingTracking = self::text($pollingTracking, 191);
        $this->terminalOutcome = self::code($terminalOutcome, 32, true);
        $this->terminal = $terminal;
        $this->observedAt = $observedAt;
        $this->statusHistory = [];
        if (50 < count($statusHistory)) {
            throw new InvalidArgumentException('Customer status history is too large.');
        }
        foreach ($statusHistory as $status) {
            $this->statusHistory[] = self::requiredCode($status, 191);
        }
    }

    public function state(): string
    {
        return $this->state;
    }
    public function logisticsStatus(): ?string
    {
        return $this->logisticsStatus;
    }
    public function trackingValue(): ?string
    {
        return $this->trackingValue;
    }
    public function pollingTracking(): ?string
    {
        return $this->pollingTracking;
    }
    public function terminalOutcome(): ?string
    {
        return $this->terminalOutcome;
    }
    public function isTerminal(): bool
    {
        return $this->terminal;
    }
    public function observedAt(): DateTimeImmutable
    {
        return $this->observedAt;
    }

    /** @return string[] */
    public function statusHistory(): array
    {
        return $this->statusHistory;
    }

    private static function code(?string $value, int $maximum, bool $nullable): ?string
    {
        if (null === $value && $nullable) {
            return null;
        }
        if (
            ! is_string($value)
            || '' === $value
            || $value !== trim($value)
            || strlen($value) > $maximum
            || 1 !== preg_match('/^[A-Za-z0-9_.:-]+$/D', $value)
        ) {
            throw new InvalidArgumentException('Customer shipment status code is invalid.');
        }

        return $value;
    }

    private static function requiredCode(string $value, int $maximum): string
    {
        $code = self::code($value, $maximum, false);
        if (null === $code) {
            throw new InvalidArgumentException('Customer shipment status code is required.');
        }

        return $code;
    }

    private static function text(?string $value, int $maximum): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if ($value !== trim($value) || strlen($value) > $maximum || 1 !== preg_match('//u', $value)) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return null;
        }

        return $value;
    }
}
