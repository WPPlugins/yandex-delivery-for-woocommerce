<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition;

final class ContractActivationNotice
{
    public static function html(?string $hintId = null): string
    {
        $id = null === $hintId ? '' : ' id="' . esc_attr($hintId) . '"';
        $html = '<div class="notice notice-warning inline" data-ydwc-contract-activation' . $id . '>';
        $html .= '<p><strong>' . esc_html__(
            'Activate your Yandex Delivery contract',
            'yandex-delivery-for-woocommerce',
        ) . '</strong></p>';
        $html .= '<p>' . esc_html__(
            'In your Yandex Delivery profile, add at least RUB 1,000 to your balance from your business bank account.',
            'yandex-delivery-for-woocommerce',
        ) . ' ' . esc_html__(
            'If you have already made the payment, wait for the funds to arrive.',
            'yandex-delivery-for-woocommerce',
        ) . '</p>';
        if (null !== $hintId) {
            $html .= '<p>' . esc_html__(
                'Once the contract is active, return to this order and click “Continue shipment”.',
                'yandex-delivery-for-woocommerce',
            ) . '</p>';
        }
        return $html . '<p><a href="https://dostavka.yandex.ru/account/" target="_blank" rel="noopener noreferrer">'
            . esc_html__('Open Yandex Delivery account', 'yandex-delivery-for-woocommerce') . '</a></p></div>';
    }
}
