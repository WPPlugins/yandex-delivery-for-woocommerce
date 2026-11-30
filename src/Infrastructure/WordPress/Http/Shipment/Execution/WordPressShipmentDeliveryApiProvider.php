<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Shipment\Execution;

use RuntimeException;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretCipher;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\WordPressOptionSecretStorage;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CourierPickup;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatedPickup;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\CreatePickupRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\CourierPickup\PickupOption;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\DocumentPayload;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\HandoverActRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\LabelDocumentRequest;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiConfiguration;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\DeliveryApiResponseMapper;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\CourierPickup\WpHttpCourierPickupApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Document\WpHttpShipmentDocumentApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\HttpTransport;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\PickupPoint\WpPickupPointApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\PickupPoint\WpLocationApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\CreateWarehouseRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\WpWarehouseApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpTransport;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\WpHttpYandexClient;
use Yandex\Delivery\WooCommerce\Ports\CourierPickupApi;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApi;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\PickupPointApi;
use Yandex\Delivery\WooCommerce\Ports\LocationApi;
use Yandex\Delivery\WooCommerce\Ports\ShipmentDocumentApi;
use Yandex\Delivery\WooCommerce\Ports\WarehouseApi;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\Contour\MerchantIdRequirement;

/**
 * Deferred server-owned DeliveryApi configuration.
 *
 * The closure deliberately prevents serialization of the provider (and its
 * eventually cached client), so no token-bearing state becomes serializable.
 */
