<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\Admin;

use InvalidArgumentException;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Composition\ContractActivationNotice;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ContractActivation;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\HandoffSettings;
use Yandex\Delivery\WooCommerce\Admin\Warehouse\CourierPickup\CourierPickupPageRenderer;
use Yandex\Delivery\WooCommerce\Checkout\Policy\PaymentMethodMapping;
use Yandex\Delivery\WooCommerce\Admin\Settings\DeliveryProfileCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsSchema;
use Yandex\Delivery\WooCommerce\Admin\Settings\QuickSetupFormCodec;
use Yandex\Delivery\WooCommerce\Admin\Settings\SettingsOverview;
use Yandex\Delivery\WooCommerce\Admin\Settings\ShippingInstanceOverview;
use Yandex\Delivery\WooCommerce\Application\Shipment\Runtime\ShipmentRuntimeConfiguration;
use Yandex\Delivery\WooCommerce\Domain\Policy\PaymentDecision;
use Yandex\Delivery\WooCommerce\Domain\Policy\PricingPolicy;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Settings\ShipmentRuntime\ShipmentRuntimeSettingsCodec;
use Yandex\Delivery\WooCommerce\Security\SafeWebUrl;

// phpcs:disable Generic.Files.LineLength.TooLong -- Keep translatable messages as literal extraction keys.

/** Renders the focused Yandex Delivery settings pages from canonical read-only snapshots. */
final class SettingsPageRenderer
{
    private const PAGE_QUICK_SETUP = 'quick_setup';
    private const PAGE_DELIVERY_PROFILE = 'delivery_profile';
    private const PAGE_PAYMENT_METHODS = 'payment_methods';
    private const PAGE_AUTOMATION = 'automation';
    private const PAGE_ADVANCED = 'advanced';

    /**
     * Backward-compatible entry point. The former all-in-one surface is now the
     * Quick Setup page; runtime and fine-profile settings have dedicated pages.
     *
     * @param array<string,mixed>  $settings
     * @param array<string,string> $paymentGateways
     */
    public function render(
        SettingsOverview $overview,
        array $settings,
        string $secretField,
        string $connectionAction,
        string $ajaxUrl,
        string $shippingSettingsUrl,
        ?ShipmentRuntimeConfiguration $runtime = null,
        string $runtimeAction = 'yandex_delivery_runtime_settings_save',
        bool $runtimeWritable = true,
        ?string $merchantGuideUrl = null,
        array $paymentGateways = []
    ): void {
        $this->renderQuickSetup(
            $overview,
            $settings,
            $secretField,
            $connectionAction,
            $ajaxUrl,
            $shippingSettingsUrl,
            'admin.php?page=yandex-delivery-warehouses',
            [],
            $merchantGuideUrl,
        );
    }

    /**
     * @param array<string,mixed>  $settings
     * @param array<string,string> $pageUrls
     */
    public function renderQuickSetup(
        SettingsOverview $overview,
        array $settings,
        string $secretField,
        string $connectionAction,
        string $ajaxUrl,
        string $shippingSettingsUrl,
        string $warehouseRegistryUrl,
        array $pageUrls = [],
        ?string $merchantGuideUrl = null,
        string $shipmentRegistryUrl = 'admin.php?page=yandex-delivery-shipments',
        string $handoffNonce = ''
    ): void {
        $global = isset($settings['global']) && is_array($settings['global']) ? $settings['global'] : [];
        $contour = isset($global['contour']) ? (string) $global['contour'] : 'test';
        $mapsKey = isset($global['maps_browser_key']) ? (string) $global['maps_browser_key'] : '';
        $profile = isset($settings['delivery_profile']) && is_array($settings['delivery_profile'])
            ? DeliveryProfileCodec::normalize($settings['delivery_profile'])
            : DeliveryProfileCodec::defaults();
        $pageUrls = $this->pageUrls($pageUrls);

        $this->renderPageStart(
            __('Yandex Delivery Quick Setup', 'yandex-delivery-for-woocommerce'),
            __('Connect the store, choose how you hand over orders, then configure delivery in WooCommerce shipping zones.', 'yandex-delivery-for-woocommerce'),
            self::PAGE_QUICK_SETUP,
            $pageUrls,
            $merchantGuideUrl,
        );
        $readiness = $this->readiness(
            $overview,
            $shippingSettingsUrl,
            $profile,
            $warehouseRegistryUrl,
            $pageUrls[ self::PAGE_ADVANCED ],
            $shipmentRegistryUrl,
        );
        $this->renderReadiness($readiness);
        $this->renderConnection(
            $overview,
            $contour,
            $mapsKey,
            $secretField,
            $connectionAction,
            $ajaxUrl,
        );
        $this->renderWarehouses($overview, $warehouseRegistryUrl, $handoffNonce);
        $this->renderQuickProfile(
            $profile,
            $settings,
            $pageUrls[ self::PAGE_DELIVERY_PROFILE ],
            $overview->isConnectionConfigured()
                && $overview->hasDeliverySource()
                && ! $overview->isPickupPresentationReady(),
        );
        $this->renderShippingInstances($overview, $shippingSettingsUrl);
        echo '</div>';
    }

    /**
     * @param array<string,mixed>  $settings
     * @param array<string,string> $pageUrls
     */
    public function renderDeliveryProfile(
        SettingsOverview $overview,
        array $settings,
        array $pageUrls = [],
        ?string $merchantGuideUrl = null
    ): void {
        $profile = isset($settings['delivery_profile']) && is_array($settings['delivery_profile'])
            ? DeliveryProfileCodec::normalize($settings['delivery_profile'])
            : DeliveryProfileCodec::defaults();
        $pageUrls = $this->pageUrls($pageUrls);

        $this->renderPageStart(
            __('Yandex Delivery profile', 'yandex-delivery-for-woocommerce'),
            __('Fine-tune customer-facing delivery, pricing, payment, services and product fallback values.', 'yandex-delivery-for-woocommerce'),
            self::PAGE_DELIVERY_PROFILE,
            $pageUrls,
            $merchantGuideUrl,
        );
        $this->renderDeliveryDefaults($overview, $profile);
        echo '</div>';
    }

    /**
     * @param array<string,string> $mapping
     * @param array<string,string> $paymentGateways
     * @param array<string,string> $pageUrls
     */
    public function renderPaymentMethods(
        array $mapping,
        array $paymentGateways = [],
        array $pageUrls = [],
        ?string $merchantGuideUrl = null
    ): void {
        $mapping = (new PaymentMethodMapping($mapping))->toArray();
        $choices = array_replace([
            'bacs' => __('Direct bank transfer', 'yandex-delivery-for-woocommerce'),
            'cheque' => __('Check payments', 'yandex-delivery-for-woocommerce'),
            'cod' => __('Cash on delivery', 'yandex-delivery-for-woocommerce'),
        ], $paymentGateways);
        foreach ($mapping as $gateway => $decision) {
            if (! isset($choices[ $gateway ])) {
                $choices[ $gateway ] = $gateway;
            }
        }
        $this->renderPageStart(
            __('Yandex Delivery payment methods', 'yandex-delivery-for-woocommerce'),
            __('For each WooCommerce payment method, choose how the customer pays for the order: in advance to the store or on receipt through Yandex Delivery.', 'yandex-delivery-for-woocommerce'),
            self::PAGE_PAYMENT_METHODS,
            $this->pageUrls($pageUrls),
            $merchantGuideUrl,
        );
        if (function_exists('settings_errors')) {
            settings_errors();
        }
        echo '<form method="post" action="options.php" data-ydwc-settings-form="payment-methods">';
        settings_fields('yandex_delivery');
        echo '<input type="hidden" name="yandex_delivery_settings[settings_form_version]" value="1" />';
        echo '<input type="hidden" name="yandex_delivery_settings[settings_form]" value="payment_methods" />';
        echo '<p><strong>' . esc_html__('Paid in advance', 'yandex-delivery-for-woocommerce') . '.</strong> ';
        echo esc_html__('The customer pays the store before receiving the order, for example online or by bank transfer. Yandex Delivery does not collect payment on receipt.', 'yandex-delivery-for-woocommerce');
        echo '</p><p><strong>' . esc_html__('Postpayment on receipt', 'yandex-delivery-for-woocommerce') . '.</strong> ';
        echo esc_html__('The customer pays through Yandex Delivery when receiving the order. Payment on receipt must also be enabled in the delivery profile.', 'yandex-delivery-for-woocommerce');
        echo '</p>';
        echo '<table class="form-table" role="presentation"><tbody>';
        $options = [
            PaymentDecision::PREPAID => __('Paid in advance', 'yandex-delivery-for-woocommerce'),
            PaymentDecision::CARD_ON_RECEIPT => __('Postpayment on receipt', 'yandex-delivery-for-woocommerce'),
        ];
        foreach ($choices as $gateway => $label) {
            if (! is_string($gateway) || ! PaymentMethodMapping::isValidGatewayId($gateway)) {
                continue;
            }
            $this->renderSelectRow(
                'ydwc-payment-method-' . $gateway,
                'yandex_delivery_settings[payment_methods][' . $gateway . ']',
                $label,
                $mapping[ $gateway ] ?? PaymentDecision::PREPAID,
                $options,
                '',
            );
        }
        echo '</tbody></table><p class="description">';
        echo esc_html__('New payment plugins default to "Paid in advance". Review this setting before use. Selecting "Paid in advance" does not mark an order as paid.', 'yandex-delivery-for-woocommerce');
        echo '</p><p class="description">';
        echo esc_html__('Changes apply to new orders. Existing orders keep the payment terms selected at checkout.', 'yandex-delivery-for-woocommerce');
        echo '</p><p class="submit"><button class="button button-primary" type="submit">';
        echo esc_html__('Save payment methods', 'yandex-delivery-for-woocommerce');
        echo '</button></p></form></div>';
    }

