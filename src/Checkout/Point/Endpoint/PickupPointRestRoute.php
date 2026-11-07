<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Point\Endpoint;

use Throwable;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointPage;
use Yandex\Delivery\WooCommerce\Domain\Dto\PickupPoint\PickupPointSearchQuery;
use Yandex\Delivery\WooCommerce\Security\RateLimit\PublicRequestIdentity;
use Yandex\Delivery\WooCommerce\Security\RateLimit\RateLimitExceeded;
use Yandex\Delivery\WooCommerce\Security\RateLimit\RateLimitUnavailable;

/**
 * WordPress REST adapter for the public, read-only pickup-point search.
 *
 * It deliberately has no dependency on Plugin.php so its route registration
 * and public contract remain independently testable.
 */
final class PickupPointRestRoute
{
    public const NAMESPACE = 'yandex-delivery/v1';
    public const ROUTE     = '/pickup-points/search';

    /** @var PickupPointController */ private $controller;
    /** @var callable(string, string, array<string, mixed>): mixed */ private $routeRegistrar;
    /** @var callable */ private $identityFactory;
    /** @var callable */ private $searchAuthorizer;

    /**
     * @param callable(string, string, array<string, mixed>): mixed|null $routeRegistrar
     *     Receives namespace, route, and route definition.
     * @param callable|null $identityFactory Receives the REST request.
     * @param callable|null $searchAuthorizer Receives request, opaque group identity, and bounded query.
     */
    public function __construct(
        PickupPointController $controller,
        ?callable $routeRegistrar = null,
        ?callable $identityFactory = null,
        ?callable $searchAuthorizer = null
    ) {
        $this->controller      = $controller;
        $this->routeRegistrar  = $routeRegistrar ?? static function (
            string $namespace,
            string $route,
            array $definition
        ) {
            return register_rest_route($namespace, $route, $definition);
        };
        $this->identityFactory = $identityFactory ?? [ $this, 'serverIdentity' ];
        $this->searchAuthorizer = $searchAuthorizer ?? static function (): void {
            throw new \InvalidArgumentException('Pickup search authorization is unavailable.');
        };
    }

