<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Connection;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\WpWarehouseApi;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\WarehouseApi;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\Input\DeliveryToken;

/**
 * Materializes a Warehouse API for an unpersisted connection candidate.
 *
 * The candidate credential is deliberately accepted only as a method argument:
 * this resolver keeps no candidate state and never writes to SecretStore.
 */
final class CandidateWarehouseApiResolver
{
    /** @var ContourRegistry */
    private $contours;

    /** @var callable|null */
    private $factory;

    /** @var ErrorLogger|null */
    private $logger;

    /**
     * The optional factory is a narrow construction seam for non-production
     * transports. It receives an allowlisted contour value and a credential, and
     * must return a WarehouseApi. No production caller needs to supply it.
     */
    public function __construct(
        ContourRegistry $contours,
        ?callable $factory = null,
        ?ErrorLogger $logger = null
    ) {
        $this->contours = $contours;
        $this->factory  = $factory;
        $this->logger   = $logger;
    }

    /**
     * Build, but do not contact, an API client for this candidate.
     *
     * @throws InvalidArgumentException when the credential is empty or the
     *                                  supplied contour is not allowlisted.
     */
    public function forCandidate(Contour $contour, string $credential): WarehouseApi
    {
        if (! DeliveryToken::isValid($credential) || ! $this->contours->has($contour->value())) {
            $credential = '';
            throw new InvalidArgumentException('The candidate connection is invalid.');
        }

        if (null !== $this->factory) {
            $api = call_user_func($this->factory, $contour->value(), $credential);
            if (! $api instanceof WarehouseApi) {
                throw new InvalidArgumentException('The candidate Warehouse API is invalid.');
            }

            return $api;
        }

        return new WpWarehouseApi($this->contours, $contour->value(), $credential, null, 20, $this->logger);
    }
}
