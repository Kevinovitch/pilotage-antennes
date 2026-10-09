<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AntennaStatus;
use App\Repository\AntennaRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: AntennaRepository::class)]
#[ORM\Index(name: 'idx_antenna_city_status', columns: ['city', 'status'])]
// Serves the list order and, later, cursor pagination on the same keys
#[ORM\Index(name: 'idx_antenna_created_at_id', columns: ['created_at', 'id'])]
final class Antenna
{
    // Object-valued properties are not readonly: Doctrine compares readonly values by identity
    // and rejects re-hydrating an equal object (lazy loading, refresh)
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\Column(length: 255)]
    private readonly string $name;

    #[ORM\Column(length: 100)]
    private readonly string $city;

    #[ORM\Column(length: 4, enumType: AntennaStatus::class, options: ['default' => 'UP'])]
    private AntennaStatus $status = AntennaStatus::Up;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $name, string $city, \DateTimeImmutable $createdAt)
    {
        $this->id = Uuid::v7();
        $this->name = $name;
        $this->city = $city;
        $this->createdAt = $createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function getStatus(): AntennaStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function markDown(): void
    {
        $this->status = AntennaStatus::Down;
    }

    public function markUp(): void
    {
        $this->status = AntennaStatus::Up;
    }
}
