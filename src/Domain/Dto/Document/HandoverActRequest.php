<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\Document;

use InvalidArgumentException;

/** Literal request shape for the handover-act endpoint. */
final class HandoverActRequest
{
    /** @var array<int, string> */
    private $requestIds;

    /** @var array<int, string> */
    private $requestCodes;

    /**
     * @param array<int, string> $requestIds
     * @param array<int, string> $requestCodes
     */
    public function __construct(array $requestIds = [], array $requestCodes = [])
    {
        $this->requestIds   = DocumentRequestIds::optional($requestIds, 'Handover-act request IDs are invalid.');
        $this->requestCodes = DocumentRequestIds::optional($requestCodes, 'Handover-act request codes are invalid.');
        if ([] === $this->requestIds && [] === $this->requestCodes) {
            throw new InvalidArgumentException('Handover-act request IDs or codes are required.');
        }
    }

    /** @return array<int, string> */
    public function getRequestIds(): array
    {
        return $this->requestIds;
    }

    /** @return array<int, string> */
    public function getRequestCodes(): array
    {
        return $this->requestCodes;
    }
}