final class WordPressShipmentDeliveryApiProvider implements
    ShipmentDocumentApi,
    CourierPickupApi,
    WarehouseApi,
    PickupPointApi,
    LocationApi
{
    /** @var mixed */
    private $serializationGuard;

    /** @var DeliveryApi|null */
    private $api;

    /** @var DeliveryApiConfiguration|null */
    private $configuration;

    /** @var HttpTransport|null */
    private $transport;

    /** @var ShipmentDocumentApi|null */
    private $documents;

    /** @var CourierPickupApi|null */
    private $courierPickups;

    /** @var WarehouseApi|null */
    private $warehouses;

    /** @var PickupPointApi|null */
    private $pickupPoints;
    /** @var LocationApi|null */
    private $locations;
    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(?ErrorLogger $logger = null)
    {
        /* Closures are intentionally not serializable, including after success. */
        $this->serializationGuard = static function (): void {
        };
        $this->api = null;
        $this->configuration = null;
        $this->transport = null;
        $this->documents = null;
        $this->courierPickups = null;
        $this->warehouses = null;
        $this->pickupPoints = null;
        $this->logger = $logger;
    }

    public function get(): DeliveryApi
    {
        if ($this->api instanceof DeliveryApi) {
            return $this->api;
        }

        $this->initialize();
        if (! $this->api instanceof DeliveryApi) {
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }

        return $this->api;
    }

    public function accountFingerprint(): string
    {
        $this->initialize();
        $configuration = $this->configuration;
        if (null === $configuration) {
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }

        return hash('sha256', $configuration->getEnvironment() . ':' . $configuration->getAccountFingerprint());
    }

    public function fetchLabels(LabelDocumentRequest $request): DocumentPayload
    {
        return $this->documents()->fetchLabels($request);
    }

    public function fetchHandoverAct(HandoverActRequest $request): DocumentPayload
    {
        return $this->documents()->fetchHandoverAct($request);
    }

    /** @return PickupOption[] */
    public function getPickupOptions(string $stationId): array
    {
        return $this->courierPickups()->getPickupOptions($stationId);
    }

    public function createPickup(CreatePickupRequest $request): CreatedPickup
    {
        return $this->courierPickups()->createPickup($request);
    }

    public function cancelPickup(string $pickupId): void
    {
        $this->courierPickups()->cancelPickup($pickupId);
    }

    /** @return array<string, CourierPickup> keyed by provider pickup ID */
    public function listScheduledPickups(string $stationId): array
    {
        return $this->courierPickups()->listScheduledPickups($stationId);
    }

    public function retrievePickup(string $pickupId): CourierPickup
    {
        return $this->courierPickups()->retrievePickup($pickupId);
    }

    /** @return Warehouse[] */
    public function listWarehouses(?string $merchantId = null): array
    {
        return $this->warehouses()->listWarehouses($merchantId);
    }

    public function createWarehouse(CreateWarehouseRequest $request): Warehouse
    {
        return $this->warehouses()->createWarehouse($request);
    }

    public function reconcileWarehouseCreation(CreateWarehouseRequest $request): ?Warehouse
    {
        return $this->warehouses()->reconcileWarehouseCreation($request);
    }

    public function search(
        \Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery $query
    ): \Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage {
        return $this->pickupPoints()->search($query);
    }

    public function findById(string $pickupPointId): \Yandex\Delivery\WooCommerce\Domain\Model\PickupPoint
    {
        return $this->pickupPoints()->findById($pickupPointId);
    }

    /** @return \Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\LocationVariant[] */
    public function detectLocations(string $location): array
    {
        $this->initialize();
        if (! $this->locations instanceof LocationApi) {
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }
        return $this->locations->detectLocations($location);
    }

    private function documents(): ShipmentDocumentApi
    {
        $this->initialize();
        if (! $this->documents instanceof ShipmentDocumentApi) {
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }

        return $this->documents;
    }

    private function courierPickups(): CourierPickupApi
    {
        $this->initialize();
        if (! $this->courierPickups instanceof CourierPickupApi) {
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }

        return $this->courierPickups;
    }

    private function warehouses(): WarehouseApi
    {
        $this->initialize();
        if (! $this->warehouses instanceof WarehouseApi) {
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }

        return $this->warehouses;
    }

    private function pickupPoints(): PickupPointApi
    {
        $this->initialize();
        if (! $this->pickupPoints instanceof PickupPointApi) {
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }

        return $this->pickupPoints;
    }

    /** Materialize the complete shared boundary atomically, or retain nothing. */
    private function initialize(): void
    {
        if (
            $this->api instanceof DeliveryApi
            && isset($this->configuration) && $this->configuration instanceof DeliveryApiConfiguration
            && isset($this->transport) && $this->transport instanceof HttpTransport
            && isset($this->serializationGuard) && is_callable($this->serializationGuard)
        ) {
            return;
        }

        try {
            $configuration = self::configuration();
            $transport = new WpHttpTransport($this->logger);
            $api = new WpHttpYandexClient(
                $configuration,
                $transport,
                new DeliveryApiResponseMapper($this->logger),
            );
            $documents = new WpHttpShipmentDocumentApi($configuration, $transport);
            $courierPickups = new WpHttpCourierPickupApi($configuration, $transport);
            $warehouses = new WpWarehouseApi(
                ContourRegistry::createDefault(),
                $configuration->getEnvironment(),
                $configuration->getToken(),
                $transport,
                $configuration->getTimeout(),
                $this->logger,
            );
            $pickupPoints = new WpPickupPointApi(
                ContourRegistry::createDefault(),
                $configuration->getEnvironment(),
                $configuration->getToken(),
                $transport,
                $configuration->getTimeout(),
            );
        } catch (\Throwable $exception) {
            /* Do not retain failures or expose configuration/provider details. */
            throw new RuntimeException('Shipment execution provider configuration is unavailable.');
        }

        $this->configuration = $configuration;
        $this->transport = $transport;
        $this->api = $api;
        $this->documents = $documents;
        $this->courierPickups = $courierPickups;
        $this->warehouses = $warehouses;
        $this->pickupPoints = $pickupPoints;
        $this->locations = new WpLocationApi($configuration, $transport);
    }

    private static function configuration(): DeliveryApiConfiguration
    {
        if (! function_exists('get_option')) {
            throw new RuntimeException('WordPress options are unavailable.');
        }

        $rawSettings = get_option(SettingsSchema::OPTION_NAME, []);
        if (! is_array($rawSettings)) {
            throw new RuntimeException('Shipment execution configuration is unavailable.');
        }

        /* Normalize the unmodified document before considering its semantics. */
        $settings = (new SettingsSchema(ContourRegistry::createDefault()))->normalize($rawSettings);
        if (! self::completeNormalizedSettings($rawSettings, $settings)) {
            throw new RuntimeException('Shipment execution configuration is unavailable.');
        }

        $token = (
            new SecretStore(new WordPressOptionSecretStorage(), SecretCipher::fromWordPress())
        )->reveal(SecretStore::DELIVERY_API_TOKEN);
        if (! is_string($token) || '' === trim($token)) {
            throw new RuntimeException('Shipment execution configuration is unavailable.');
        }

        return new DeliveryApiConfiguration(
            $settings['global']['contour'],
            $token,
        );
    }

    /**
     * A normalized document must still represent an explicitly persisted
     * complete server configuration. The raw document is inspected only after
     * it has passed through the T310 normalizer, never pre-parsed or merged.
     *
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $settings
     */
    private static function completeNormalizedSettings(array $raw, array $settings): bool
    {
        foreach ([ 'schema_version', 'global' ] as $key) {
            if (! array_key_exists($key, $raw)) {
                return false;
            }
        }
        if (SettingsSchema::VERSION !== $raw['schema_version'] || ! is_array($raw['global'])) {
            return false;
        }
        foreach ([ 'contour', 'maps_browser_key' ] as $key) {
            if (! array_key_exists($key, $raw['global'])) {
                return false;
            }
        }

        return isset($settings['global']['contour'], $settings['global']['merchant_id'])
            && is_string($settings['global']['contour'])
            && is_string($settings['global']['merchant_id'])
            && MerchantIdRequirement::isSatisfied(
                $settings['global']['contour'],
                $settings['global']['merchant_id'],
            );
    }
}
