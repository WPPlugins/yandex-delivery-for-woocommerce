<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Policy;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Admin\Settings\DeliveryProfileCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingProfileInstanceDocumentCodec;

/** Resolves exactly one complete owner: global profile or instance override. */
final class EffectiveShippingSettingsResolver
{
    /** @var callable */
    private $globalProfileReader;

    /** @var callable */
    private $instanceDocumentReader;

    /**
     * @param callable $globalProfileReader     Returns the persisted global delivery profile.
     * @param callable $instanceDocumentReader Receives the positive integer instance ID.
     */
    public function __construct(callable $globalProfileReader, callable $instanceDocumentReader)
    {
        $this->globalProfileReader = $globalProfileReader;
        $this->instanceDocumentReader = $instanceDocumentReader;
    }

    public function resolve(int $instanceId): EffectiveShippingSettings
    {
        if (1 > $instanceId) {
            throw new InvalidArgumentException('A positive shipping-method instance ID is required.');
        }

        $document = call_user_func($this->instanceDocumentReader, $instanceId);
        if (! is_array($document)) {
            throw new InvalidArgumentException('Shipping profile instance document is malformed.');
        }
        $document = ShippingProfileInstanceDocumentCodec::normalizeForResolution($document);

        if (ShippingProfileInstanceDocumentCodec::MODE_INHERIT === $document['profile_mode']) {
            $global = call_user_func($this->globalProfileReader);
            if (! is_array($global)) {
                throw new InvalidArgumentException('Global delivery profile is malformed.');
            }

            return EffectiveShippingSettings::fromResolvedProfile(
                $instanceId,
                EffectiveShippingSettings::OWNER_GLOBAL,
                DeliveryProfileCodec::normalize($global),
            );
        }

        return EffectiveShippingSettings::fromResolvedProfile(
            $instanceId,
            EffectiveShippingSettings::OWNER_INSTANCE_OVERRIDE,
            $document['profile_override'],
        );
    }
}
