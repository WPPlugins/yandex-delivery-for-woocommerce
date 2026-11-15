<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Email;

use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

/** A customer notification using the shop's standard WooCommerce email layout. */
final class ShipmentTrackingEmail extends \WC_Email
{
    public const ID = 'yandex_delivery_tracking';

    private string $trackingNumber = '';
    private ?string $trackingUrl = null;

    public function __construct()
    {
        $this->id = self::ID;
        $this->customer_email = true;
        $this->title = __('Yandex Delivery: order tracking', 'yandex-delivery-for-woocommerce');
        $this->description = __(
            'Sent to the customer when a shipment tracking number becomes available, including before handover.',
            'yandex-delivery-for-woocommerce',
        );
        $this->template_base = __DIR__ . '/templates/';
        $this->template_html = 'emails/yandex-delivery-tracking.php';
        $this->template_plain = 'emails/plain/yandex-delivery-tracking.php';
        $this->placeholders = [ '{order_number}' => '' ];
        parent::__construct();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce email API override.
    public function get_default_subject(): string
    {
        return __(
            '[{site_title}] Information about order #{order_number}',
            'yandex-delivery-for-woocommerce',
        );
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce email API override.
    public function get_default_heading(): string
    {
        return __(
            'Delivery information for order #{order_number}',
            'yandex-delivery-for-woocommerce',
        );
    }

    public function sendTracking(\WC_Order $order, string $number, ?string $url): bool
    {
        $this->setup_locale();
        try {
            $this->object = $order;
            $this->recipient = $order->get_billing_email();
            $this->placeholders['{order_number}'] = $order->get_order_number();
            $this->trackingNumber = ctype_digit($number) ? 'LO-' . $number : $number;
            $this->trackingUrl = null !== $url && SafeWebUrl::isSafe($url) ? $url : null;

            // send_notification() is not available in the minimum supported WooCommerce version.
            return $this->is_enabled() && $this->get_recipient() && $this->send(
                $this->get_recipient(),
                $this->get_subject(),
                $this->get_content(),
                $this->get_headers(),
                $this->get_attachments(),
            );
        } finally {
            $this->restore_locale();
        }
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce email API override.
    public function get_content_html(): string
    {
        return wc_get_template_html($this->template_html, $this->templateArguments(false), '', $this->template_base);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WooCommerce email API override.
    public function get_content_plain(): string
    {
        return wc_get_template_html($this->template_plain, $this->templateArguments(true), '', $this->template_base);
    }

    /** @return array<string, mixed> */
    private function templateArguments(bool $plainText): array
    {
        return [
            'order' => $this->object,
            'email' => $this,
            'email_heading' => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'tracking_number' => $this->trackingNumber,
            'tracking_url' => $this->trackingUrl,
            'sent_to_admin' => false,
            'plain_text' => $plainText,
        ];
    }
}