    public function register(): void
    {
        call_user_func(
            $this->routeRegistrar,
            self::NAMESPACE,
            self::ROUTE,
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'handle' ],
                'permission_callback' => '__return_true',
            ],
        );
    }

    /**
     * Native WordPress callback.
     *
     * @param mixed $request
     * @return mixed
     */
    public function handle($request)
    {
        $result = $this->dispatch($request);
        if (class_exists('\\WP_REST_Response')) {
            return new \WP_REST_Response($result['body'], $result['status']);
        }

        return $result;
    }

    /**
     * Contract-testable request dispatch independent from WordPress response classes.
     *
     * @param mixed $request
     * @return array{status: int, body: array<string, mixed>}
     */
    public function dispatch($request): array
    {
        if (
            ! is_object($request)
            || ! method_exists($request, 'get_method')
            || 'POST' !== strtoupper((string) $request->get_method())
        ) {
            return $this->error(400, 'invalid_request', false);
        }

        $search = $this->queryFromRequest($request);
        if (null === $search) {
            return $this->error(400, 'invalid_request', false);
        }
        try {
            $query = call_user_func(
                $this->searchAuthorizer,
                $request,
                $search['group_identity'],
                $search['query'],
            );
        } catch (Throwable $exception) {
            return $this->error(400, 'invalid_request', false);
        }
        if (! $query instanceof PickupPointSearchQuery) {
            return $this->error(400, 'invalid_request', false);
        }

        try {
            $identity = call_user_func($this->identityFactory, $request);
            if (! $identity instanceof PublicRequestIdentity) {
                return $this->error(503, 'rate_limit_unavailable', true);
            }
            $page = $this->controller->search($query, $identity);

            return [
                'status' => 200,
                'body'   => [
                    'schema_version' => 1,
                    'pickup_points'  => $this->publicPoints($page),
                ],
            ];
        } catch (RateLimitUnavailable $exception) {
            return $this->error(503, 'rate_limit_unavailable', true);
        } catch (RateLimitExceeded $exception) {
            return $this->error(429, 'rate_limited', true);
        } catch (Throwable $exception) {
            return $this->error(502, 'point_source_failed', true);
        }
    }

    /** @param mixed $request */
    public function serverIdentity($request): ?PublicRequestIdentity
    {
        $accountId = null;
        if (function_exists('get_current_user_id')) {
            $userId = get_current_user_id();
            if (is_int($userId) && 0 < $userId) {
                $accountId = (string) $userId;
            }
        }

        $sessionId = null;
        if (function_exists('WC')) {
            $woocommerce = WC();
            if (
                is_object($woocommerce)
                && isset($woocommerce->session)
                && is_object($woocommerce->session)
                && method_exists($woocommerce->session, 'get_customer_id')
            ) {
                $candidate = $woocommerce->session->get_customer_id();
                if (is_string($candidate) && '' !== trim($candidate)) {
                    $sessionId = $candidate;
                }
            }
        }

        $ipAddress = null;
        $remoteAddress = isset($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
            : null;
        if (is_string($remoteAddress) && false !== filter_var($remoteAddress, FILTER_VALIDATE_IP)) {
            $ipAddress = $remoteAddress;
        }

        /*
         * PublicRequestIdentity intentionally normalizes missing dimensions to
         * "unknown" for callers that have a stable dimension. A request with no
         * server-derived dimension at all must not become a shared bypass bucket.
         */
        if (null === $accountId && null === $sessionId && null === $ipAddress) {
            return null;
        }

        return new PublicRequestIdentity($accountId, $sessionId, $ipAddress);
    }

    /** @param object $request
     * @return array{group_identity: string, query: PickupPointSearchQuery}|null
     */
    private function queryFromRequest($request): ?array
    {
        if (! method_exists($request, 'get_json_params')) {
            return null;
        }
        $payload = $request->get_json_params();
        if (
            ! is_array($payload)
            || ! $this->hasOnlyKeys($payload, [ 'schema_version', 'bbox', 'group_identity' ])
            || ! isset($payload['schema_version'])
            || 1 !== $payload['schema_version']
            || ! isset($payload['bbox'])
            || ! is_array($payload['bbox'])
            || ! $this->hasOnlyKeys($payload['bbox'], [ 'latitude', 'longitude' ])
            || ! array_key_exists('group_identity', $payload)
            || ! is_string($payload['group_identity'])
            || 128 < strlen($payload['group_identity'])
        ) {
            return null;
        }

        $latitude  = $this->range($payload['bbox'], 'latitude', -90.0, 90.0);
        $longitude = $this->range($payload['bbox'], 'longitude', -180.0, 180.0);
        if (
            null === $latitude
            || null === $longitude
            || $latitude['from'] > $latitude['to']
            || $longitude['from'] > $longitude['to']
        ) {
            return null;
        }

        return [
            'group_identity' => $payload['group_identity'],
            'query'            => new PickupPointSearchQuery(
                $latitude['from'],
                $longitude['from'],
                $latitude['to'],
                $longitude['to'],
            ),
        ];
    }

    /**
     * @param array<string, mixed> $bounds
     * @return array{from: float, to: float}|null
     */
    private function range(array $bounds, string $key, float $minimum, float $maximum): ?array
    {
        if (
            ! isset($bounds[ $key ])
            || ! is_array($bounds[ $key ])
            || ! $this->hasOnlyKeys($bounds[ $key ], [ 'from', 'to' ])
            || ! array_key_exists('from', $bounds[ $key ])
            || ! array_key_exists('to', $bounds[ $key ])
            || ! $this->coordinate($bounds[ $key ]['from'], $minimum, $maximum)
            || ! $this->coordinate($bounds[ $key ]['to'], $minimum, $maximum)
        ) {
            return null;
        }

        return [
            'from' => (float) $bounds[ $key ]['from'],
            'to'   => (float) $bounds[ $key ]['to'],
        ];
    }

    /** @param mixed $value */
    private function coordinate($value, float $minimum, float $maximum): bool
    {
        if (! is_int($value) && ! is_float($value)) {
            return false;
        }
        $value = (float) $value;

        return ! is_infinite($value) && ! is_nan($value) && $minimum <= $value && $maximum >= $value;
    }

    /**
     * @param array<mixed> $value
     * @param list<string> $keys
     */
    private function hasOnlyKeys(array $value, array $keys): bool
    {
        foreach (array_keys($value) as $key) {
            if (! is_string($key) || ! in_array($key, $keys, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int, array<string, mixed>> */
    private function publicPoints(PickupPointPage $page): array
    {
        return array_map(
            [ PickupPointPublicView::class, 'fromPoint' ],
            $page->getPoints(),
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, bool $retriable): array
    {
        return [
            'status' => $status,
            'body'   => [
                'schema_version' => 1,
                'error'          => [
                    'code'      => $code,
                    'retriable' => $retriable,
                ],
            ],
        ];
    }
}
