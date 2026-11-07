<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Connection;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Security\Contour\MerchantIdRequirement;
use Yandex\Delivery\WooCommerce\Security\Input\PlainTextIdentifier;

/**
 * The complete non-secret state which may be saved after a successful check.
 */
final class ConnectionSettings
{
    /** @var Contour */
    private $contour;

    /** @var string */
    private $merchantId;

    /** @var string|null */
    private $mapsBrowserKey;

    public function __construct(Contour $contour, string $merchantId, ?string $mapsBrowserKey = null)
    {
        if ('' !== trim($merchantId) && ! PlainTextIdentifier::isValid($merchantId)) {
            throw new InvalidArgumentException('The merchant identifier is invalid for the selected contour.');
        }
        $merchantId = trim($merchantId);
        if (
            ! MerchantIdRequirement::isSatisfied($contour->value(), $merchantId)
            || 191 < strlen($merchantId)
            || preg_match('/[\x00-\x1F\x7F]/', $merchantId)
        ) {
            throw new InvalidArgumentException('The merchant identifier is invalid for the selected contour.');
        }

        if (null !== $mapsBrowserKey) {
            if ('' !== trim($mapsBrowserKey) && ! PlainTextIdentifier::isValid($mapsBrowserKey, 512)) {
                throw new InvalidArgumentException('The Maps browser key is invalid.');
            }
            $mapsBrowserKey = trim($mapsBrowserKey);
            if (512 < strlen($mapsBrowserKey) || preg_match('/[\x00-\x1F\x7F]/', $mapsBrowserKey)) {
                throw new InvalidArgumentException('The Maps browser key is invalid.');
            }
        }

        $this->contour        = $contour;
        $this->merchantId     = $merchantId;
        $this->mapsBrowserKey = $mapsBrowserKey;
    }

    public function contour(): Contour
    {
        return $this->contour;
    }

    public function merchantId(): string
    {
        return $this->merchantId;
    }

    /**
     * Null means that an older caller omitted this field and the stored value
     * must be preserved. An empty string explicitly clears the browser key.
     */
    public function mapsBrowserKey(): ?string
    {
        return $this->mapsBrowserKey;
    }
}
