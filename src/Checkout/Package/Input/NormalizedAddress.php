<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Checkout\Package\Input;

use InvalidArgumentException;
use JsonException;

/** Provider-neutral checkout destination normalized from a Woo package. */
final class NormalizedAddress
{
    /** @var array<string, string> */
    private $fields;

    /** @param array<string, mixed> $destination */
    public static function fromWooDestination(array $destination): self
    {
        $fields = [];
        foreach ([ 'country', 'state', 'postcode', 'city', 'address_1', 'address_2' ] as $key) {
            $value = $destination[ $key ] ?? null;
            if ('address_1' === $key && (null === $value || '' === trim((string) $value))) {
                $value = $destination['address'] ?? null;
            }
            if (! is_scalar($value) && null !== $value) {
                throw new InvalidArgumentException('The checkout destination address is malformed.');
            }
            $fields[ $key ] = null === $value ? '' : trim((string) $value);
        }

        if ('' === $fields['city']) {
            throw new IncompleteCheckoutAddress('The checkout destination requires a city.');
        }

        return new self($fields);
    }

    /** @param array<string, string> $fields */
    private function __construct(array $fields)
    {
        $this->fields = $fields;
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return $this->fields;
    }

    /**
     * Checkout editors may keep the entire street address in the second line.
     * The legacy form is retained only to validate existing order evidence.
     */
    public function toProviderLine(bool $includeAddressDetails = true): string
    {
        $parts = [];
        $keys = [ 'postcode', 'state', 'city', 'address_1' ];
        if ($includeAddressDetails) {
            $keys[] = 'address_2';
        }
        foreach ($keys as $key) {
            $value = $this->fields[ $key ];
            if ('' !== $value && ! in_array($value, $parts, true)) {
                $parts[] = $value;
            }
        }

        return implode(', ', $parts);
    }

    public function hasStreetAddress(bool $includeAddressDetails = true): bool
    {
        return '' !== $this->fields['address_1'] || ($includeAddressDetails && '' !== $this->fields['address_2']);
    }

    public function assertDomesticRu(): void
    {
        if ('' === $this->fields['country']) {
            throw new IncompleteCheckoutAddress('The checkout destination requires a country.');
        }
        if ('RU' !== strtoupper($this->fields['country'])) {
            throw new InvalidArgumentException('Yandex Delivery supports only destinations in Russia.');
        }
    }

    public function fingerprint(): string
    {
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Provider-neutral value object also runs outside WordPress.
            $json = json_encode(
                $this->fields,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining is not output.
            throw new InvalidArgumentException('The checkout destination cannot be encoded.', 0, $exception);
        }

        return hash('sha256', $json);
    }
}