    /**
     * @param array<string,string> $pageUrls
     * @param array<string,string> $paymentGateways
     */
    public function renderAutomation(
        ShipmentRuntimeConfiguration $runtime,
        string $runtimeAction,
        string $ajaxUrl,
        bool $runtimeWritable,
        array $pageUrls = [],
        ?string $merchantGuideUrl = null,
        array $paymentGateways = []
    ): void {
        $pageUrls = $this->pageUrls($pageUrls);
        $this->renderPageStart(
            __('Yandex Delivery automation', 'yandex-delivery-for-woocommerce'),
            __('Choose when shipments are created and how terminal delivery states update WooCommerce orders.', 'yandex-delivery-for-woocommerce'),
            self::PAGE_AUTOMATION,
            $pageUrls,
            $merchantGuideUrl,
        );
        $this->renderAutomationSection($runtime, $runtimeAction, $ajaxUrl, $runtimeWritable, $paymentGateways);
        echo '</div>';
    }

    /** @param array<string,string> $pageUrls */
    public function renderAdvanced(
        ShipmentRuntimeConfiguration $runtime,
        string $runtimeAction,
        string $ajaxUrl,
        bool $runtimeWritable,
        array $pageUrls = [],
        ?string $merchantGuideUrl = null
    ): void {
        $pageUrls = $this->pageUrls($pageUrls);
        $this->renderPageStart(
            __('Yandex Delivery advanced settings', 'yandex-delivery-for-woocommerce'),
            __('Control background retries and data-retention policies for the whole site.', 'yandex-delivery-for-woocommerce'),
            self::PAGE_ADVANCED,
            $pageUrls,
            $merchantGuideUrl,
        );
        $this->renderTechnicalSection($runtime, $runtimeAction, $ajaxUrl, $runtimeWritable);
        $this->renderRetentionSection($runtime, $runtimeAction, $ajaxUrl, $runtimeWritable);
        echo '</div>';
    }

    /**
     * @param array<string,string> $pageUrls
     */
    private function renderPageStart(
        string $title,
        string $description,
        string $activePage,
        array $pageUrls,
        ?string $merchantGuideUrl
    ): void {
        if (null !== $merchantGuideUrl && ! SafeWebUrl::isSafe($merchantGuideUrl)) {
            throw new InvalidArgumentException('Merchant guide URL is invalid.');
        }
        echo '<div class="wrap ydwc-admin" data-ydwc-admin-page>';
        $this->renderHeader($title, $description, $merchantGuideUrl);
        $this->renderNavigation($pageUrls, $activePage);
        if (ContractActivation::requiredForCurrentAccount()) {
            echo wp_kses_post(ContractActivationNotice::html());
        }
    }

    private function renderHeader(string $title, string $description, ?string $merchantGuideUrl): void
    {
        echo '<h1 class="wp-heading-inline">';
        echo esc_html($title);
        echo '</h1><p class="ydwc-page-description">';
        echo esc_html($description);
        echo '</p>';
        $this->renderGuideLink($merchantGuideUrl);
    }

    private function renderGuideLink(?string $merchantGuideUrl): void
    {
        if (null === $merchantGuideUrl) {
            return;
        }
        echo '<p class="ydwc-card__actions ydwc-guide-link"><a href="' . esc_url($merchantGuideUrl);
        echo '" target="_blank" rel="noopener noreferrer">';
        echo esc_html__('Open merchant guide', 'yandex-delivery-for-woocommerce') . '</a></p>';
    }

