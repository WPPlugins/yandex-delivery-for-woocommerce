<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Checkout\Presentation;

/**
 * Projects a multi-leg Yandex group onto one Classic WooCommerce shipping row.
 *
 * WooCommerce does not expose a per-package render toggle. These methods are
 * called only from its public before/after shipping actions and package-name
 * filter, leaving the calculated packages, chosen methods and order lines
 * untouched.
 */
final class ClassicGroupPackageView
{
    /** @var UnifiedGroupPackageProjector */ private $projector;
    /** @var array<string, true> */ private $suppressed = [];
    /** @var array<string, string> */ private $hiddenSelections = [];
    /** @var bool */ private $active = false;
    /** @var bool */ private $suppressCurrent = false;
    /** @var string|null */ private $currentPackageKey;
    /** @var int|null */ private $bufferLevel;

    public function __construct(?UnifiedGroupPackageProjector $projector = null)
    {
        $this->projector = $projector ?? new UnifiedGroupPackageProjector();
    }

    /**
     * @param array<int|string, array<string, mixed>> $packages
     * @param array<int|string, mixed> $chosenShippingMethods
     */
    public function begin(
        array $packages,
        string $groupFingerprint,
        int $legCount,
        array $chosenShippingMethods = []
    ): void {
        $this->end();
        $keys = $this->projector->suppressedPackageKeys($packages, $groupFingerprint, $legCount);
        if ([] === $keys) {
            return;
        }
        $hiddenSelections = [];
        foreach ($keys as $key) {
            $chosen = $chosenShippingMethods[ $key ] ?? null;
            if (
                ! is_string($chosen)
                || ! $this->packageContainsPluginRate($packages[ $key ] ?? null, $chosen)
            ) {
                return;
            }
            $hiddenSelections[ $key ] = $chosen;
        }
        $this->suppressed = array_fill_keys($keys, true);
        $this->hiddenSelections = $hiddenSelections;
        $this->active           = true;
    }

    /**
     * @param mixed $packageName
     * @param mixed $packageIndex
     * @param mixed $package
     * @return mixed
     */
    public function filterPackageName($packageName, $packageIndex, $package)
    {
        unset($package);
        if (! $this->active || ! is_scalar($packageIndex)) {
            return $packageName;
        }

        $this->finishCurrentRow();
        ob_start();
        $this->bufferLevel       = ob_get_level();
        $packageKey              = (string) $packageIndex;
        $this->suppressCurrent   = isset($this->suppressed[ $packageKey ]);
        $this->currentPackageKey = $this->suppressCurrent ? $packageKey : null;

        return $packageName;
    }

    public function end(): void
    {
        $this->finishCurrentRow();
        $this->suppressed      = [];
        $this->hiddenSelections = [];
        $this->active          = false;
    }

    private function finishCurrentRow(): void
    {
        if (null === $this->bufferLevel) {
            return;
        }

        $expectedLevel = $this->bufferLevel;
        $suppress      = $this->suppressCurrent;
        $packageKey    = $this->currentPackageKey;
        $this->bufferLevel       = null;
        $this->suppressCurrent   = false;
        $this->currentPackageKey = null;

        if (ob_get_level() !== $expectedLevel) {
            // Another component left a nested buffer open. Keep the complete
            // row instead of risking partial markup or suppressing foreign UI.
            while (ob_get_level() >= $expectedLevel) {
                if (! ob_end_flush()) {
                    break;
                }
            }

            return;
        }

        $html = ob_get_clean();
        if (false !== $html && ! $suppress) {
            echo wp_kses($html, array_merge(wp_kses_allowed_html('post'), [
                'input' => [
                    'type' => true, 'name' => true, 'value' => true, 'id' => true,
                    'class' => true, 'checked' => true, 'disabled' => true,
                    'data-*' => true, 'aria-label' => true, 'aria-describedby' => true,
                ],
                'select' => [
                    'name' => true, 'id' => true, 'class' => true, 'disabled' => true,
                    'data-*' => true, 'aria-label' => true, 'aria-describedby' => true,
                ],
                'option' => [ 'value' => true, 'selected' => true, 'disabled' => true ],
            ]));
        } elseif ($suppress && null !== $packageKey && isset($this->hiddenSelections[ $packageKey ])) {
            echo '<input type="hidden" name="shipping_method[' . esc_attr($packageKey)
                . ']" data-index="' . esc_attr($packageKey)
                . '" value="' . esc_attr($this->hiddenSelections[ $packageKey ])
                . '" class="shipping_method" data-ydwc-group-companion="1" />';
        }
    }

    /** @param mixed $package */
    private function packageContainsPluginRate($package, string $chosen): bool
    {
        if (
            1 !== preg_match('/^yandex_delivery_(?:courier|pickup):(?:0|[1-9][0-9]*)$/', $chosen)
            || ! is_array($package)
            || ! is_array($package['rates'] ?? null)
        ) {
            return false;
        }
        foreach ($package['rates'] as $rate) {
            if (is_object($rate) && method_exists($rate, 'get_id') && hash_equals($chosen, (string) $rate->get_id())) {
                return true;
            }
        }

        return false;
    }
}
