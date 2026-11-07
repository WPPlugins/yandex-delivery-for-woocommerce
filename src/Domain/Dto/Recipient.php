<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Domain\Dto;

use InvalidArgumentException;

final class Recipient
{
    /** @var string */
    private $firstName;

    /** @var string */
    private $phone;

    /** @var string|null */
    private $lastName;

    /** @var string|null */
    private $patronymic;

    /** @var string|null */
    private $email;

    public function __construct(
        string $firstName,
        string $phone,
        ?string $lastName = null,
        ?string $patronymic = null,
        ?string $email = null
    ) {
        if ('' === trim($firstName) || '' === trim($phone)) {
            throw new InvalidArgumentException('Recipient first name and phone are required.');
        }
        foreach ([ $lastName, $patronymic, $email ] as $optionalContactField) {
            if (null !== $optionalContactField && '' === trim($optionalContactField)) {
                throw new InvalidArgumentException('Optional recipient contact fields cannot be empty.');
            }
        }

        $this->firstName  = $firstName;
        $this->phone      = $phone;
        $this->lastName   = $lastName;
        $this->patronymic = $patronymic;
        $this->email      = $email;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function getPhone(): string
    {
        return $this->phone;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function getPatronymic(): ?string
    {
        return $this->patronymic;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }
}
