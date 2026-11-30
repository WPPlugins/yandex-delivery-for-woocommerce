<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Application\Shipment\Concurrency\ShipmentLock;
use Yandex\Delivery\WooCommerce\Application\Shipment\Confirm\DeliveryApiConfirmShipmentGateway;
use Yandex\Delivery\WooCommerce\Application\Shipment\Create\CreateShipmentOffer;
use Yandex\Delivery\WooCommerce\Application\Shipment\PlacePlan\ShipmentPlacePlanResolver;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Shipment\Handoff\ShipmentInputRuntime;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\PlacePlan\WpdbPlacePlanRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Confirmation\WpdbShipmentConfirmationStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Input\WpdbShipmentInputStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Shipment\Status\WpdbShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\WpdbShipmentRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;

/** Builds the sole WordPress shipment-input and shipment-execution graph. */
final class ShipmentExecutionRuntimeFactory
{
    private function __construct()
    {
    }

    public static function createForWordPress(
        ?ShipmentRuntimeConfiguration $configuration = null,
        ?ErrorLogger $logger = null
    ): ShipmentExecutionComposition {
        global $wpdb;

        if (! $wpdb instanceof \wpdb || ! is_string($wpdb->prefix) || '' === $wpdb->prefix) {
            throw new InvalidArgumentException('A valid WordPress database connection is required.');
        }

        $logger = $logger ?? new WooCommerceErrorLogger();
        $tables = new TableNames($wpdb->prefix);
        $inputStore = new WpdbShipmentInputStore($wpdb, $tables);
        $placePlans = new ShipmentPlacePlanResolver(new WpdbPlacePlanRepository($wpdb, $tables->placePlans()));
        $inputs = new ShipmentInputRuntime(
            $inputStore,
            null,
            null,
            null,
            null,
            null,
            null,
            $placePlans,
        );
        /* Its constructor owns the current-blog read. */
        $shipments = new WpdbShipmentRepository($wpdb, $tables);
        $polling = new WpdbShipmentStatusPollingStore($wpdb, $tables);
        $confirmations = new WpdbShipmentConfirmationStore(
            $wpdb,
            $tables,
            null === $configuration ? null : static function (ShipmentKey $key) use ($polling, $configuration): void {
                $serialized = $key->toKey();
                if (null === $polling->find($serialized)) {
                    $polling->save(new ShipmentStatusPollingAttempt(
                        $serialized,
                        (string) $key->getOrderId(),
                        $configuration->maxRetries(),
                    ));
                }
            },
        );
        $provider = new WordPressShipmentDeliveryApiProvider($logger);
        $api = new LazyDeliveryApi($provider);

        $execution = new ShipmentExecutionRuntime(
            $inputs,
            new CreateShipmentOffer($shipments, new DeliveryApiCreateShipmentOfferGateway($api)),
            $shipments,
            $confirmations,
            new DeliveryApiConfirmShipmentGateway($api),
            new ShipmentLock(new WpLock(), 300),
            $logger,
            $api,
        );

        return new ShipmentExecutionComposition(
            $inputs,
            $execution,
            $api,
            $provider,
            $provider,
            $provider,
            $provider,
        );
    }
}
