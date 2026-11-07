<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto\Document;

use InvalidArgumentException;

/** Literal request shape for the labels endpoint. */
final class LabelDocumentRequest
{
    public const GENERATE_TYPE_ONE  = 'one';
    public const GENERATE_TYPE_MANY = 'many';

    /** @var array<int, string> */
    private $requestIds;

    /** @var string */
    private $generateType;

    /** @var string */
    private $labelSize;

    /**
     * @param array<int, string> $requestIds
     */
    public function __construct(array $requestIds, string $generateType, string $labelSize)
    {
        $this->requestIds   = DocumentRequestIds::nonEmpty($requestIds, 'Label request IDs are required.');
        $this->generateType = $generateType;
        $this->labelSize    = $labelSize;

        if (! in_array($this->generateType, [ self::GENERATE_TYPE_ONE, self::GENERATE_TYPE_MANY ], true)) {
            throw new InvalidArgumentException('Label generate type is invalid.');
        }
        if (! in_array($this->labelSize, [ '210x297', '100x150', '75x120', '58x60', '58x40' ], true)) {
            throw new InvalidArgumentException('Label size is invalid.');
        }
    }

    /** @return array<int, string> */
    public function getRequestIds(): array
    {
        return $this->requestIds;
    }

    public function getGenerateType(): string
    {
        return $this->generateType;
    }

    public function getLabelSize(): string
    {
        return $this->labelSize;
    }
}
