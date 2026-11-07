<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\CourierPickup\Selection;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are not rendered output.
// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical signed JSON must not depend on WordPress helpers.
// phpcs:disable Generic.Files.LineLength.TooLong -- Security predicates remain clearer as single expressions.

use JsonException;
use Yandex\Delivery\WooCommerce\Ports\Clock;

/** Versioned, site/context-bound HMAC token. Parsed identity is never trusted alone. */
final class PickupCandidateTokenCodec
{
    private const VERSION = 1;

    /** @var string */ private $secret;
    /** @var Clock */ private $clock;
    /** @var int */ private $ttlSeconds;

    public function __construct(string $secret, Clock $clock, int $ttlSeconds = 300)
    {
        if (32 > strlen($secret) || 30 > $ttlSeconds || 900 < $ttlSeconds) {
            throw new \InvalidArgumentException('Pickup candidate token configuration is invalid.');
        }
        $this->secret = $secret;
        $this->clock = $clock;
        $this->ttlSeconds = $ttlSeconds;
    }

    public function issue(string $siteId, string $context, string $shipmentKey, string $fingerprint): string
    {
        $this->assertContext($siteId, $context);
        if ('' === trim($shipmentKey) || 1 !== preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) {
            throw new \InvalidArgumentException('Pickup candidate token claims are invalid.');
        }
        $payload = [
            'v' => self::VERSION,
            'site' => $siteId,
            'ctx' => hash('sha256', $context),
            'shipment' => $shipmentKey,
            'fingerprint' => $fingerprint,
            'exp' => $this->clock->now()->getTimestamp() + $this->ttlSeconds,
        ];
        try {
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new \InvalidArgumentException('Pickup candidate token claims are invalid.');
        }
        $encoded = $this->base64UrlEncode($json);

        return 'p65v1.' . $encoded . '.' . $this->base64UrlEncode(hash_hmac('sha256', $encoded, $this->secret, true));
    }

    /** @return array{shipment:string,fingerprint:string} */
    public function decode(string $token, string $siteId, string $context): array
    {
        $this->assertContext($siteId, $context);
        $parts = explode('.', $token);
        if (3 !== count($parts) || 'p65v1' !== $parts[0]) {
            throw new PickupSelectionFailure(PickupSelectionFailure::TOKEN_INVALID);
        }
        $expected = hash_hmac('sha256', $parts[1], $this->secret, true);
        $signature = $this->base64UrlDecode($parts[2]);
        if (null === $signature || ! hash_equals($expected, $signature)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::TOKEN_INVALID);
        }
        $json = $this->base64UrlDecode($parts[1]);
        if (null === $json) {
            throw new PickupSelectionFailure(PickupSelectionFailure::TOKEN_INVALID);
        }
        try {
            $payload = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            throw new PickupSelectionFailure(PickupSelectionFailure::TOKEN_INVALID);
        }
        if (
            ! is_array($payload) || self::VERSION !== ($payload['v'] ?? null)
            || ! is_string($payload['site'] ?? null) || ! is_string($payload['ctx'] ?? null)
            || ! is_string($payload['shipment'] ?? null) || ! is_string($payload['fingerprint'] ?? null)
            || ! is_int($payload['exp'] ?? null) || 1 !== preg_match('/^[a-f0-9]{64}$/D', $payload['fingerprint'])
        ) {
            throw new PickupSelectionFailure(PickupSelectionFailure::TOKEN_INVALID);
        }
        if (! hash_equals($siteId, $payload['site']) || ! hash_equals(hash('sha256', $context), $payload['ctx'])) {
            throw new PickupSelectionFailure(PickupSelectionFailure::TOKEN_CONTEXT_MISMATCH);
        }
        if ($payload['exp'] <= $this->clock->now()->getTimestamp()) {
            throw new PickupSelectionFailure(PickupSelectionFailure::TOKEN_EXPIRED);
        }

        return [ 'shipment' => $payload['shipment'], 'fingerprint' => $payload['fingerprint'] ];
    }

    private function assertContext(string $siteId, string $context): void
    {
        if ('' === trim($siteId) || '' === trim($context)) {
            throw new PickupSelectionFailure(PickupSelectionFailure::INVALID_CONTEXT);
        }
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        if ('' === $value || 1 === preg_match('/[^A-Za-z0-9_-]/D', $value)) {
            return null;
        }
        $padding = strlen($value) % 4;
        $decoded = base64_decode(strtr($value, '-_', '+/') . (0 === $padding ? '' : str_repeat('=', 4 - $padding)), true);

        return false === $decoded ? null : $decoded;
    }
}
