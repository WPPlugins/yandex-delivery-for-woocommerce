<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Connection;

use InvalidArgumentException;
use Throwable;
use Yandex\Delivery\WooCommerce\Admin\Secrets\SecretStore;
use Yandex\Delivery\WooCommerce\Ports\DeliveryApiHttpException;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Security\Input\DeliveryToken;

/**
 * Verifies a complete connection candidate before it changes either stored
 * credential or stored connection settings.
 */
final class CandidateConnectionCheckAction
{
    private const MASK = '••••••••';

    /** @var SecretStore */
    private $secrets;

    /** @var CandidateWarehouseApiResolver */
    private $warehouseApis;

    /** @var ConnectionSettingsStore */
    private $settings;

    /** @var string */
    private $secretName;

    /** @var ErrorLogger|null */
    private $logger;

    public function __construct(
        SecretStore $secrets,
        CandidateWarehouseApiResolver $warehouseApis,
        ConnectionSettingsStore $settings,
        string $secretName,
        ?ErrorLogger $logger = null
    ) {
        $this->secrets       = $secrets;
        $this->warehouseApis = $warehouseApis;
        $this->settings      = $settings;
        $this->secretName    = $secretName;
        $this->logger        = $logger;
    }

    /**
     * @param string $credential Plaintext from an authorized server-side form
     *                            handler only. It is never included in a result.
     */
    public function check(
        string $contour,
        string $merchantId,
        string $credential,
        ?string $mapsBrowserKey = null
    ): ConnectionCheckResult {
        try {
            $candidate = new ConnectionSettings(Contour::from($contour), $merchantId, $mapsBrowserKey);
        } catch (InvalidArgumentException $exception) {
            return ConnectionCheckResult::failure(
                __('Connection settings are invalid.', 'yandex-delivery-for-woocommerce'),
            );
        }

        $replacement = $credential;
        $replaceSecret = ! $this->isRetainedCredential($credential);
        if (! $replaceSecret) {
            try {
                if (! $this->secrets->has($this->secretName)) {
                    return ConnectionCheckResult::failure(
                        __('Connection credentials are unavailable.', 'yandex-delivery-for-woocommerce'),
                    );
                }
                $replacement = $this->secrets->reveal($this->secretName);
            } catch (Throwable $exception) {
                $this->report('admin.connection_secret_read_failed', 'secret_read', $exception);
                return ConnectionCheckResult::failure(
                    __('Connection credentials are unavailable.', 'yandex-delivery-for-woocommerce'),
                );
            }
        }

        if (! is_string($replacement) || ! DeliveryToken::isValid($replacement)) {
            return ConnectionCheckResult::failure(
                __('Connection credentials are unavailable.', 'yandex-delivery-for-woocommerce'),
            );
        }

        try {
            $warehouses = $this->warehouseApis
                ->forCandidate($candidate->contour(), $replacement)
                ->listWarehouses($candidate->merchantId());
        } catch (Throwable $exception) {
            $this->report('admin.connection_check_failed', 'connection_check', $exception);
            // API and transport details may contain sensitive provider context.
            return ConnectionCheckResult::failure(
                __('Connection check failed. Existing credentials were kept.', 'yandex-delivery-for-woocommerce'),
            );
        }

        /*
         * There are intentionally no writes before the complete candidate has
         * passed. The retained-credential path does not rewrite SecretStore.
         */
        $previousSecret = null;
        $hadPreviousSecret = false;
        if ($replaceSecret) {
            try {
                $hadPreviousSecret = $this->secrets->has($this->secretName);
                $previousSecret = $hadPreviousSecret ? $this->secrets->reveal($this->secretName) : null;
                $this->secrets->replace($this->secretName, $replacement);
                $this->settings->save($candidate);
            } catch (Throwable $exception) {
                $this->report('admin.connection_save_failed', 'connection_save', $exception);
                try {
                    if ($hadPreviousSecret && is_string($previousSecret)) {
                        $this->secrets->replace($this->secretName, $previousSecret);
                    } else {
                        $this->secrets->remove($this->secretName);
                    }
                } catch (Throwable $rollbackFailure) {
                    $this->report('admin.connection_rollback_failed', 'connection_rollback', $rollbackFailure);
                    // Never expose either persistence failure or a secret.
                }

                return ConnectionCheckResult::failure(
                    __(
                        'Connection settings could not be saved. Existing credentials were kept.',
                        'yandex-delivery-for-woocommerce',
                    ),
                );
            }
        } else {
            try {
                $this->settings->save($candidate);
            } catch (Throwable $exception) {
                $this->report('admin.connection_save_failed', 'connection_save', $exception);
                return ConnectionCheckResult::failure(
                    __(
                        'Connection settings could not be saved. Existing credentials were kept.',
                        'yandex-delivery-for-woocommerce',
                    ),
                );
            }
        }

        return ConnectionCheckResult::success($warehouses);
    }

    private function report(string $code, string $operation, Throwable $failure): void
    {
        if (null === $this->logger) {
            return;
        }
        try {
            $this->logger->error($code, [
                'component'    => 'admin',
                'operation'    => $operation,
                'failure_type' => get_class($failure),
                'http_status' => $failure instanceof DeliveryApiHttpException ? $failure->getStatusCode() : null,
            ]);
        } catch (Throwable $loggingFailure) {
        }
    }

    private function isRetainedCredential(string $credential): bool
    {
        return '' === trim($credential, ' ') || self::MASK === $credential;
    }
}
