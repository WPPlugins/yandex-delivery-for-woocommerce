<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security\Contour;

/** A named deployment contour; its URL is never obtained from a request. */
final class Contour
{
    /** @var string */ private $name;
    /** @var string */ private $baseUrl;

    public function __construct(string $name, string $baseUrl)
    {
        $this->name = $name;
        $this->baseUrl = $baseUrl;
    }
    public function getName(): string
    {
        return $this->name;
    }
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }
}
