<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http;

use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\Input\DeliveryToken;

/**
 * Immutable runtime settings for the Delivery API adapter.
 */
final class DeliveryApiConfiguration
{
    public const ENVIRONMENT_TEST       = 'test';
    public const ENVIRONMENT_PRODUCTION = 'production';

    /** @var string */
    private $environment;

    /** @var string */
    private $token;

    /** @var int */
    private $connectTimeout;

    /** @var int */
    private $timeout;

    /** @var int */
    private $quoteCacheTtl;

    public function __construct(
        string $environment,
        string $token,
        int $connectTimeout = 5,
        int $timeout = 20,
        int $quoteCacheTtl = 3600
    ) {
        /*
         * Keep the constructor argument tokenless before any validation can
         * throw. PHP includes scalar arguments in exception traces when args are
         * enabled; the property remains available for successful requests.
         */
        $rawToken    = $token;
        $this->token = $rawToken;
        $token       = '';

        if (self::ENVIRONMENT_TEST !== $environment && self::ENVIRONMENT_PRODUCTION !== $environment) {
            throw new DeliveryApiConfigurationException('Unknown Delivery API environment.');
        }

        if ('' === trim($rawToken)) {
            throw new DeliveryApiConfigurationException('Delivery API token is required.');
        }

        if (! DeliveryToken::isValid($rawToken)) {
            throw new DeliveryApiConfigurationException('Delivery API token contains invalid characters.');
        }

        if (0 >= $connectTimeout || 0 >= $timeout || $connectTimeout > $timeout || 0 >= $quoteCacheTtl) {
            throw new DeliveryApiConfigurationException('Delivery API timeouts are invalid.');
        }

        $this->environment    = $environment;
        $this->connectTimeout = $connectTimeout;
        $this->timeout        = $timeout;
        $this->quoteCacheTtl  = $quoteCacheTtl;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    /** A one-way account identity safe to use in cache/quote fingerprints. */
    public function getAccountFingerprint(): string
    {
        return hash('sha256', $this->token);
    }

    public function getBaseUrl(): string
    {
        return ContourRegistry::createDefault()->get($this->environment)->getBaseUrl();
    }

    public function getConnectTimeout(): int
    {
        return $this->connectTimeout;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function getQuoteCacheTtl(): int
    {
        return $this->quoteCacheTtl;
    }
}
