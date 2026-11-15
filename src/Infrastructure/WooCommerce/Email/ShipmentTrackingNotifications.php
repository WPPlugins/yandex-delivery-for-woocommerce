<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Infrastructure\WooCommerce\Email;

use DateTimeImmutable;
use RuntimeException;
use Throwable;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingAttempt;
use Yandex\Delivery\WooCommerce\Application\Shipment\Status\ShipmentStatusPollingStore;
use Yandex\Delivery\WooCommerce\Domain\Dto\ScheduledTask;
use Yandex\Delivery\WooCommerce\Domain\ValueObject\ShipmentKey;
use Yandex\Delivery\WooCommerce\Infrastructure\WordPress\Concurrency\SharedCallbackLock;
use Yandex\Delivery\WooCommerce\Ports\ErrorLogger;
use Yandex\Delivery\WooCommerce\Ports\Scheduler;

/** Durable per-shipment notification marker; delivery runs outside status polling. */
final class ShipmentTrackingNotifications
{
    public const TASK_NAME = 'shipment-tracking-email';
    private const MAX_ATTEMPTS = 3;

    private ShipmentStatusPollingStore $statuses;
    private Scheduler $scheduler;
    private SharedCallbackLock $lock;
    private string $siteId;
    private ?ErrorLogger $logger;

    public function __construct(
        ShipmentStatusPollingStore $statuses,
        Scheduler $scheduler,
        SharedCallbackLock $lock,
        string $siteId,
        ?ErrorLogger $logger = null
    ) {
        $this->statuses = $statuses;
        $this->scheduler = $scheduler;
        $this->lock = $lock;
        $this->siteId = $siteId;
        $this->logger = $logger;
    }

    public function register(): void
    {
        add_filter('woocommerce_email_classes', [ $this, 'emailClasses' ]);
    }

    /**
     * @param array<string, object> $emails
     * @return array<string, object>
     */
    public function emailClasses(array $emails): array
    {
        $emails[ShipmentTrackingEmail::ID] = new ShipmentTrackingEmail();
        return $emails;
    }

    public function queue(ShipmentStatusPollingAttempt $previous, ShipmentStatusPollingAttempt $current): void
    {
        if (! $this->hasNumber($current)) {
            return;
        }
        try {
            $operation = function (\WC_Order $order, string $metaKey) use ($previous, $current): void {
                $record = $order->get_meta($metaKey, true);
                if (! is_array($record)) {
                    // Upgrading the plugin must not mail all existing tracked orders.
                    if ($this->hasNumber($previous)) {
                        return;
                    }
                    $record = [ 'state' => 'pending', 'attempts' => 0 ];
                    $order->update_meta_data($metaKey, $record);
                    $order->save_meta_data();
                }
                if ('pending' === ($record['state'] ?? '') && self::MAX_ATTEMPTS > ($record['attempts'] ?? 0)) {
                    $this->schedule($current->getShipmentKey(), new DateTimeImmutable());
                }
            };
            $locked = $this->withOrderLock($current, $operation);
            if (! $locked && ! $this->hasNumber($previous)) {
                $this->schedule($current->getShipmentKey(), new DateTimeImmutable('+1 minute'));
            }
        } catch (Throwable $failure) {
            $this->report($failure);
        }
    }

    public function run(string $taskName, string $shipmentKey, string $siteId): void
    {
        if (self::TASK_NAME !== $taskName || $siteId !== $this->siteId) {
            return;
        }
        try {
            $current = $this->statuses->find($shipmentKey);
            if (null === $current || ! $this->hasNumber($current)) {
                return;
            }
            $locked = $this->withOrderLock($current, function (\WC_Order $order, string $metaKey) use ($current): void {
                $record = $order->get_meta($metaKey, true);
                $record = is_array($record) ? $record : [ 'state' => 'pending', 'attempts' => 0 ];
                if ('pending' !== ($record['state'] ?? '')) {
                    return;
                }
                $emails = WC()->mailer()->get_emails();
                $email = $emails[ShipmentTrackingEmail::ID] ?? null;
                if (! $email instanceof ShipmentTrackingEmail) {
                    throw new RuntimeException('The shipment tracking email is unavailable.');
                }
                $email->object = $order;
                if (
                    ! $email->is_enabled() || ! is_email($order->get_billing_email())
                    || in_array($order->get_status(), [ 'cancelled', 'refunded', 'failed' ], true)
                ) {
                    $record['state'] = 'skipped';
                    $order->update_meta_data($metaKey, $record);
                    $order->save_meta_data();
                    return;
                }
                $record['attempts'] = (int) ($record['attempts'] ?? 0) + 1;
                // An interrupted/throwing mail transport is uncertain: do not blindly resend it.
                $record['state'] = 'sending';
                $order->update_meta_data($metaKey, $record);
                $order->save_meta_data();
                $sent = $email->sendTracking(
                    $order,
                    (string) $current->getTrackingNumber(),
                    $current->getTrackingUrl(),
                );
                $record['state'] = $sent ? 'sent' : 'pending';
                if (! $sent && self::MAX_ATTEMPTS <= $record['attempts']) {
                    $record['state'] = 'exhausted';
                }
                $order->update_meta_data($metaKey, $record);
                $order->save_meta_data();
                if (! $sent) {
                    if ('pending' === $record['state']) {
                        $this->schedule($current->getShipmentKey(), new DateTimeImmutable('+1 minute'));
                    }
                    throw new RuntimeException('The mail transport did not accept the shipment tracking email.');
                }
            });
            if (! $locked) {
                $this->schedule($shipmentKey, new DateTimeImmutable('+1 minute'));
            }
        } catch (Throwable $failure) {
            $this->report($failure);
        }
    }

    private function hasNumber(ShipmentStatusPollingAttempt $attempt): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D', (string) $attempt->getTrackingNumber());
    }

    private function withOrderLock(ShipmentStatusPollingAttempt $attempt, callable $operation): bool
    {
        $shipment = ShipmentKey::fromKey($attempt->getShipmentKey());
        if ($this->siteId !== $shipment->getSiteId() || $attempt->getOrderId() !== (string) $shipment->getOrderId()) {
            return true;
        }
        $key = 'tracking-email:' . $attempt->getOrderId();
        if (! $this->lock->acquire($key)) {
            return false;
        }
        try {
            $order = wc_get_order((int) $attempt->getOrderId());
            if (! $order instanceof \WC_Order) {
                return true;
            }
            $order->read_meta_data(true);
            call_user_func($operation, $order, '_ydwc_tracking_email_' . hash('sha256', $attempt->getShipmentKey()));
            return true;
        } finally {
            $this->lock->release($key);
        }
    }

    private function schedule(string $shipmentKey, DateTimeImmutable $at): void
    {
        $this->scheduler->scheduleOnce(new ScheduledTask(self::TASK_NAME, $shipmentKey, $this->siteId), $at);
    }

    private function report(Throwable $failure): void
    {
        if (null !== $this->logger) {
            try {
                $this->logger->error('email.tracking_notification_failed', [
                    'component' => 'email',
                    'operation' => 'tracking_notification',
                    'failure_type' => get_class($failure),
                ]);
            } catch (Throwable $loggingFailure) {
                // Notification diagnostics must not fail shipment polling.
            }
        }
    }
}
