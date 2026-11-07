<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

use Yandex\Delivery\WooCommerce\Admin\Onboarding\OnboardingWizard;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse\WarehouseSetupController;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse\WarehouseSetupPresenter;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\WordPressOptionOnboardingSettingsStore;
use Yandex\Delivery\WooCommerce\Admin\Onboarding\WordPressOptionOnboardingStateStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretCipher;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretStore;
use Yandex\Delivery\WooCommerce\Admin\Secrets\WordPressOptionSecretStorage;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseProvisioner;
use Yandex\Delivery\WooCommerce\Domain\Model\Warehouse;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\WpLock;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\TableNames;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\{
    DatabaseWarehouseProvisioningReservationStore,
};
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Database\Warehouse\DatabaseWarehouseRepository;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\CreateWarehouseRequest;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Http\Warehouse\WpWarehouseApi;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Logging\WooCommerceErrorLogger;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Warehouse\Provision\WordPressWarehouseProvisioningBindingStore;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\WarehouseApi;
use Yandex\Delivery\WooCommerce\Security\Contour\ContourRegistry;
use Yandex\Delivery\WooCommerce\Security\Contour\MerchantIdRequirement;

/**
 * The sole WordPress composition root for the warehouse setup controller.
 *
 * Provider access is deliberately deferred to the authorized provisioner
 * operation. Booting either admin or merchant composition must never contact
 * a provider.
 */
final class WarehouseSetupControllerFactory
{
    public static function createForWordPress(?ErrorLogger $logger = null): WarehouseSetupController
    {
        global $wpdb;

        $contours = ContourRegistry::createDefault();
        $guard = new AdminMutationGuard();
        $secrets = new SecretStore(new WordPressOptionSecretStorage(), SecretCipher::fromWordPress());
        $onboarding = new OnboardingWizard(
            $guard,
            new SettingsSchema($contours),
            new WordPressOptionOnboardingStateStore(),
            new WordPressOptionOnboardingSettingsStore(),
        );
        $tables = new TableNames((string) $wpdb->prefix);
        $lock = new WpLock();
        $logger = $logger ?? new WooCommerceErrorLogger();

        return new WarehouseSetupController(
            new WarehouseProvisioner(
                self::lazyApi($contours, $secrets, $logger),
                new DatabaseWarehouseRepository(
                    $wpdb,
                    $tables->warehouses(),
                    null,
                    $lock,
                    null,
                    $tables->warehouseProvisioning(),
                ),
                new DatabaseWarehouseProvisioningReservationStore(
                    $wpdb,
                    $tables->warehouseProvisioning(),
                    $tables->warehouses(),
                    null,
                    $lock,
                ),
                new WordPressWarehouseProvisioningBindingStore(),
                $logger,
            ),
            $onboarding,
            new WarehouseSetupPresenter(),
        );
    }

    private static function lazyApi(
        ContourRegistry $contours,
        SecretStore $secrets,
        ErrorLogger $logger
    ): WarehouseApi {
        $storedContour = static function (): string {
            return self::storedContour();
        };

        return new class ($contours, $secrets, $storedContour, $logger) implements WarehouseApi {
            /** @var ContourRegistry */ private $contours;
            /** @var SecretStore */ private $secrets;
            /** @var callable */ private $storedContour;
            /** @var ErrorLogger */ private $logger;

            public function __construct(
                ContourRegistry $contours,
                SecretStore $secrets,
                callable $storedContour,
                ErrorLogger $logger
            ) {
                $this->contours = $contours;
                $this->secrets = $secrets;
                $this->storedContour = $storedContour;
                $this->logger = $logger;
            }

            /** @return Warehouse[] */
            public function listWarehouses(?string $merchantId = null): array
            {
                return $this->api()->listWarehouses($merchantId);
            }

            public function createWarehouse(CreateWarehouseRequest $request): Warehouse
            {
                return $this->api()->createWarehouse($request);
            }

            public function reconcileWarehouseCreation(CreateWarehouseRequest $request): ?Warehouse
            {
                return $this->api()->reconcileWarehouseCreation($request);
            }

            private function api(): WpWarehouseApi
            {
                return new WpWarehouseApi(
                    $this->contours,
                    call_user_func($this->storedContour),
                    (string) $this->secrets->reveal(SecretStore::DELIVERY_API_TOKEN),
                    null,
                    20,
                    $this->logger,
                );
            }
        };
    }

    private static function storedContour(): string
    {
        $settings = (new WordPressOptionOnboardingSettingsStore())->read();
        $merchantContextAvailable = MerchantIdRequirement::isSatisfied(
            $settings['global']['contour'],
            $settings['global']['merchant_id'],
        );
        if (! $merchantContextAvailable) {
            throw new \RuntimeException('Verified Yandex Delivery connection settings are unavailable.');
        }

        return $settings['global']['contour'];
    }
}