    /** @param array<string,string> $pageUrls */
    private function renderNavigation(array $pageUrls, string $activePage): void
    {
        $items = [
            self::PAGE_QUICK_SETUP => __('Quick Setup', 'yandex-delivery-for-woocommerce'),
            self::PAGE_DELIVERY_PROFILE => __('Delivery profile', 'yandex-delivery-for-woocommerce'),
            self::PAGE_PAYMENT_METHODS => __('Payment methods', 'yandex-delivery-for-woocommerce'),
            self::PAGE_AUTOMATION => __('Automation', 'yandex-delivery-for-woocommerce'),
            self::PAGE_ADVANCED => __('Advanced', 'yandex-delivery-for-woocommerce'),
        ];
        echo '<nav class="nav-tab-wrapper ydwc-settings-nav" aria-label="';
        echo esc_attr__('Yandex Delivery settings', 'yandex-delivery-for-woocommerce') . '">';
        foreach ($items as $page => $label) {
            echo '<a class="nav-tab' . ($activePage === $page ? ' nav-tab-active' : '') . '" href="';
            echo esc_url($pageUrls[ $page ]) . '"';
            if ($activePage === $page) {
                echo ' aria-current="page"';
            }
            echo '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    /**
     * @param array<string,mixed> $pageUrls
     * @return array<string,string>
     */
    private function pageUrls(array $pageUrls): array
    {
        $defaults = [
            self::PAGE_QUICK_SETUP => 'admin.php?page=yandex-delivery',
            self::PAGE_DELIVERY_PROFILE => 'admin.php?page=yandex-delivery-profile',
            self::PAGE_PAYMENT_METHODS => 'admin.php?page=yandex-delivery-payment-methods',
            self::PAGE_AUTOMATION => 'admin.php?page=yandex-delivery-automation',
            self::PAGE_ADVANCED => 'admin.php?page=yandex-delivery-advanced',
        ];
        foreach ($defaults as $page => $defaultUrl) {
            if (! isset($pageUrls[ $page ]) || ! is_string($pageUrls[ $page ])) {
                $pageUrls[ $page ] = $defaultUrl;
            }
        }

        return array_intersect_key($pageUrls, $defaults);
    }

    /**
     * @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    public function readiness(
        SettingsOverview $overview,
        string $shippingSettingsUrl,
        array $profile,
        string $warehouseRegistryUrl,
        string $advancedSettingsUrl,
        string $shipmentRegistryUrl
    ): array {
        $setupSteps = [
            [
                'connection',
                $overview->isConnectionConfigured(),
                __('Connection', 'yandex-delivery-for-woocommerce'),
                $overview->isConnectionConfigured()
                    ? __('Delivery token is configured.', 'yandex-delivery-for-woocommerce')
                    : __('Verify and save the Delivery token.', 'yandex-delivery-for-woocommerce'),
                '#ydwc-settings-connection',
                __('Configure connection', 'yandex-delivery-for-woocommerce'),
            ],
            [
                'warehouse',
                $overview->hasDeliverySource(),
                __('Order handoff', 'yandex-delivery-for-woocommerce'),
                $this->handoffMessage($overview),
                '#ydwc-settings-warehouses',
                __('Configure order handoff', 'yandex-delivery-for-woocommerce'),
            ],
            [
                'pickup-presentation',
                $overview->isPickupPresentationReady(),
                __('Basic delivery profile', 'yandex-delivery-for-woocommerce'),
                $this->mapReadinessMessage($overview),
                '#ydwc-settings-basic-profile',
                __('Review pickup defaults', 'yandex-delivery-for-woocommerce'),
            ],
            [
                'shipping-instance',
                $overview->hasEnabledShippingInstance(),
                __('Delivery method', 'yandex-delivery-for-woocommerce'),
                $overview->hasEnabledShippingInstance()
                    ? __('At least one Yandex Delivery shipping instance is enabled.', 'yandex-delivery-for-woocommerce')
                    : __('Enable Yandex Delivery in at least one WooCommerce shipping zone.', 'yandex-delivery-for-woocommerce'),
                $shippingSettingsUrl,
                __('Open shipping zones', 'yandex-delivery-for-woocommerce'),
            ],
        ];
        $items = array_merge(
            $setupSteps,
            [
            [
                'background-tasks',
                $overview->areBackgroundTasksAvailable(),
                __('Background tasks', 'yandex-delivery-for-woocommerce'),
                $overview->areBackgroundTasksAvailable()
                    ? __('Action Scheduler is available for delivery operations.', 'yandex-delivery-for-woocommerce')
                    : __('Restore Action Scheduler before enabling delivery operations.', 'yandex-delivery-for-woocommerce'),
                $advancedSettingsUrl . '#ydwc-settings-technical',
                __('Review technical settings', 'yandex-delivery-for-woocommerce'),
            ],
            [
                'product-fallback',
                true,
                __('Product weight and dimensions fallback', 'yandex-delivery-for-woocommerce'),
                true === $profile['product_physical_fallback']['enabled']
                    ? __('Enabled; applied values are recorded in delivery evidence.', 'yandex-delivery-for-woocommerce')
                    : __('Disabled; every shippable product must provide complete physical data.', 'yandex-delivery-for-woocommerce'),
                '#ydwc-settings-basic-profile',
                __('Review delivery defaults', 'yandex-delivery-for-woocommerce'),
            ],
            ],
        );
        $rows = [];
        $next = null;
        foreach ($items as $item) {
            [$key, $ready, $label, $message, $url, $action] = $item;
            $rows[$key] = compact('ready', 'label', 'message', 'url', 'action');
            if (null === $next && ! $ready) {
                $next = [ 'url' => $url, 'label' => $action ];
            }
        }

        return [
            'items' => $rows,
            'steps' => array_column($setupSteps, 0),
            'connectionMessage' => $this->connectionMessage($overview),
            'ready' => $overview->isReady(),
            'message' => $overview->isReady()
                ? __('Yandex Delivery is ready for customer orders.', 'yandex-delivery-for-woocommerce')
                : __('Yandex Delivery needs attention before customer orders.', 'yandex-delivery-for-woocommerce'),
            'action' => $next ?? [
                'url' => $shipmentRegistryUrl,
                'label' => __('Orders and shipments', 'yandex-delivery-for-woocommerce'),
            ],
            'readyLabel' => __('Ready', 'yandex-delivery-for-woocommerce'),
            'attentionLabel' => __('Needs attention', 'yandex-delivery-for-woocommerce'),
        ];
    }

    /** @param array<string,mixed> $readiness */
    private function renderReadiness(array $readiness): void
    {
        echo '<section class="card ydwc-card" id="ydwc-settings-readiness" data-ydwc-section="readiness">';
        $this->renderSectionHeader(
            __('Readiness checklist', 'yandex-delivery-for-woocommerce'),
            __('Each item is read from its canonical owner and links to the place where it can be repaired.', 'yandex-delivery-for-woocommerce'),
        );
        echo '<div class="notice ' . ($readiness['ready'] ? 'notice-success' : 'notice-warning');
        echo ' inline ydwc-status" data-ydwc-overall-readiness role="status"><p><strong>';
        echo esc_html($readiness['message']);
        echo '</strong></p></div><ol class="ydwc-setup-path" data-ydwc-setup-path aria-label="';
        echo esc_attr__('Quick Setup', 'yandex-delivery-for-woocommerce') . '">';
        foreach ($readiness['steps'] as $index => $key) {
            $step = $readiness['items'][$key];
            $this->renderSetupStep($index + 1, $key, $step['ready'], $step['label'], $step['message']);
        }
        echo '</ol><p class="ydwc-next-action" ';
        echo $readiness['ready'] ? 'data-ydwc-ready-action' : 'data-ydwc-next-action';
        echo '><a class="button button-primary" href="' . esc_url($readiness['action']['url']) . '">';
        echo esc_html($readiness['action']['label']) . '</a></p>';
        echo '<details class="ydwc-readiness-details" data-ydwc-readiness-details><summary>';
        echo esc_html__('Review setup checks', 'yandex-delivery-for-woocommerce');
        echo '</summary><ul class="ydwc-readiness-list">';
        foreach ($readiness['items'] as $key => $item) {
            $this->renderReadinessItem(
                $key,
                $item['ready'],
                $item['label'],
                $item['message'],
                $item['url'],
                $item['action'],
            );
        }
        echo '</ul></details></section>';
    }

    private function renderSetupStep(
        int $number,
        string $key,
        bool $ready,
        string $label,
        string $message
    ): void {
        echo '<li class="ydwc-setup-step" data-ydwc-setup-step="' . esc_attr($key);
        echo '" data-state="' . ($ready ? 'ready' : 'needs-attention') . '"><span class="ydwc-setup-step__number" ';
        echo 'aria-hidden="true">' . esc_html((string) $number) . '</span><div><strong>';
        echo esc_html($label) . '</strong><span class="ydwc-setup-step__state">';
        echo esc_html(
            $ready
                ? __('Ready', 'yandex-delivery-for-woocommerce')
                : __('Needs attention', 'yandex-delivery-for-woocommerce'),
        );
        echo '</span><p>' . esc_html($message) . '</p></div></li>';
    }

    private function renderReadinessItem(
        string $key,
        bool $ready,
        string $label,
        string $message,
        string $url,
        string $action
    ): void {
        echo '<li class="ydwc-readiness-item" data-ydwc-readiness-item="' . esc_attr($key);
        echo '" data-state="' . ($ready ? 'ready' : 'needs-attention') . '"><div><strong>';
        echo esc_html($label) . '</strong> <span class="ydwc-readiness-item__state">';
        echo esc_html(
            $ready
                ? __('Ready', 'yandex-delivery-for-woocommerce')
                : __('Needs attention', 'yandex-delivery-for-woocommerce'),
        );
        echo '</span><p>' . esc_html($message) . '</p></div><a href="' . esc_url($url) . '">';
        echo esc_html($action) . '</a></li>';
    }

    private function connectionMessage(SettingsOverview $overview): string
    {
        return $overview->isConnectionConfigured()
            ? __('Connection is configured.', 'yandex-delivery-for-woocommerce')
            : __('Connection is not configured.', 'yandex-delivery-for-woocommerce');
    }

    private function renderConnection(
        SettingsOverview $overview,
        string $contour,
        string $mapsBrowserKey,
        string $secretField,
        string $connectionAction,
        string $ajaxUrl
    ): void {
        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-connection" data-ydwc-connection ';
        echo 'data-ydwc-section="connection"' . ($overview->isConnectionConfigured() ? '' : ' open') . '><summary>';
        $this->renderDisclosureTitle(
            __('Connection', 'yandex-delivery-for-woocommerce'),
            __('Verify the merchant account and keep the Delivery token in secure WordPress storage.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body">';
        echo '<div class="notice ' . ($overview->isConnectionConfigured() ? 'notice-success' : 'notice-warning');
        echo ' inline ydwc-status" data-ydwc-connection-status role="status"><p><strong>';
        echo esc_html($this->connectionMessage($overview));
        echo '</strong></p></div><form method="post" action="' . esc_url($ajaxUrl) . '" data-ydwc-connection>';
        echo '<input type="hidden" name="action" value="' . esc_attr($connectionAction) . '" />';
        echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">';
        echo '<label for="ydwc-contour">' . esc_html(__('API environment', 'yandex-delivery-for-woocommerce')) . '</label>';
        echo '</th><td><select id="ydwc-contour" name="contour"><option value="test"';
        if ('test' === $contour) {
            echo ' selected="selected"';
        }
        echo '>' . esc_html(__('Test', 'yandex-delivery-for-woocommerce')) . '</option><option value="production"';
        if ('production' === $contour) {
            echo ' selected="selected"';
        }
        echo '>' . esc_html(__('Production', 'yandex-delivery-for-woocommerce')) . '</option></select></td></tr>';
        echo '<tr><th scope="row"><label for="ydwc-maps-browser-key">';
        echo esc_html(__('Maps browser key', 'yandex-delivery-for-woocommerce')) . '</label></th><td>';
        echo '<input class="regular-text" type="text" id="ydwc-maps-browser-key" name="maps_browser_key" value="';
        echo esc_attr($mapsBrowserKey) . '" autocomplete="off" /><p class="description">';
        echo '<a href="https://developer.tech.yandex.ru/" target="_blank" rel="noopener noreferrer">';
        echo esc_html__('Get a key in the Yandex Maps developer console', 'yandex-delivery-for-woocommerce');
        echo '</a>. ';
        echo esc_html__(
            'For the pickup-point map, choose JavaScript API and restrict the key to your store domain.',
            'yandex-delivery-for-woocommerce',
        );
        echo '</p></td></tr>';
        echo '<tr><th scope="row"><label for="ydwc-delivery-token">';
        echo esc_html(__('Delivery token', 'yandex-delivery-for-woocommerce')) . '</label></th><td>';
        echo wp_kses($secretField, [
            'input' => [
                'type' => true,
                'id' => true,
                'name' => true,
                'value' => true,
                'placeholder' => true,
                'autocomplete' => true,
                'class' => true,
            ],
        ]);
        echo '<p class="description">';
        echo esc_html(__('Leave the token empty to keep the saved credential.', 'yandex-delivery-for-woocommerce'));
        echo '</p></td></tr></tbody></table><p class="submit">';
        echo '<button class="button button-primary" type="submit" data-ydwc-connection-check>';
        echo esc_html(__('Check and save connection', 'yandex-delivery-for-woocommerce'));
        echo '</button></p></form><p class="ydwc-live-status" data-ydwc-connection-result role="status" ';
        echo 'aria-live="polite" aria-atomic="true"></p></div></details>';
    }

    private function handoffMessage(SettingsOverview $overview): string
    {
        if ($overview->usesSelfDropoff()) {
            return $overview->hasDeliverySource()
                ? __('A drop-off point is configured.', 'yandex-delivery-for-woocommerce')
                : __('Choose a city and a drop-off point.', 'yandex-delivery-for-woocommerce');
        }
        return $overview->hasActiveDefaultWarehouse()
            ? __('Courier collection', 'yandex-delivery-for-woocommerce')
            : __('Choose where the courier should collect orders.', 'yandex-delivery-for-woocommerce');
    }

    private function renderWarehouses(
        SettingsOverview $overview,
        string $warehouseRegistryUrl,
        string $handoffNonce
    ): void {
        $open = $overview->isConnectionConfigured() && ! $overview->hasDeliverySource();
        $selfDropoff = $overview->usesSelfDropoff();
        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-warehouses" data-ydwc-section="logistics-warehouses"';
        echo $open ? ' open' : '';
        echo '><summary>';
        $this->renderDisclosureTitle(
            __('Order handoff', 'yandex-delivery-for-woocommerce'),
            __('Choose how you hand over new orders to Yandex Delivery.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body" data-ydwc-handoff>';
        echo '<form id="ydwc-handoff-form" method="post" action="admin-post.php">';
        echo '<input type="hidden" name="action" value="' . esc_attr(HandoffSettings::SAVE_ACTION) . '">';
        echo '<input type="hidden" name="nonce" value="' . esc_attr($handoffNonce) . '">';
        echo '<label for="ydwc-handoff-mode">' . esc_html__('Order handoff', 'yandex-delivery-for-woocommerce') . '</label> ';
        echo '<select id="ydwc-handoff-mode" name="handoff_mode"><option value="dropoff"' . ($selfDropoff ? ' selected' : '') . '>';
        echo esc_html__('I’ll bring orders to a pickup point', 'yandex-delivery-for-woocommerce') . '</option>';
        echo '<option value="courier"' . ($selfDropoff ? '' : ' selected') . '>';
        echo esc_html__('Courier collection', 'yandex-delivery-for-woocommerce') . '</option></select>';
        echo '<input type="hidden" name="point_id" value="' . esc_attr((string) $overview->dropoffPointId()) . '"></form>';
        echo '<div class="ydwc-handoff-actions"><div data-ydwc-courier-settings' . ($selfDropoff ? ' hidden' : '') . '>';
        echo '<a class="button button-secondary" href="' . esc_url($warehouseRegistryUrl) . '">';
        echo esc_html__('Manage pickup locations', 'yandex-delivery-for-woocommerce') . '</a> ';
        echo '<a class="button button-secondary" href="';
        echo esc_url('admin.php?page=' . CourierPickupPageRenderer::PAGE_SLUG) . '">';
        echo esc_html__('Manage courier pickups', 'yandex-delivery-for-woocommerce') . '</a></div>';
        echo '<div data-ydwc-merchant-dropoff data-dropoff-point-id="' . esc_attr((string) $overview->dropoffPointId()) . '"';
        echo ($selfDropoff ? '' : ' hidden') . '></div></div>';
        echo '<div class="ydwc-handoff-summary"' . (null !== $overview->dropoffPointId() ? ' data-has-saved-point' : '') . '>';
        echo '<div data-ydwc-handoff-point-summary' . ($selfDropoff ? '' : ' hidden') . '></div>';
        echo '<div data-ydwc-courier-settings' . ($selfDropoff ? ' hidden' : '') . '>';
        echo '<div class="notice ' . ($overview->hasActiveDefaultWarehouse() ? 'notice-success' : 'notice-warning');
        echo ' inline ydwc-status" data-ydwc-warehouse-readiness role="status"><p>';
        echo esc_html($overview->hasActiveDefaultWarehouse()
            ? __('The courier pickup location is set.', 'yandex-delivery-for-woocommerce')
            : __('Choose where the courier should collect orders.', 'yandex-delivery-for-woocommerce'));
        echo '</p></div><form class="ydwc-inline-form" method="post" hidden data-ydwc-warehouse-choice>';
        echo '<label for="ydwc-warehouse-select">' . esc_html(__('Pickup location', 'yandex-delivery-for-woocommerce')) . '</label>';
        echo '<select id="ydwc-warehouse-select" name="station_id" data-ydwc-warehouse-select></select>';
        echo '<button class="button button-primary" type="submit">';
        echo esc_html(__('Use this pickup location', 'yandex-delivery-for-woocommerce'));
        echo '</button></form><p class="ydwc-live-status" data-ydwc-warehouse-choice-result role="status" ';
        echo 'aria-live="polite" aria-atomic="true"></p>';
        echo '</div></div><p><button class="button button-primary" type="submit" form="ydwc-handoff-form">';
        echo esc_html__('Save handoff method', 'yandex-delivery-for-woocommerce') . '</button></p></div></details>';
    }

    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $settings
     */
    private function renderQuickProfile(array $profile, array $settings, string $deliveryProfileUrl, bool $open): void
    {
        $shipping = $profile['shipping'];
        $fallback = $profile['product_physical_fallback'];
        $yesNo = [
            'no' => __('Disabled', 'yandex-delivery-for-woocommerce'),
            'yes' => __('Enabled', 'yandex-delivery-for-woocommerce'),
        ];

        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-basic-profile" ';
        echo 'data-ydwc-section="basic-profile"' . ($open ? ' open' : '') . '><summary>';
        $this->renderDisclosureTitle(
            __('Basic delivery profile', 'yandex-delivery-for-woocommerce'),
            __('Choose the delivery modes used by the store. Detailed prices, names and services stay on the Delivery profile page.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body">';
        echo '<form method="post" action="options.php" data-ydwc-settings-form="quick-setup">';
        settings_fields('yandex_delivery');
        echo '<input type="hidden" name="yandex_delivery_settings[settings_form_version]" value="1" />';
        echo '<input type="hidden" name="yandex_delivery_settings[settings_form]" value="quick_setup" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->renderSelectRow(
            'ydwc-quick-courier-enabled',
            'yandex_delivery_settings[quick_setup][courier_enabled]',
            __('Courier delivery', 'yandex-delivery-for-woocommerce'),
            (string) $shipping[ SettingsSchema::INSTANCE_COURIER_ENABLED ],
            $yesNo,
            '',
        );
        $this->renderSelectRow(
            'ydwc-quick-pickup-enabled',
            'yandex_delivery_settings[quick_setup][pickup_enabled]',
            __('Pickup delivery', 'yandex-delivery-for-woocommerce'),
            (string) $shipping[ SettingsSchema::INSTANCE_PICKUP_ENABLED ],
            $yesNo,
            '',
        );
        $this->renderSelectRow(
            'ydwc-quick-map-enabled',
            'yandex_delivery_settings[quick_setup][map_enabled]',
            __('Pickup presentation', 'yandex-delivery-for-woocommerce'),
            (string) $shipping[ SettingsSchema::INSTANCE_MAP_ENABLED ],
            [
                'yes' => __('Map', 'yandex-delivery-for-woocommerce'),
                'no' => __('List only', 'yandex-delivery-for-woocommerce'),
            ],
            '',
        );
        $this->renderSelectRow(
            'ydwc-quick-product-fallback-enabled',
            'yandex_delivery_settings[quick_setup][product_physical_fallback_enabled]',
            __('Fallback for missing product weight or dimensions', 'yandex-delivery-for-woocommerce'),
            true === $fallback['enabled'] ? 'yes' : 'no',
            $yesNo,
            '',
        );
        $this->renderQuickCreationMode($settings);
        $this->renderCombineItemsRow(
            'ydwc-quick-combine-order-items',
            'yandex_delivery_settings[quick_setup][combine_order_items]',
            'yes' === $shipping[ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ],
        );
        echo '</tbody></table><p class="submit"><button class="button button-primary" type="submit" ';
        echo 'data-ydwc-settings-save>';
        echo esc_html__('Save basic delivery settings', 'yandex-delivery-for-woocommerce') . '</button></p></form>';
        echo '<p class="ydwc-card__actions"><a href="' . esc_url($deliveryProfileUrl) . '">';
        echo esc_html__('Open full delivery profile', 'yandex-delivery-for-woocommerce') . '</a></p></div></details>';
    }

    /** @param array<string,mixed> $settings */
    private function renderQuickCreationMode(array $settings): void
    {
        try {
            $runtime = (new ShipmentRuntimeSettingsCodec())->fromSettings($settings);
        } catch (InvalidArgumentException $exception) {
            // Keep the other Quick Setup controls available if automation settings cannot be read.
            return;
        }
        $statusLabels = $this->createTriggerLabels();
        $manual = ShipmentRuntimeConfiguration::MANUAL_CREATE;
        $this->renderSelectRow(
            'ydwc-quick-shipment-creation-mode',
            'yandex_delivery_settings[quick_setup][shipment_creation_mode]',
            __('How should shipments be created in Yandex Delivery?', 'yandex-delivery-for-woocommerce'),
            $manual === $runtime->createTrigger() ? $manual : 'automatic',
            [
                $manual => __('Manually from the order page', 'yandex-delivery-for-woocommerce'),
                'automatic' => sprintf(
                    /* translators: %s: WooCommerce order status. */
                    __('Automatically when the order status changes to “%s”', 'yandex-delivery-for-woocommerce'),
                    $statusLabels[ QuickSetupFormCodec::automaticTrigger($runtime) ],
                ),
            ],
            '',
        );
    }

    private function renderShippingInstances(SettingsOverview $overview, string $shippingSettingsUrl): void
    {
        $open = $overview->isConnectionConfigured()
            && $overview->hasDeliverySource()
            && $overview->isPickupPresentationReady()
            && ! $overview->hasEnabledShippingInstance();
        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-shipping-instances" ';
        echo 'data-ydwc-section="shipping-instances" data-ydwc-shipping-overview' . ($open ? ' open' : '') . '><summary>';
        $this->renderDisclosureTitle(
            __('Delivery instances', 'yandex-delivery-for-woocommerce'),
            __('New instances inherit the global delivery profile. Open an instance only to review inheritance or enable one complete zone override.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body">';
        echo '<p class="ydwc-card__actions"><a class="button button-secondary" ';
        echo 'data-ydwc-shipping-settings-link href="' . esc_url($shippingSettingsUrl) . '">';
        echo esc_html(__('Open WooCommerce shipping zones', 'yandex-delivery-for-woocommerce')) . '</a></p>';

        $instances = $overview->instances();
        if ([] === $instances) {
            echo '<p class="ydwc-empty-state" data-ydwc-shipping-empty role="status">';
            echo esc_html(__('No Yandex Delivery shipping instances were found.', 'yandex-delivery-for-woocommerce'));
            echo '</p></div></details>';
            return;
        }

        echo '<div class="ydwc-table-scroll"><table class="widefat striped" data-ydwc-shipping-instance-table>';
        echo '<caption class="screen-reader-text">';
        echo esc_html(__('Yandex Delivery shipping instances', 'yandex-delivery-for-woocommerce'));
        echo '</caption><thead><tr><th scope="col">' . esc_html(__('Shipping zone', 'yandex-delivery-for-woocommerce'));
        echo '</th><th scope="col">' . esc_html(__('Delivery method', 'yandex-delivery-for-woocommerce'));
        echo '</th><th scope="col">' . esc_html(__('Status', 'yandex-delivery-for-woocommerce'));
        echo '</th><th scope="col">' . esc_html(__('Pickup presentation', 'yandex-delivery-for-woocommerce'));
        echo '</th><th scope="col">' . esc_html(__('Actions', 'yandex-delivery-for-woocommerce')) . '</th></tr></thead><tbody>';
        foreach ($instances as $instance) {
            $this->renderShippingInstance($instance, $overview, $shippingSettingsUrl);
        }
        echo '</tbody></table></div></div></details>';
    }

    private function renderShippingInstance(
        ShippingInstanceOverview $instance,
        SettingsOverview $overview,
        string $shippingSettingsUrl
    ): void {
        $editorUrl = $shippingSettingsUrl . '&instance_id=' . $instance->instanceId();
        echo '<tr data-ydwc-shipping-instance="' . esc_attr((string) $instance->instanceId());
        echo '" data-zone-id="' . esc_attr((string) $instance->zoneId()) . '"><th scope="row">';
        echo esc_html($instance->zoneName()) . '</th><td>' . esc_html($instance->title()) . '</td><td>';
        echo esc_html(
            $instance->isEnabled()
                ? __('Enabled', 'yandex-delivery-for-woocommerce')
                : __('Disabled', 'yandex-delivery-for-woocommerce'),
        );
        echo '</td><td>' . esc_html($this->pickupPresentation($instance, $overview)) . '</td><td>';
        echo '<a href="' . esc_url($editorUrl) . '">';
        echo esc_html(__('Edit instance', 'yandex-delivery-for-woocommerce')) . '</a></td></tr>';
    }

    /** @param array<string,mixed> $profile */
    private function renderDeliveryDefaults(SettingsOverview $overview, array $profile): void
    {
        $shipping = $profile['shipping'];
        $fallback = $profile['product_physical_fallback'];
        $services = $profile['item_services'];
        $yesNo = [
            'no' => __('Disabled', 'yandex-delivery-for-woocommerce'),
            'yes' => __('Enabled', 'yandex-delivery-for-woocommerce'),
        ];

        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-delivery-defaults" ';
        echo 'data-ydwc-settings data-ydwc-section="delivery-defaults" open><summary>';
        $this->renderDisclosureTitle(
            __('Delivery defaults', 'yandex-delivery-for-woocommerce'),
            __('Saved once for the store. New shipping-zone instances inherit this complete profile.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body">';
        echo '<form method="post" action="options.php" data-ydwc-settings-form="delivery-profile">';
        settings_fields('yandex_delivery');
        echo '<input type="hidden" name="yandex_delivery_settings[settings_form_version]" value="1" />';
        echo '<input type="hidden" name="yandex_delivery_settings[settings_form]" value="delivery_profile" />';
        echo '<input type="hidden" name="yandex_delivery_settings[delivery_profile][schema_version]" value="';
        echo esc_attr((string) DeliveryProfileCodec::SCHEMA_VERSION) . '" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->renderSelectRow('ydwc-profile-courier-enabled', $this->shippingName(SettingsSchema::INSTANCE_COURIER_ENABLED), __('Courier delivery', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_COURIER_ENABLED ], $yesNo, '');
        $this->renderTextRow('ydwc-profile-courier-title', $this->shippingName(SettingsSchema::INSTANCE_COURIER_TITLE), __('Courier customer name', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_COURIER_TITLE ]);
        $this->renderSelectRow('ydwc-profile-pickup-enabled', $this->shippingName(SettingsSchema::INSTANCE_PICKUP_ENABLED), __('Pickup delivery', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_PICKUP_ENABLED ], $yesNo, '');
        $this->renderTextRow('ydwc-profile-pickup-title', $this->shippingName(SettingsSchema::INSTANCE_PICKUP_TITLE), __('Pickup customer name', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_PICKUP_TITLE ]);
        $this->renderCombineItemsRow(
            'ydwc-profile-combine-order-items',
            $this->shippingName(SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS),
            'yes' === $shipping[ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ],
        );
        $this->renderSelectRow('ydwc-profile-fallback-enabled', $this->profileName('product_physical_fallback', 'enabled'), __('Use fallback for missing product values', 'yandex-delivery-for-woocommerce'), true === $fallback['enabled'] ? 'yes' : 'no', $yesNo, '');
        $this->renderDecimalRow('ydwc-profile-fallback-weight', $this->profileName('product_physical_fallback', 'weight'), __('Fallback weight', 'yandex-delivery-for-woocommerce'), (string) $fallback['weight'], '');
        $this->renderSelectRow('ydwc-profile-fallback-weight-unit', $this->profileName('product_physical_fallback', 'weight_unit'), __('Weight unit', 'yandex-delivery-for-woocommerce'), (string) $fallback['weight_unit'], [ 'g' => 'g', 'kg' => 'kg', 'lbs' => 'lbs', 'oz' => 'oz' ], '');
        echo '</tbody></table>';

        echo '<details class="ydwc-settings-disclosure" data-ydwc-profile-group="pickup-capabilities"><summary>';
        echo esc_html__('Pickup capabilities', 'yandex-delivery-for-woocommerce') . '</summary>';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->renderSelectRow('ydwc-profile-map-enabled', $this->shippingName(SettingsSchema::INSTANCE_MAP_ENABLED), __('Pickup map', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_MAP_ENABLED ], $yesNo, '');
        $this->renderSelectRow('ydwc-profile-pickup-filters', $this->shippingName(SettingsSchema::INSTANCE_PICKUP_FILTERS_ENABLED), __('Pickup filters', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_PICKUP_FILTERS_ENABLED ], $yesNo, '');
        $this->renderSelectRow('ydwc-profile-fitting', $this->profileName('item_services', 'fitting'), __('Allow fitting', 'yandex-delivery-for-woocommerce'), true === $services['fitting'] ? 'yes' : 'no', $yesNo, '');
        $this->renderSelectRow('ydwc-profile-partial-refusal', $this->profileName('item_services', 'particular_items_refuse'), __('Allow partial refusal', 'yandex-delivery-for-woocommerce'), true === $services['particular_items_refuse'] ? 'yes' : 'no', $yesNo, '');
        echo '</tbody></table><p class="description">' . esc_html($this->mapReadinessMessage($overview));
        echo '</p></details>';

        echo '<details class="ydwc-settings-disclosure" data-ydwc-profile-group="pricing-payment"><summary>';
        echo esc_html__('Pricing and payment', 'yandex-delivery-for-woocommerce') . '</summary>';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->renderSelectRow('ydwc-profile-postpay', $this->shippingName(SettingsSchema::INSTANCE_POSTPAY_ENABLED), __('Payment on receipt', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_POSTPAY_ENABLED ], $yesNo, '');
        $this->renderSelectRow('ydwc-profile-payment-method', $this->shippingName(SettingsSchema::INSTANCE_DEFAULT_PAYMENT_METHOD), __('Default payment method', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_DEFAULT_PAYMENT_METHOD ], [ PaymentDecision::PREPAID => __('Prepaid', 'yandex-delivery-for-woocommerce'), PaymentDecision::CARD_ON_RECEIPT => __('Card on receipt', 'yandex-delivery-for-woocommerce') ], '');
        $this->renderSelectRow('ydwc-profile-free-shipping', $this->shippingName(SettingsSchema::INSTANCE_FREE_SHIPPING_ENABLED), __('Free shipping', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_FREE_SHIPPING_ENABLED ], $yesNo, '');
        foreach ([ SettingsSchema::INSTANCE_FREE_SHIPPING_THRESHOLD_MINOR_UNITS => __('Free shipping threshold', 'yandex-delivery-for-woocommerce'), SettingsSchema::INSTANCE_FIXED_MARKUP_MINOR_UNITS => __('Fixed delivery markup', 'yandex-delivery-for-woocommerce'), SettingsSchema::INSTANCE_PERCENTAGE_MARKUP_BASIS_POINTS => __('Percentage delivery markup', 'yandex-delivery-for-woocommerce'), SettingsSchema::INSTANCE_MINIMUM_PRICE_MINOR_UNITS => __('Minimum delivery price', 'yandex-delivery-for-woocommerce'), SettingsSchema::INSTANCE_MAXIMUM_PRICE_MINOR_UNITS => __('Maximum delivery price', 'yandex-delivery-for-woocommerce') ] as $key => $label) {
            $this->renderDecimalRow('ydwc-profile-' . str_replace('_', '-', $key), $this->shippingName($key), $label, SettingsSchema::shippingInstanceDisplayValue($key, $shipping[ $key ]), '');
        }
        $this->renderSelectRow('ydwc-profile-rounding-step', $this->shippingName(SettingsSchema::INSTANCE_ROUNDING_STEP_MINOR_UNITS), __('Delivery price rounding', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_ROUNDING_STEP_MINOR_UNITS ], [ '0' => __('Disabled', 'yandex-delivery-for-woocommerce'), '100' => __('1 RUB', 'yandex-delivery-for-woocommerce'), '500' => __('5 RUB', 'yandex-delivery-for-woocommerce'), '1000' => __('10 RUB', 'yandex-delivery-for-woocommerce'), '5000' => __('50 RUB', 'yandex-delivery-for-woocommerce'), '10000' => __('100 RUB', 'yandex-delivery-for-woocommerce') ], '');
        $this->renderSelectRow('ydwc-profile-rounding-mode', $this->shippingName(SettingsSchema::INSTANCE_ROUNDING_MODE), __('Rounding mode', 'yandex-delivery-for-woocommerce'), (string) $shipping[ SettingsSchema::INSTANCE_ROUNDING_MODE ], [ PricingPolicy::ROUND_UP => __('Up', 'yandex-delivery-for-woocommerce'), PricingPolicy::ROUND_DOWN => __('Down', 'yandex-delivery-for-woocommerce'), PricingPolicy::ROUND_NEAREST => __('Nearest', 'yandex-delivery-for-woocommerce') ], '');
        $this->renderIntegerRow('ydwc-profile-delivery-days', $this->shippingName(SettingsSchema::INSTANCE_DELIVERY_DAYS_OFFSET), __('Delivery days offset', 'yandex-delivery-for-woocommerce'), (int) $shipping[ SettingsSchema::INSTANCE_DELIVERY_DAYS_OFFSET ], 0, SettingsSchema::MAX_DELIVERY_DAYS_OFFSET, '');
        echo '</tbody></table></details>';

        echo '<details class="ydwc-settings-disclosure" data-ydwc-profile-group="fallback-dimensions"><summary>';
        echo esc_html__('Product fallback dimensions', 'yandex-delivery-for-woocommerce') . '</summary>';
        echo '<table class="form-table" role="presentation"><tbody>';
        foreach ([ 'length' => __('Length', 'yandex-delivery-for-woocommerce'), 'width' => __('Width', 'yandex-delivery-for-woocommerce'), 'height' => __('Height', 'yandex-delivery-for-woocommerce') ] as $key => $label) {
            $this->renderDecimalRow('ydwc-profile-fallback-' . $key, $this->profileName('product_physical_fallback', $key), $label, (string) $fallback[ $key ], '');
        }
        $this->renderSelectRow('ydwc-profile-fallback-dimension-unit', $this->profileName('product_physical_fallback', 'dimension_unit'), __('Dimension unit', 'yandex-delivery-for-woocommerce'), (string) $fallback['dimension_unit'], [ 'mm' => 'mm', 'cm' => 'cm', 'm' => 'm', 'in' => 'in', 'yd' => 'yd' ], '');
        echo '</tbody></table></details>';
        echo '<p class="submit"><button class="button button-primary" type="submit" data-ydwc-settings-save>';
        echo esc_html__('Save delivery defaults', 'yandex-delivery-for-woocommerce');
        echo '</button></p></form></div></details>';
    }

    /** @param array<string,string> $paymentGateways */
    private function renderAutomationSection(
        ShipmentRuntimeConfiguration $runtime,
        string $runtimeAction,
        string $ajaxUrl,
        bool $runtimeWritable,
        array $paymentGateways
    ): void {
        $disabled = $runtimeWritable ? '' : ' disabled="disabled"';
        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-automation" ';
        echo 'data-ydwc-section="automation" open><summary>';
        $this->renderDisclosureTitle(
            __('Automation', 'yandex-delivery-for-woocommerce'),
            __('Automatic shipment creation and status synchronization use validated site-wide controls in this section.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body">';
        $this->renderRuntimeAvailability($runtimeWritable);
        echo '<form method="post" action="' . esc_url($ajaxUrl);
        echo '" data-ydwc-runtime-settings="automation">';
        echo '<input type="hidden" name="action" value="' . esc_attr($runtimeAction) . '" />';
        echo '<input type="hidden" name="section" value="automation" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->renderSelectRow(
            'ydwc-create-trigger',
            'create_trigger',
            __('Create shipment when order becomes', 'yandex-delivery-for-woocommerce'),
            $runtime->createTrigger(),
            $this->createTriggerLabels(),
            $disabled,
        );
        $this->renderMultiSelectRow(
            'ydwc-payment-gateways',
            'payment_gateways',
            __('Wait for confirmed payment for', 'yandex-delivery-for-woocommerce'),
            $runtime->paymentGatewaysRequiringPayment(),
            $paymentGateways,
            $disabled,
        );
        $terminalStatuses = $this->terminalStatusLabels();
        $this->renderSelectRow(
            'ydwc-delivered-status',
            'delivered_status',
            __('When shipment is delivered', 'yandex-delivery-for-woocommerce'),
            $runtime->deliveredStatus(),
            $terminalStatuses,
            $disabled,
        );
        $this->renderSelectRow(
            'ydwc-returned-status',
            'returned_status',
            __('When shipment is returned', 'yandex-delivery-for-woocommerce'),
            $runtime->returnedStatus(),
            $terminalStatuses,
            $disabled,
        );
        $this->renderSelectRow(
            'ydwc-cancelled-status',
            'cancelled_status',
            __('When shipment is cancelled', 'yandex-delivery-for-woocommerce'),
            $runtime->cancelledStatus(),
            $terminalStatuses,
            $disabled,
        );
        echo '</tbody></table><p class="submit"><button class="button button-secondary" type="submit"';
        echo ('' !== $disabled ? ' disabled="disabled"' : '') . '>' . esc_html(__('Save automation', 'yandex-delivery-for-woocommerce'));
        echo '</button></p></form><p class="ydwc-live-status" data-ydwc-runtime-settings-result="automation" ';
        echo 'role="status" aria-live="polite" aria-atomic="true"></p></div></details>';
    }

    private function renderTechnicalSection(
        ShipmentRuntimeConfiguration $runtime,
        string $runtimeAction,
        string $ajaxUrl,
        bool $runtimeWritable
    ): void {
        $disabled = $runtimeWritable ? '' : ' disabled="disabled"';
        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-technical" ';
        echo 'data-ydwc-section="technical" open><summary>';
        $this->renderDisclosureTitle(
            __('Technical settings', 'yandex-delivery-for-woocommerce'),
            __('Background polling and document retry controls use one site-wide settings owner.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body">';
        $this->renderRuntimeAvailability($runtimeWritable);
        echo '<p class="description">';
        echo esc_html(__('New background jobs snapshot these retry limits. Existing queued jobs are not rewritten or rescheduled.', 'yandex-delivery-for-woocommerce'));
        echo '</p><form method="post" action="' . esc_url($ajaxUrl);
        echo '" data-ydwc-runtime-settings="technical">';
        echo '<input type="hidden" name="action" value="' . esc_attr($runtimeAction) . '" />';
        echo '<input type="hidden" name="section" value="technical" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->renderIntegerRow('ydwc-polling-interval', 'regular_interval_seconds', __('Polling interval (seconds)', 'yandex-delivery-for-woocommerce'), $runtime->regularPollingIntervalSeconds(), 60, 86400, $disabled);
        $this->renderIntegerRow('ydwc-polling-retry-base', 'retry_base_delay_seconds', __('Polling retry base delay (seconds)', 'yandex-delivery-for-woocommerce'), $runtime->retryBaseDelaySeconds(), 30, 3600, $disabled);
        $this->renderIntegerRow('ydwc-polling-max-retries', 'max_retries', __('Polling maximum retries', 'yandex-delivery-for-woocommerce'), $runtime->maxRetries(), 1, 10, $disabled);
        $this->renderIntegerRow('ydwc-document-max-attempts', 'document_max_attempts', __('Document maximum attempts', 'yandex-delivery-for-woocommerce'), $runtime->documentMaxAttempts(), 1, 10, $disabled);
        $this->renderIntegerRow('ydwc-document-retry-delay', 'document_retry_delay_seconds', __('Document retry delay (seconds)', 'yandex-delivery-for-woocommerce'), $runtime->documentRetryDelaySeconds(), 30, 3600, $disabled);
        echo '</tbody></table><p class="submit"><button class="button button-secondary" type="submit"';
        echo ('' !== $disabled ? ' disabled="disabled"' : '') . '>' . esc_html(__('Save technical settings', 'yandex-delivery-for-woocommerce'));
        echo '</button></p></form><p class="ydwc-live-status" data-ydwc-runtime-settings-result="technical" ';
        echo 'role="status" aria-live="polite" aria-atomic="true"></p></div></details>';
    }

    private function renderRetentionSection(
        ShipmentRuntimeConfiguration $runtime,
        string $runtimeAction,
        string $ajaxUrl,
        bool $runtimeWritable
    ): void {
        $disabled = $runtimeWritable ? '' : ' disabled="disabled"';
        echo '<details class="card ydwc-card ydwc-settings-disclosure" id="ydwc-settings-retention" ';
        echo 'data-ydwc-section="retention"><summary>';
        $this->renderDisclosureTitle(
            __('Data retention', 'yandex-delivery-for-woocommerce'),
            __('Private PDF files and terminal-order privacy evidence use independent retention policies.', 'yandex-delivery-for-woocommerce'),
        );
        echo '</summary><div class="ydwc-settings-disclosure__body">';
        $this->renderRuntimeAvailability($runtimeWritable);
        echo '<form method="post" action="' . esc_url($ajaxUrl);
        echo '" data-ydwc-runtime-settings="retention">';
        echo '<input type="hidden" name="action" value="' . esc_attr($runtimeAction) . '" />';
        echo '<input type="hidden" name="section" value="retention" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        $this->renderIntegerRow('ydwc-pdf-retention-days', 'pdf_retention_days', __('Private PDF retention (days)', 'yandex-delivery-for-woocommerce'), $runtime->documentRetentionDays(), 1, 3650, $disabled);
        $this->renderIntegerRow('ydwc-privacy-retention-days', 'privacy_evidence_retention_days', __('Terminal-order privacy evidence retention (days)', 'yandex-delivery-for-woocommerce'), $runtime->privacyEvidenceRetentionDays(), 1, 3650, $disabled);
        echo '</tbody></table><p class="description">';
        echo esc_html(__('Changing PDF retention affects only documents generated afterward. Existing document expiry dates are not rewritten.', 'yandex-delivery-for-woocommerce'));
        echo '</p><p class="submit"><button class="button button-secondary" type="submit"';
        echo ('' !== $disabled ? ' disabled="disabled"' : '') . '>' . esc_html(__('Save retention settings', 'yandex-delivery-for-woocommerce'));
        echo '</button></p></form><p class="ydwc-live-status" data-ydwc-runtime-settings-result="retention" ';
        echo 'role="status" aria-live="polite" aria-atomic="true"></p></div></details>';
    }

    private function renderRuntimeAvailability(bool $runtimeWritable): void
    {
        if ($runtimeWritable) {
            return;
        }
        echo '<div class="notice notice-error inline ydwc-status" data-ydwc-runtime-settings-unavailable role="status"><p>';
        echo esc_html(__('Runtime settings could not be read safely. Repair the stored configuration before saving.', 'yandex-delivery-for-woocommerce'));
        echo '</p></div>';
    }

    private function shippingName(string $key): string
    {
        return $this->profileName('shipping', $key);
    }

    private function profileName(string $section, string $key): string
    {
        return 'yandex_delivery_settings[delivery_profile][' . $section . '][' . $key . ']';
    }

    private function renderCombineItemsRow(string $id, string $name, bool $checked): void
    {
        $field = SettingsSchema::shippingInstanceDefinition()[ SettingsSchema::INSTANCE_COMBINE_ORDER_ITEMS ];
        echo '<tr><th scope="row">' . esc_html($field['title']) . '</th><td>';
        echo '<input type="hidden" name="' . esc_attr($name) . '" value="no" />';
        echo '<label for="' . esc_attr($id) . '"><input type="checkbox" id="' . esc_attr($id);
        echo '" name="' . esc_attr($name) . '" value="yes"' . ($checked ? ' checked="checked"' : '') . ' /> ';
        echo esc_html($field['label']) . '</label><p class="description">';
        echo esc_html($field['description']) . '</p></td></tr>';
    }

    private function renderTextRow(string $id, string $name, string $label, string $value): void
    {
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label);
        echo '</label></th><td><input class="regular-text" type="text" id="' . esc_attr($id);
        echo '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" /></td></tr>';
    }

    /** @param array<int|string,string> $options */
    private function renderSelectRow(
        string $id,
        string $name,
        string $label,
        string $value,
        array $options,
        string $disabled
    ): void {
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label);
        echo '</label></th><td><select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"' . ('' !== $disabled ? ' disabled="disabled"' : '') . '>';
        foreach ($options as $option => $optionLabel) {
            echo '<option value="' . esc_attr((string) $option) . '"';
            if ($value === (string) $option) {
                echo ' selected="selected"';
            }
            echo '>';
            echo esc_html($optionLabel) . '</option>';
        }
        echo '</select></td></tr>';
    }

    private function renderIntegerRow(
        string $id,
        string $name,
        string $label,
        int $value,
        int $minimum,
        int $maximum,
        string $disabled
    ): void {
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label);
        echo '</label></th><td><input class="small-text" type="number" step="1" id="' . esc_attr($id);
        echo '" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value);
        echo '" min="' . esc_attr((string) $minimum) . '" max="' . esc_attr((string) $maximum) . '"';
        echo ('' !== $disabled ? ' disabled="disabled"' : '') . ' /></td></tr>';
    }

    /**
     * @param string[]             $values
     * @param array<string,string> $options
     */
    private function renderMultiSelectRow(
        string $id,
        string $name,
        string $label,
        array $values,
        array $options,
        string $disabled
    ): void {
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label);
        echo '</label></th><td><select multiple="multiple" size="' . esc_attr((string) max(2, min(6, count($options))));
        echo '" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"' . ('' !== $disabled ? ' disabled="disabled"' : '') . '>';
        foreach ($options as $option => $optionLabel) {
            echo '<option value="' . esc_attr($option) . '"';
            if (in_array($option, $values, true)) {
                echo ' selected="selected"';
            }
            echo '>' . esc_html($optionLabel) . '</option>';
        }
        echo '</select><p class="description">';
        echo esc_html(__('Use Ctrl/Cmd to select more than one gateway. Leave empty to create by order status alone.', 'yandex-delivery-for-woocommerce'));
        echo '</p></td></tr>';
    }

    private function renderDecimalRow(string $id, string $name, string $label, string $value, string $disabled): void
    {
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label);
        echo '</label></th><td><input class="small-text" type="text" inputmode="decimal" id="' . esc_attr($id);
        echo '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '"';
        echo ('' !== $disabled ? ' disabled="disabled"' : '') . ' /></td></tr>';
    }

    /** @return array<string,string> */
    private function createTriggerLabels(): array
    {
        $labels = [
            ShipmentRuntimeConfiguration::MANUAL_CREATE => __('Manual only (from the order page)', 'yandex-delivery-for-woocommerce'),
            'pending' => __('Pending payment', 'yandex-delivery-for-woocommerce'),
            'processing' => __('Processing', 'yandex-delivery-for-woocommerce'),
            'on-hold' => __('On hold', 'yandex-delivery-for-woocommerce'),
            'completed' => __('Completed', 'yandex-delivery-for-woocommerce'),
        ];
        return array_intersect_key($labels, array_flip(ShipmentRuntimeSettingsCodec::createTriggers()));
    }

    /** @return array<string,string> */
    private function terminalStatusLabels(): array
    {
        $labels = [
            'no_change' => __('Do not change order status', 'yandex-delivery-for-woocommerce'),
            'pending' => __('Pending payment', 'yandex-delivery-for-woocommerce'),
            'processing' => __('Processing', 'yandex-delivery-for-woocommerce'),
            'on-hold' => __('On hold', 'yandex-delivery-for-woocommerce'),
            'completed' => __('Completed', 'yandex-delivery-for-woocommerce'),
            'cancelled' => __('Cancelled', 'yandex-delivery-for-woocommerce'),
            'refunded' => __('Refunded', 'yandex-delivery-for-woocommerce'),
            'failed' => __('Failed', 'yandex-delivery-for-woocommerce'),
        ];
        return array_intersect_key($labels, array_flip(ShipmentRuntimeSettingsCodec::terminalStatusChoices()));
    }

    private function renderSectionHeader(string $title, string $description): void
    {
        echo '<div class="ydwc-card__header"><div><h2>' . esc_html($title) . '</h2><p>';
        echo esc_html($description) . '</p></div></div>';
    }

    private function renderDisclosureTitle(string $title, string $description): void
    {
        echo '<span class="ydwc-settings-disclosure__title">' . esc_html($title) . '</span>';
        echo '<span class="ydwc-settings-disclosure__description">' . esc_html($description) . '</span>';
    }

    private function pickupPresentation(
        ShippingInstanceOverview $instance,
        SettingsOverview $overview
    ): string {
        if (! $instance->isPickupEnabled()) {
            return __('Pickup disabled', 'yandex-delivery-for-woocommerce');
        }
        if (! $instance->isMapEnabled()) {
            return __('Pickup: list only', 'yandex-delivery-for-woocommerce');
        }
        if (SettingsOverview::MAP_MODE_MISSING === $overview->mapMode()) {
            return __('Pickup: map (Maps key required)', 'yandex-delivery-for-woocommerce');
        }

        return __('Pickup: map', 'yandex-delivery-for-woocommerce');
    }

    private function mapReadinessMessage(SettingsOverview $overview): string
    {
        if (SettingsOverview::MAP_MODE_MAP === $overview->mapMode()) {
            return __('Maps browser key is configured.', 'yandex-delivery-for-woocommerce');
        }
        if (SettingsOverview::MAP_MODE_LIST_ONLY === $overview->mapMode()) {
            return __('List-only pickup presentation is selected for every enabled pickup instance.', 'yandex-delivery-for-woocommerce');
        }
        if (SettingsOverview::MAP_MODE_NOT_REQUIRED === $overview->mapMode()) {
            return __('Pickup is disabled for all enabled delivery instances; a map is not required.', 'yandex-delivery-for-woocommerce');
        }

        return __('Add a Maps browser key or select list-only presentation for every enabled pickup instance.', 'yandex-delivery-for-woocommerce');
    }
}
