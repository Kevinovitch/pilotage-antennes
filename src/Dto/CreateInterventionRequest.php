<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\InterventionPriority;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateInterventionRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $description,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $technicianIdentity,
        // A string, not the enum: a failed enum denormalization would expose the enum class name in the 422
        #[Assert\Choice(callback: 'priorityValues')]
        public string $priority,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function priorityValues(): array
    {
        return array_map(static fn (InterventionPriority $priority): string => $priority->value, InterventionPriority::cases());
    }

    public function interventionPriority(): InterventionPriority
    {
        return InterventionPriority::from($this->priority);
    }
}
