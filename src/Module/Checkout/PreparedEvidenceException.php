<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Module\Checkout;

use InvalidArgumentException;
use Throwable;

/** Stable failure category for one canonical evidence boundary read. */
final class PreparedEvidenceException extends InvalidArgumentException
{
    public const HASH_INVALID = 'evidence_hash_invalid';
    public const MALFORMED = 'evidence_malformed';

    /** @var string */
    private $category;

    private function __construct(string $category, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->category = $category;
    }

    public static function hashInvalid(): self
    {
        return new self(self::HASH_INVALID, 'Prepared evidence hash is invalid.');
    }

    public static function malformed(Throwable $previous): self
    {
        $message = '' !== $previous->getMessage()
            ? $previous->getMessage()
            : 'Prepared evidence payload is malformed.';

        return new self(self::MALFORMED, $message, $previous);
    }

    public function category(): string
    {
        return $this->category;
    }
}
