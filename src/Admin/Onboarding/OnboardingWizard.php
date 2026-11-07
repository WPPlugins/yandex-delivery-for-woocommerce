<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuard;
use Yandex\Delivery\WooCommerce\Admin\Security\AdminMutationGuardResult;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Security\Contour\MerchantIdRequirement;

/**
 * Resumable onboarding workflow that keeps progress separate from settings.
 */
final class OnboardingWizard
{
    public const CAPABILITY   = 'manage_woocommerce';
    public const NONCE_ACTION = 'yandex_delivery_onboarding';
    public const STATE_VERSION = 1;
    private const ALLOWED_STEPS = [ 'connection', 'shipping', 'warehouse', 'catalog' ];

    /** @var AdminMutationGuard */
    private $guard;

    /** @var SettingsSchema */
    private $settingsSchema;

    /** @var OnboardingStateStore */
    private $stateStore;

    /** @var OnboardingSettingsStore */
    private $settingsStore;

    public function __construct(
        AdminMutationGuard $guard,
        SettingsSchema $settingsSchema,
        OnboardingStateStore $stateStore,
        OnboardingSettingsStore $settingsStore
    ) {
        $this->guard         = $guard;
        $this->settingsSchema = $settingsSchema;
        $this->stateStore    = $stateStore;
        $this->settingsStore = $settingsStore;
    }

    /**
     * Return a safe, normalized view of persisted workflow progress.
     *
     * @return array<string, mixed>
     */
    public function resume(): array
    {
        return $this->state();
    }

    /**
     * Mark one named step as complete. Repeating a completed step has no
     * persistence side effect, but remains an authorized admin mutation.
     *
     * @param mixed $nonce
     */
    public function completeStep(string $step, $nonce): OnboardingMutationResult
    {
        $state = $this->state();
        $authorization = $this->guard->authorize(self::CAPABILITY, self::NONCE_ACTION, $nonce);

        return $this->completeAuthorizedStep($step, $authorization, $state);
    }

    /**
     * Complete a step using authorization already established at the current
     * request boundary. The typed result prevents an untracked boolean bypass.
     *
     * @param array<string,mixed>|null $knownState
     */
    public function completeAuthorizedStep(
        string $step,
        AdminMutationGuardResult $authorization,
        ?array $knownState = null
    ): OnboardingMutationResult {
        $state = null === $knownState ? $this->state() : $knownState;
        if ($authorization->isDenied()) {
            return OnboardingMutationResult::denied(
                (string) $authorization->getErrorCode(),
                (string) $authorization->getErrorMessage(),
                $state,
            );
        }

        $step = trim($step);
        if (! in_array($step, self::ALLOWED_STEPS, true)) {
            throw new InvalidArgumentException('The onboarding step is invalid.');
        }

        if (in_array($step, $state['completed_steps'], true)) {
            return OnboardingMutationResult::success(false, $state);
        }

        $state['completed_steps'][] = $step;
        $state['finished']          = false;
        $this->stateStore->write($state);

        return OnboardingMutationResult::success(true, $state);
    }

    /**
     * Finish only the current run. The wizard never writes configuration: the
     * settings form and verified connection action remain its canonical owners.
     *
     * @param array<string, mixed> $settings
     * @param mixed                $nonce
     */
    public function finish(array $settings, $nonce): OnboardingMutationResult
    {
        $state = $this->state();
        $denial = $this->authorize($nonce, $state);
        if (null !== $denial) {
            return $denial;
        }

        $currentSettings = $this->settingsStore->read();
        $global = isset($currentSettings['global']) && is_array($currentSettings['global'])
            ? $currentSettings['global']
            : [];
        $merchantContextAvailable = MerchantIdRequirement::isSatisfied(
            (string) ($global['contour'] ?? ''),
            (string) ($global['merchant_id'] ?? ''),
        );
        if (! $merchantContextAvailable) {
            return OnboardingMutationResult::denied(
                'connection_required',
                __('A verified connection is required before setup can finish.', 'yandex-delivery-for-woocommerce'),
                $state,
            );
        }
        if ([] !== $settings && $this->settingsSchema->normalize($settings) !== $currentSettings) {
            return OnboardingMutationResult::denied(
                'settings_not_current',
                __('Setup cannot replace settings saved elsewhere.', 'yandex-delivery-for-woocommerce'),
                $state,
            );
        }
        foreach (self::ALLOWED_STEPS as $requiredStep) {
            if (! in_array($requiredStep, $state['completed_steps'], true)) {
                return OnboardingMutationResult::denied(
                    'setup_incomplete',
                    __('Complete every setup step before finishing.', 'yandex-delivery-for-woocommerce'),
                    $state,
                );
            }
        }

        if ($state['finished']) {
            return OnboardingMutationResult::success(false, $state);
        }

        $state['finished'] = true;
        $this->stateStore->write($state);

        return OnboardingMutationResult::success(true, $state);
    }

    /**
     * Start another run without changing the completed configuration.
     *
     * @param mixed $nonce
     */
    public function restart($nonce): OnboardingMutationResult
    {
        $state = $this->state();
        $denial = $this->authorize($nonce, $state);
        if (null !== $denial) {
            return $denial;
        }

        $restarted = $this->defaultState();
        if ($state === $restarted) {
            return OnboardingMutationResult::success(false, $state);
        }

        $this->stateStore->write($restarted);

        return OnboardingMutationResult::success(true, $restarted);
    }

    /**
     * @param mixed                $nonce
     * @param array<string, mixed> $state
     */
    private function authorize($nonce, array $state): ?OnboardingMutationResult
    {
        $result = $this->guard->authorize(self::CAPABILITY, self::NONCE_ACTION, $nonce);
        if ($result->isAuthorized()) {
            return null;
        }

        return OnboardingMutationResult::denied(
            (string) $result->getErrorCode(),
            (string) $result->getErrorMessage(),
            $state,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $stored = $this->stateStore->read();
        $state  = $this->defaultState();

        if (isset($stored['completed_steps']) && is_array($stored['completed_steps'])) {
            foreach ($stored['completed_steps'] as $step) {
                $step = is_string($step) ? trim($step) : '';
                if ('credentials' === $step) {
                    $step = 'connection';
                }
                if (
                    in_array($step, self::ALLOWED_STEPS, true)
                    && ! in_array($step, $state['completed_steps'], true)
                ) {
                    $state['completed_steps'][] = $step;
                }
            }
        }

        $state['finished'] = ! empty($stored['finished']);

        return $state;
    }

    /**
     * @return array{version: int, completed_steps: array<int, string>, finished: bool}
     */
    private function defaultState(): array
    {
        return [
            'version'         => self::STATE_VERSION,
            'completed_steps' => [],
            'finished'        => false,
        ];
    }
}
