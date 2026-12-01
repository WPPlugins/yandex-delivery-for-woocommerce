<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Merchant\Runtime;

use Yandex\Delivery\WooCommerce\Checkout\Package\Mapping\MappedItem;

final class PackingControls
{
    /** @param array<int, MappedItem> $lines */
    public static function render(array $lines): string
    {
        $html = '<div class="ydwc-packing-heading"><h4>'
            . esc_html__('Order items', 'yandex-delivery-for-woocommerce') . '</h4><span aria-live="polite">'
            . esc_html__('Allocated', 'yandex-delivery-for-woocommerce')
            . ' <strong data-ydwc-progress></strong></span></div>';
        foreach ($lines as $index => $line) {
            $parcel = $line->getParcel();
            $html .= '<div class="ydwc-packing-product" data-ydwc-product="' . (int) $index
                . '" data-quantity="' . $line->getQuantity() . '"';
            if (null !== $parcel) {
                $html .= ' data-length="' . $parcel->getLengthMillimeters() . '"'
                    . ' data-width="' . $parcel->getWidthMillimeters() . '"'
                    . ' data-height="' . $parcel->getHeightMillimeters() . '"'
                    . ' data-line-weight="' . esc_attr($parcel->exactWeight()->decimal()) . '"';
            }
            $html .= '><div><strong>' . esc_html($line->getName()) . '</strong> × ' . $line->getQuantity()
                . '<div>' . esc_html__('Remaining', 'yandex-delivery-for-woocommerce')
                . ' <span data-ydwc-remaining></span></div></div><button type="button" class="button" data-ydwc-pack>'
                . esc_html__('Pack item', 'yandex-delivery-for-woocommerce') . '</button></div>';
        }
        $html .= '<p class="description">' . esc_html__(
            'Drag items into packages or use the buttons to choose a package and quantity.',
            'yandex-delivery-for-woocommerce',
        ) . '</p><div class="ydwc-packing-tools">';
        $html .= '<button type="button" class="button" data-ydwc-add-place>'
            . esc_html__('Add another package', 'yandex-delivery-for-woocommerce') . '</button>';
        $html .= '<button type="button" class="button" data-ydwc-combine>'
            . esc_html__('Pack together', 'yandex-delivery-for-woocommerce') . '</button>';
        $html .= '<button type="button" class="button" data-ydwc-separate>'
            . esc_html__('One package per item line', 'yandex-delivery-for-woocommerce') . '</button></div>';

        $title = esc_attr__('Move order item', 'yandex-delivery-for-woocommerce');

        return $html . '<dialog class="ydwc-packing-picker" aria-label="' . $title . '"><h4 data-ydwc-picker-name></h4>'
            . '<label>' . esc_html__('Package', 'yandex-delivery-for-woocommerce') . '<select></select></label>'
            . '<label>' . esc_html__('Quantity in package', 'yandex-delivery-for-woocommerce')
            . '<input type="number" min="1" step="1" required></label><div class="ydwc-packing-tools">'
            . '<button type="button" class="button" data-ydwc-apply>'
            . esc_html__('Pack item', 'yandex-delivery-for-woocommerce') . '</button>'
            . '<button type="button" class="button" data-ydwc-dismiss>'
            . esc_html__('Cancel', 'yandex-delivery-for-woocommerce') . '</button></div></dialog>';
    }
}
