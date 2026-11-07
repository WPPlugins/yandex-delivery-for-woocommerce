<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Admin\Shipment\Panel;

use Yandex\Delivery\WooCommerce\Domain\Dto\ShipmentExecutionResult;
use Yandex\Delivery\WooCommerce\Domain\Model\Shipment;

/**
 * Read-only presentation of the persisted shipment snapshot for an order.
 */
final class ShipmentPanel
{
    private const TIMELINE_LIMIT = 8;

    /** @var ShipmentLabelMapper */
    private $labels;

    public function __construct(?ShipmentLabelMapper $labels = null)
    {
        $this->labels = $labels ?? new ShipmentLabelMapper();
    }

    /**
     * Renders data already persisted on the shipment aggregate. This deliberately
     * has no collaborator capable of transitioning or refreshing the shipment.
     */
    public function render(Shipment $shipment): string
    {
        $tracking = $this->safeTrackingUrl($shipment->getTrackingUrl());
        $status   = $this->labels->providerStatus($shipment->getLogisticsStatus());

        $html  = '<section class="yandex-delivery-shipment-panel">';
        $html .= '<dl class="yandex-delivery-shipment-panel__summary">';
        $html .= $this->definition(
            __('Shipment state', 'yandex-delivery-for-woocommerce'),
            $this->labels->shipmentState($shipment->getState()->getValue()),
        );
        $html .= $this->definition(__('Delivery status', 'yandex-delivery-for-woocommerce'), $status);
        $html .= '</dl>';

        if (null !== $tracking) {
            $html .= '<p class="yandex-delivery-shipment-panel__tracking"><a href="';
            $html .= $this->escapeUrl($tracking) . '">';
            $html .= esc_html__('Track shipment', 'yandex-delivery-for-woocommerce') . '</a></p>';
        }

        $html .= '<h3>' . esc_html__('Shipment history', 'yandex-delivery-for-woocommerce') . '</h3>';
        $html .= '<ol class="yandex-delivery-shipment-panel__timeline">';
        $timeline = array_slice($shipment->getExecutionTimeline(), -self::TIMELINE_LIMIT);
        foreach ($timeline as $event) {
            $html .= $this->timelineItem($event);
        }
        $html .= '</ol>';

        if ([] === $timeline) {
            $html .= '<p class="yandex-delivery-shipment-panel__empty">';
            $html .= esc_html__('No shipment events yet.', 'yandex-delivery-for-woocommerce') . '</p>';
        }

        return $html . '</section>';
    }

    /** Human event history without provider evidence or internal identities. */
    public function renderHistory(Shipment $shipment): string
    {
        $timeline = array_slice($shipment->getExecutionTimeline(), -self::TIMELINE_LIMIT);
        if ([] === $timeline) {
            return '<p class="yandex-delivery-shipment-panel__empty">'
                . esc_html__('No shipment events yet.', 'yandex-delivery-for-woocommerce') . '</p>';
        }
        $html = '<ol class="yandex-delivery-shipment-panel__timeline">';
        foreach ($timeline as $event) {
            $html .= $this->timelineItem($event);
        }

        return $html . '</ol>';
    }

    /** Safe local identifiers live only in the explicitly technical disclosure. */
    public function renderTechnical(Shipment $shipment): string
    {
        $html = '<dl class="yandex-delivery-shipment-panel__summary">';
        $html .= $this->definition(
            __('Shipment state', 'yandex-delivery-for-woocommerce'),
            $this->labels->shipmentState($shipment->getState()->getValue()),
        );
        if (null !== $shipment->getRequestId()) {
            $html .= $this->definition(__('Request ID', 'yandex-delivery-for-woocommerce'), $shipment->getRequestId());
        }

        return $html . '</dl>';
    }

    private function definition(string $term, string $description): string
    {
        return '<dt>' . $this->escape($term) . '</dt><dd>' . $this->escape($description) . '</dd>';
    }

    private function timelineItem(ShipmentExecutionResult $event): string
    {
        $label    = $this->labels->eventType($event->getEventType());
        $outcome  = $this->labels->eventOutcome($event->getOutcome());
        $evidence = $this->redactEvidence($event->getEvidence());

        return '<li><strong>' . $this->escape($label) . '</strong> '
            . '<span class="yandex-delivery-shipment-panel__outcome">' . $this->escape($outcome) . '</span> '
            . '<span class="yandex-delivery-shipment-panel__evidence">' . $this->escape($evidence) . '</span></li>';
    }

    private function redactEvidence(string $evidence): string
    {
        // Execution evidence is provider-controlled free-form data. The event label
        // and outcome remain useful timeline context; never render this raw field.
        return __('Private details hidden.', 'yandex-delivery-for-woocommerce');
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function safeTrackingUrl(?string $url): ?string
    {
        if (null === $url || '' === trim($url)) {
            return null;
        }

        $url    = trim($url);
        $scheme = wp_parse_url($url, PHP_URL_SCHEME);
        if (
            ! is_string($scheme)
            || ! in_array(strtolower($scheme), [ 'http', 'https' ], true)
            || false === filter_var($url, FILTER_VALIDATE_URL)
        ) {
            return null;
        }

        return $url;
    }

    private function escapeUrl(string $url): string
    {
        return $this->escape($url);
    }
}
