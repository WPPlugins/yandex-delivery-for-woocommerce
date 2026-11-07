<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Registry;

use Throwable;

/** Short-lived, current-user/site-scoped PRG feedback for one atomic document outcome. */
final class ShipmentRegistryBatchFeedbackStore
{
    /** @var string */ private $siteId;
    /** @var callable():int */ private $userId;
    /** @var callable(string,mixed,int):bool */ private $put;
    /** @var callable(string):mixed */ private $get;
    /** @var callable(string):bool */ private $delete;

    public function __construct(
        string $siteId,
        ?callable $userId = null,
        ?callable $put = null,
        ?callable $get = null,
        ?callable $delete = null
    ) {
        $this->siteId = $siteId;
        $this->userId = $userId ?? static function (): int {
            return function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        };
        $this->put = $put ?? static function (string $key, $value, int $ttl): bool {
            return function_exists('set_transient') && (bool) set_transient($key, $value, $ttl);
        };
        $this->get = $get ?? static function (string $key) {
            return function_exists('get_transient') ? get_transient($key) : false;
        };
        $this->delete = $delete ?? static function (string $key): bool {
            return function_exists('delete_transient') && (bool) delete_transient($key);
        };
    }

    public function put(ShipmentRegistryDocumentBatchResult $result): ?string
    {
        try {
            $token = bin2hex(random_bytes(16));
            $saved = call_user_func($this->put, $this->key($token), $result, 300);

            return $saved ? $token : null;
        } catch (Throwable $exception) {
            return null;
        }
    }

    public function take(string $token): ?ShipmentRegistryDocumentBatchResult
    {
        if (1 !== preg_match('/^[a-f0-9]{32}$/D', $token)) {
            return null;
        }
        $key = $this->key($token);
        try {
            $value = call_user_func($this->get, $key);
            call_user_func($this->delete, $key);
        } catch (Throwable $exception) {
            return null;
        }

        return $value instanceof ShipmentRegistryDocumentBatchResult ? $value : null;
    }

    private function key(string $token): string
    {
        $userId = call_user_func($this->userId);

        return 'ydwc_registry_feedback_' . substr(hash('sha256', $this->siteId . '|' . $userId . '|' . $token), 0, 40);
    }
}
