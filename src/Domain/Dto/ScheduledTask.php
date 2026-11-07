<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;

/**
 * Adapter-neutral scheduled command identity.
 */
final class ScheduledTask
{
    /** @var string */
    private $name;

    /** @var string */
    private $entityKey;

    /** @var string */
    private $correlationId;

    public function __construct(string $name, string $entityKey, string $correlationId)
    {
        if ('' === $name || '' === $entityKey || '' === $correlationId) {
            throw new InvalidArgumentException('Scheduled task identity is incomplete.');
        }

        $this->name          = $name;
        $this->entityKey     = $entityKey;
        $this->correlationId = $correlationId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEntityKey(): string
    {
        return $this->entityKey;
    }

    public function getCorrelationId(): string
    {
        return $this->correlationId;
    }
}
