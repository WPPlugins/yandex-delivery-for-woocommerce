<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse;

use Yandex\Delivery\WooCommerce\Admin\Onboarding\OnboardingWizard;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuardResult;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseSetupResult;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseProvisioner;

/** Executes authorized warehouse setup commands and presents their state. */
final class WarehouseSetupController
{
    public const CAPABILITY = 'manage_woocommerce';
    public const NONCE_ACTION = 'yandex_delivery_warehouse_setup';
    public const ONBOARDING_STEP = 'warehouse';

    /** @var WarehouseProvisioner */
    private $provisioner;

    /** @var OnboardingWizard */
    private $onboarding;

    /** @var WarehouseSetupPresenter */
    private $presenter;

    public function __construct(
        WarehouseProvisioner $provisioner,
        OnboardingWizard $onboarding,
        WarehouseSetupPresenter $presenter
    ) {
        $this->provisioner = $provisioner;
        $this->onboarding  = $onboarding;
        $this->presenter   = $presenter;
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        return $this->presenter->present($this->provisioner->recoveryState());
    }

    /**
     * Execute a typed command whose capability and nonce meanings were already
     * established at the transport boundary.
     *
     * @return array<string, mixed>
     */
    public function executeAuthorized(
        WarehouseSetupCommand $command,
        AdminMutationGuardResult $access,
        AdminMutationGuardResult $onboardingAccess
    ): array {
        if ($access->isDenied()) {
            return $this->presenter->denied($access->getErrorCode());
        }
        if ($onboardingAccess->isDenied()) {
            return $this->presenter->denied($onboardingAccess->getErrorCode());
        }

        $result = $this->execute($command);
        $view   = $this->presenter->present($result);
        if ('configured' === $view['phase']) {
            $this->onboarding->completeAuthorizedStep(self::ONBOARDING_STEP, $onboardingAccess);
        }

        return $view;
    }

    private function execute(WarehouseSetupCommand $command): WarehouseSetupResult
    {
        if (WarehouseSetupCommand::CREATE === $command->operation()) {
            return $this->provisioner->create($command->request());
        }
        if (WarehouseSetupCommand::IMPORT === $command->operation()) {
            return $this->provisioner->import($command->stationId(), $command->merchantId());
        }
        if (WarehouseSetupCommand::RECONCILE === $command->operation()) {
            return $this->provisioner->reconcile();
        }
        if (WarehouseSetupCommand::RETRY === $command->operation()) {
            return $this->provisioner->retryCreate($command->request());
        }

        throw new \InvalidArgumentException('Unknown warehouse setup operation.');
    }
}
