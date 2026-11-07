<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Application\Document\Runtime;

use Yandex\Delivery\WooCommerce\Domain\Dto\Document\HandoverActRequest;
use Yandex\Delivery\WooCommerce\Domain\Dto\Document\LabelDocumentRequest;

/** Strict, canonical and JSON-only v1 document request envelope. */
final class DocumentRequestV1
{
    public const MAX_PDF_BYTES = 10485760;
    /** @var string */ private $siteId;
    /** @var string */ private $jobId;
    /** @var string */ private $kind;
    /** @var array<string, mixed> */ private $payload;
    /** @var object|null */ private $domainRequest;
    /** @param array<string, mixed> $payload */
    private function __construct(
        string $siteId,
        string $jobId,
        string $kind,
        array $payload,
        ?object $domainRequest = null
    ) {
        $this->siteId = $siteId;
        $this->jobId = $jobId;
        $this->kind = $kind;
        $this->payload = $payload;
        $this->domainRequest = $domainRequest;
    }
    public static function labels(string $siteId, string $jobId, LabelDocumentRequest $request): self
    {
        return self::make($siteId, $jobId, 'labels', $request);
    }
    public static function handoverAct(string $siteId, string $jobId, HandoverActRequest $request): self
    {
        return self::make($siteId, $jobId, 'handover_act', $request);
    }
    private static function make(string $siteId, string $jobId, string $kind, object $request): self
    {
        if ('' === $siteId || '' === $jobId) {
            throw new \InvalidArgumentException('A site and job id are required.');
        }

        return new self($siteId, $jobId, $kind, self::normalise($request), $request);
    }
    public static function fromJson(string $json, ?string $hash = null): self
    {
        if (null !== $hash && !hash_equals($hash, hash('sha256', $json))) {
            throw new \InvalidArgumentException('Document request hash mismatch.');
        }
        try {
            $v = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Invalid document request JSON.');
        }
        if (
            !is_array($v)
            || array_keys($v) !== ['version','kind','site_id','job_id','payload']
            || 1 !== $v['version']
            || !in_array($v['kind'], ['labels','handover_act'], true)
            || !is_string($v['site_id'])
            || '' === $v['site_id']
            || !is_string($v['job_id'])
            || '' === $v['job_id']
            || !is_array($v['payload'])
            || self::encode($v) !== $json
        ) {
            throw new \InvalidArgumentException('Invalid document request JSON.');
        }
        return new self($v['site_id'], $v['job_id'], $v['kind'], $v['payload']);
    }
    public function siteId(): string
    {
        return $this->siteId;
    }

    public function jobId(): string
    {
        return $this->jobId;
    }

    public function kind(): string
    {
        return $this->kind;
    }
    /** @return array<string, mixed> */
    public function payload(): array
    {
        return $this->payload;
    }
    /** Rebuilds the exact typed provider request after a database round trip. */
    public function domainRequest(): object
    {
        if (null !== $this->domainRequest) {
            return $this->domainRequest;
        }
        /** @var class-string $class */
        $class = 'labels' === $this->kind ? LabelDocumentRequest::class : HandoverActRequest::class;
        $this->domainRequest = self::hydrateObject($class, $this->payload);
        return $this->domainRequest;
    }
    public function json(): string
    {
        return self::encode(
            [
                'version' => 1,
                'kind' => $this->kind,
                'site_id' => $this->siteId,
                'job_id' => $this->jobId,
                'payload' => $this->payload,
            ],
        );
    }
    public function hash(): string
    {
        return hash('sha256', $this->json());
    }
    /** @param array<string, mixed> $v */
    private static function encode(array $v): string
    {
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    /**
     * @param class-string $class
     * @param array<string, mixed> $values
     */
    private static function hydrateObject(string $class, array $values): object
    {
        try {
            $reflection = new \ReflectionClass($class);
            $constructor = $reflection->getConstructor();
            if (null !== $constructor && $constructor->isPublic()) {
                $args = [];
                foreach ($constructor->getParameters() as $parameter) {
                    $name = $parameter->getName();
                    if (!array_key_exists($name, $values)) {
                        if ($parameter->isDefaultValueAvailable()) {
                            $args[] = $parameter->getDefaultValue();
                            continue;
                        }
                        throw new \InvalidArgumentException('Missing typed document request field.');
                    }
                    $args[] = self::hydrateValue($parameter, $values[$name]);
                }
                return $reflection->newInstanceArgs($args);
            }
            $object = $reflection->newInstanceWithoutConstructor();
            foreach ($values as $name => $value) {
                if (!$reflection->hasProperty($name)) {
                    throw new \InvalidArgumentException('Unknown typed document request field.');
                }
                $property = $reflection->getProperty($name);
                if (PHP_VERSION_ID < 80100) {
                    $property->setAccessible(true);
                } $property->setValue($object, $value);
            }
            return $object;
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Cannot rebuild typed document request.');
        }
    }
    /**
     * @param mixed $value
     * @return mixed
     */
    private static function hydrateValue(\ReflectionParameter $parameter, $value)
    {
        $type = $parameter->getType();
        if ($type instanceof \ReflectionNamedType && !$type->isBuiltin() && is_array($value)) {
            $class = $type->getName();
            if (! class_exists($class)) {
                throw new \InvalidArgumentException('Unknown typed document request field class.');
            }
            /** @var class-string $class */
            return self::hydrateObject($class, $value);
        }
        return $value;
    }
    /** @return array<string,mixed> */ private static function normalise(object $value): array
    {
        $value = self::normaliseValue($value);
        if (!is_array($value) || array_values($value) === $value) {
            throw new \InvalidArgumentException('Document request must encode typed fields.');
        }

        return $value;
    }
    /**
     * @param mixed $value
     * @return mixed
     */
    private static function normaliseValue($value)
    {
        if ($value instanceof \JsonSerializable) {
            return self::normaliseValue($value->jsonSerialize());
        }
        if (is_array($value)) {
            $out = [];
            $list = array_values($value) === $value;
            foreach ($value as $k => $v) {
                if ($list) {
                    $out[] = self::normaliseValue($v);
                } else {
                    $out[(string)$k] = self::normaliseValue($v);
                }
            } if (!$list) {
                ksort($out, SORT_STRING);
            }

            return $out;
        }
        if (is_object($value)) {
            $out = [];
            $r = new \ReflectionObject($value);
            do {
                foreach ($r->getProperties() as $p) {
                    if ($p->isStatic()) {
                        continue;
                    } if (PHP_VERSION_ID < 80100) {
                        $p->setAccessible(true);
                    } $out[$p->getName()] = self::normaliseValue($p->getValue($value));
                }
            } while ($r = $r->getParentClass());
            ksort($out, SORT_STRING);
            return $out;
        }
        if (is_null($value) || is_string($value) || is_int($value) || is_bool($value) || is_float($value)) {
            return $value;
        }
        throw new \InvalidArgumentException('Invalid request field.');
    }
}
