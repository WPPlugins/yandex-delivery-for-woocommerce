<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Onboarding\Warehouse;

use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseProvisioningRecoveryState;
use Yandex\Delivery\WooCommerce\Application\Warehouse\Provision\WarehouseSetupResult;

/**
 * Converts the closed provisioning-core results into the small browser
 * contract.  The controller must never return a core result directly.
 */
final class WarehouseSetupPresenter
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param WarehouseSetupResult|WarehouseProvisioningRecoveryState $state
     * @return array<string, mixed>
     */
    public function present($state): array
    {
        $phase = $this->phase($state->phase());
        $mode  = $this->mode($state->mode());

        $result = [
            'schemaVersion'  => self::SCHEMA_VERSION,
            'phase'          => $phase,
            'mode'           => $mode,
            'allowedActions' => $this->actionsFor($phase, $state->allowedActions()),
            'errorCode'      => $this->errorCode($state->errorCode(), $phase),
        ];

        $stationId = $state->configuredStationId();
        if ('configured' === $phase && is_string($stationId) && '' !== trim($stationId)) {
            $result['configuredStationId'] = $stationId;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function denied(?string $errorCode): array
    {
        return [
            'schemaVersion'  => self::SCHEMA_VERSION,
            'phase'          => 'pending',
            'mode'           => null,
            'allowedActions' => [],
            'errorCode'      => $this->safeAuthorizationCode($errorCode),
        ];
    }

    private function phase(string $phase): string
    {
        return in_array(
            $phase,
            [ 'idle', 'error', 'pending', 'unknown', 'retry_ready', 'configured', 'recovery_corrupt' ],
            true,
        )
            ? $phase
            : 'recovery_corrupt';
    }

    private function mode(?string $mode): ?string
    {
        return in_array($mode, [ 'create', 'import' ], true) ? $mode : null;
    }

    /**
     * The server may narrow an action set, but it may never expand a phase's
     * fixed browser contract.
     *
     * @param string[] $actions
     * @return string[]
     */
    private function actionsFor(string $phase, array $actions): array
    {
        $permitted = [
            'idle'             => [ 'create', 'import' ],
            'error'            => [ 'create', 'import' ],
            'pending'          => [],
            'unknown'          => [ 'reconcile' ],
            'retry_ready'      => [ 'retry' ],
            'configured'       => [ 'create', 'import' ],
            'recovery_corrupt' => [],
        ];

        return array_values(array_intersect($permitted[ $phase ], $actions));
    }

    private function errorCode(?string $errorCode, string $phase): ?string
    {
        if ('recovery_corrupt' === $phase) {
            return 'recovery_corrupt';
        }

        return null === $errorCode ? null : 'warehouse_setup_failed';
    }

    private function safeAuthorizationCode(?string $errorCode): string
    {
        return in_array(
            $errorCode,
            [
                'authentication_required',
                'insufficient_capability',
                'invalid_nonce',
                'invalid_request',
                'authorization_unavailable',
            ],
            true,
        )
            ? $errorCode
            : 'authorization_unavailable';
    }
}
