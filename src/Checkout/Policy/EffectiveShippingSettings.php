<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Policy;

use InvalidArgumentException;
use JsonException;
use Yandex\Delivery\WooCommerce\Admin\Settings\DeliveryProfileCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;

/** Immutable effective delivery settings with one explicit active owner. */
final class EffectiveShippingSettings
{
    public const OWNER_GLOBAL = 'global';
    public const OWNER_INSTANCE_OVERRIDE = 'instance_override';
    private const REVISION_TAG = 'effective-shipping-settings-v1';

    /** @var int */
    private $instanceId;

    /** @var string */
    private $owner;

    /** @var array<string,mixed> */
    private $profile;

    /** @var CheckoutInstanceSettings */
    private $checkoutSettings;

    /** @var string */
    private $fingerprint;

    /** @param array<string,mixed> $profile */
    private function __construct(int $instanceId, string $owner, array $profile)
    {
        if (1 > $instanceId) {
            throw new InvalidArgumentException('A positive shipping-method instance ID is required.');
        }
        if (! in_array($owner, [ self::OWNER_GLOBAL, self::OWNER_INSTANCE_OVERRIDE ], true)) {
            throw new InvalidArgumentException('Effective shipping settings owner is unsupported.');
        }

        $this->instanceId = $instanceId;
        $this->owner = $owner;
        $this->profile = DeliveryProfileCodec::normalize($profile);
        $this->fingerprint = self::fingerprintFor($owner, $this->profile);
        $this->checkoutSettings = CheckoutInstanceSettings::fromResolvedArray(
            [ SettingsSchema::INSTANCE_TITLE => 'Yandex Delivery' ] + $this->profile['shipping'],
            $this->getRevision(),
        );
    }

    /** @param array<string,mixed> $profile */
    public static function fromResolvedProfile(int $instanceId, string $owner, array $profile): self
    {
        return new self($instanceId, $owner, $profile);
    }

    public function getInstanceId(): int
    {
        return $this->instanceId;
    }

    public function getOwner(): string
    {
        return $this->owner;
    }

    /** @return array{instance_id:int,owner:string,profile_contract_version:int,profile_schema_version:int} */
    public function getProvenance(): array
    {
        return [
            'instance_id' => $this->instanceId,
            'owner' => $this->owner,
            'profile_contract_version' => 1,
            'profile_schema_version' => $this->profile['schema_version'],
        ];
    }

    /** @return array<string,mixed> */
    public function getProfile(): array
    {
        return $this->profile;
    }

    public function getCheckoutSettings(): CheckoutInstanceSettings
    {
        return $this->checkoutSettings;
    }

    public function getCourierTitle(): string
    {
        return $this->profile['shipping'][ SettingsSchema::INSTANCE_COURIER_TITLE ];
    }

    public function getPickupTitle(): string
    {
        return $this->profile['shipping'][ SettingsSchema::INSTANCE_PICKUP_TITLE ];
    }

    /** @return array<string,string|bool> */
    public function getProductPhysicalFallback(): array
    {
        return $this->profile['product_physical_fallback'];
    }

    /** @return array{fitting:bool,particular_items_refuse:bool} */
    public function getItemServices(): array
    {
        return $this->profile['item_services'];
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getRevision(): string
    {
        return self::REVISION_TAG . ':' . $this->fingerprint;
    }

    /** @param array<string,mixed> $profile */
    private static function fingerprintFor(string $owner, array $profile): string
    {
        $payload = self::canonicalize([
            'codec' => self::REVISION_TAG,
            'owner' => $owner,
            'profile' => $profile,
        ]);

        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical JSON requires throwing errors and exact flags.
            $json = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Effective shipping settings cannot be fingerprinted.');
        }

        return hash('sha256', $json);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }
        $canonical = [];
        foreach ($value as $key => $child) {
            $canonical[ $key ] = self::canonicalize($child);
        }
        if ([] !== $value && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($canonical, SORT_STRING);
        }

        return $canonical;
    }
}
