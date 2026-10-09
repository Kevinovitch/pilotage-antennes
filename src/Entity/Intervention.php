<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\InterventionPriority;
use App\Exception\InterventionAlreadyClosedException;
use App\Repository\InterventionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: InterventionRepository::class)]
#[ORM\Index(name: 'idx_intervention_antenna_created_at', columns: ['antenna_id', 'created_at'])]
#[ORM\UniqueConstraint(
    name: 'uniq_active_intervention_per_antenna',
    columns: ['antenna_id'],
    // Parentheses match the normalized form PostgreSQL returns, otherwise the schema diff sees a change
    options: ['where' => '(ended_at IS NULL)'],
)]
final class Intervention
{
    // Object-valued properties are not readonly: Doctrine compares readonly values by identity
    // and rejects re-hydrating an equal object (lazy loading, refresh)
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private readonly Antenna $antenna;

    #[ORM\Column(type: Types::TEXT)]
    private readonly string $description;

    #[ORM\Column(length: 255)]
    private readonly string $technicianIdentity;

    #[ORM\Column(length: 6, enumType: InterventionPriority::class)]
    private readonly InterventionPriority $priority;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    public function __construct(
        Antenna $antenna,
        string $description,
        string $technicianIdentity,
        InterventionPriority $priority,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
        $this->antenna = $antenna;
        $this->description = $description;
        $this->technicianIdentity = $technicianIdentity;
        $this->priority = $priority;
        $this->createdAt = $createdAt;
        // Creation is only allowed without an active intervention, so the antenna always goes down here
        $antenna->markDown();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getAntenna(): Antenna
    {
        return $this->antenna;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getTechnicianIdentity(): string
    {
        return $this->technicianIdentity;
    }

    public function getPriority(): InterventionPriority
    {
        return $this->priority;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    /**
     * @throws InterventionAlreadyClosedException
     */
    public function close(\DateTimeImmutable $endedAt): void
    {
        if (null !== $this->endedAt) {
            throw new InterventionAlreadyClosedException($this->id);
        }

        $this->endedAt = $endedAt;
        // Only the active intervention can be closed, so the antenna always comes back up here
        $this->antenna->markUp();
    }
}
