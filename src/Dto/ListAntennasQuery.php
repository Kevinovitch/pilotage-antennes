<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\AntennaStatus;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ListAntennasQuery
{
    public const int MAX_LIMIT = 200;

    // intdiv(PHP_INT_MAX, MAX_LIMIT): guards the offset computation against integer overflow, not a business rule
    public const int MAX_PAGE = 46_116_860_184_273_879;

    public function __construct(
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Length(max: 100)]
        public ?string $city = null,
        // A string, not the enum: a failed enum denormalization would expose the enum class name in the 422
        #[Assert\Choice(callback: 'statusValues')]
        public ?string $status = null,
        #[Assert\Range(min: 1, max: self::MAX_PAGE)]
        public int $page = 1,
        #[Assert\Range(min: 1, max: self::MAX_LIMIT)]
        public int $limit = 50,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function statusValues(): array
    {
        return array_map(static fn (AntennaStatus $status): string => $status->value, AntennaStatus::cases());
    }

    public function antennaStatus(): ?AntennaStatus
    {
        return null === $this->status ? null : AntennaStatus::from($this->status);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->limit;
    }

    public function totalPages(int $total): int
    {
        return intdiv($total + $this->limit - 1, $this->limit);
    }
}
