<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Customer\Delivery;

/** Shared HTML/plain presentation over the same public view model. */
final class CustomerDeliveryRenderer
{
    public function renderHtml(CustomerDeliveryView $view): void
    {
        echo wp_kses_post($this->html($view));
    }

    public function html(CustomerDeliveryView $view): string
    {
        $html = '<section class="ydwc-customer-delivery" aria-labelledby="ydwc-customer-delivery-title"'
            . ' style="max-width:100%;overflow-wrap:anywhere">';
        $html .= '<h2 id="ydwc-customer-delivery-title">'
            . esc_html__('Yandex Delivery', 'yandex-delivery-for-woocommerce') . '</h2>';
        $html .= '<p><strong>' . esc_html($view->modeLabel()) . '</strong>';
        if (null !== $view->estimatedDays()) {
            $html .= '<br />' . esc_html(sprintf(
                /* translators: %d: estimated delivery time in days. */
                _n('%d delivery day', '%d delivery days', $view->estimatedDays(), 'yandex-delivery-for-woocommerce'),
                $view->estimatedDays(),
            ));
        }
        $html .= '</p><ol class="ydwc-customer-delivery__legs">';
        foreach ($view->legs() as $leg) {
            $html .= '<li><strong>' . esc_html(sprintf(
                /* translators: 1: shipment position, 2: total number of shipments. */
                __('Shipment %1$d of %2$d', 'yandex-delivery-for-woocommerce'),
                $leg->position(),
                $leg->count(),
            )) . ':</strong> ';
            $html .= '<span class="ydwc-customer-delivery__status" data-status-kind="'
                . esc_attr($leg->statusKind()) . '">' . esc_html($leg->statusLabel()) . '</span>';
            $html .= $this->htmlTracking($leg);
            if ($leg->isStale()) {
                $html .= '<br /><span class="ydwc-customer-delivery__stale">'
                    . esc_html__(
                        'Status may be out of date. Please check again later.',
                        'yandex-delivery-for-woocommerce',
                    )
                    . '</span>';
            }
            $html .= '</li>';
        }
        $html .= '</ol></section>';

        return $html;
    }

    public function plain(CustomerDeliveryView $view): string
    {
        $lines = [ __('Yandex Delivery', 'yandex-delivery-for-woocommerce'), $view->modeLabel() ];
        if (null !== $view->estimatedDays()) {
            $lines[] = sprintf(
                /* translators: %d: estimated delivery time in days. */
                _n('%d delivery day', '%d delivery days', $view->estimatedDays(), 'yandex-delivery-for-woocommerce'),
                $view->estimatedDays(),
            );
        }
        foreach ($view->legs() as $leg) {
            $line = sprintf(
                /* translators: 1: shipment position, 2: total number of shipments, 3: shipment status. */
                __('Shipment %1$d of %2$d: %3$s', 'yandex-delivery-for-woocommerce'),
                $leg->position(),
                $leg->count(),
                $leg->statusLabel(),
            );
            if (null !== $leg->trackingUrl()) {
                /* translators: %s: tracking number or URL. */
                $line .= ' — ' . sprintf(__('Tracking: %s', 'yandex-delivery-for-woocommerce'), $leg->trackingUrl());
            } elseif (null !== $leg->trackingNumber()) {
                /* translators: %s: tracking number or URL. */
                $line .= ' — ' . sprintf(__('Tracking: %s', 'yandex-delivery-for-woocommerce'), $leg->trackingNumber());
            }
            $lines[] = $line;
            if ($leg->isStale()) {
                $lines[] = __(
                    'Status may be out of date. Please check again later.',
                    'yandex-delivery-for-woocommerce',
                );
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function htmlTracking(CustomerDeliveryLeg $leg): string
    {
        if (null !== $leg->trackingUrl()) {
            return '<br /><a href="' . esc_url($leg->trackingUrl())
                . '" rel="noopener noreferrer">'
                . esc_html__('Track delivery', 'yandex-delivery-for-woocommerce') . '</a>';
        }
        if (null !== $leg->trackingNumber()) {
            return '<br />' . esc_html(sprintf(
                /* translators: %s: tracking number or URL. */
                __('Tracking: %s', 'yandex-delivery-for-woocommerce'),
                $leg->trackingNumber(),
            ));
        }

        return '';
    }
}
