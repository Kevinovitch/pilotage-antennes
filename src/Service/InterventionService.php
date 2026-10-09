<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\CreateInterventionRequest;
use App\Entity\Antenna;
use App\Entity\Intervention;
use App\Exception\ActiveInterventionExistsException;
use App\Exception\AntennaNotFoundException;
use App\Exception\InterventionAlreadyClosedException;
use App\Exception\InterventionNotFoundException;
use App\Repository\InterventionRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class InterventionService
{
    private const string ACTIVE_INTERVENTION_INDEX = 'uniq_active_intervention_per_antenna';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private InterventionRepository $interventions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws AntennaNotFoundException
     * @throws ActiveInterventionExistsException
     */
    public function create(Uuid $antennaId, CreateInterventionRequest $request): Intervention
    {
        try {
            // On any exception, wrapInTransaction() rolls back and closes the entity manager;
            // the kernel's services_resetter reopens it before the next request, including in worker mode
            return $this->entityManager->wrapInTransaction(function () use ($antennaId, $request): Intervention {
                // SELECT … FOR UPDATE: concurrent creations on the same antenna wait here, one at a time.
                // The check below runs once the lock is held, so it sees what the previous holder committed.
                $antenna = $this->entityManager->find(Antenna::class, $antennaId, LockMode::PESSIMISTIC_WRITE)
                    ?? throw new AntennaNotFoundException($antennaId);

                $active = $this->interventions->findActiveFor($antenna);
                if (null !== $active) {
                    throw new ActiveInterventionExistsException($antennaId, $active->getId());
                }

                // The constructor sets the antenna DOWN, in the same transaction
                $intervention = new Intervention(
                    $antenna,
                    $request->description,
                    $request->technicianIdentity,
                    $request->interventionPriority(),
                    $this->clock->now(),
                );
                $this->entityManager->persist($intervention);

                return $intervention;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Last line of defence, for a write that bypassed the lock: the partial unique index still refuses it
            if (!str_contains($exception->getMessage(), self::ACTIVE_INTERVENTION_INDEX)) {
                throw $exception;
            }

            throw new ActiveInterventionExistsException($antennaId, null, $exception);
        }
    }

    /**
     * @throws InterventionNotFoundException
     * @throws InterventionAlreadyClosedException
     */
    public function close(Uuid $interventionId): Intervention
    {
        return $this->entityManager->wrapInTransaction(function () use ($interventionId): Intervention {
            // Read without lock, only to find the antenna, which never changes: its state may already be stale
            $intervention = $this->entityManager->find(Intervention::class, $interventionId)
                ?? throw new InterventionNotFoundException($interventionId);

            // SELECT … FOR UPDATE on the antenna, as in create(): both operations take the same lock first,
            // so a creation and a closure on the same antenna run one at a time, without deadlock
            $this->entityManager->refresh($intervention->getAntenna(), LockMode::PESSIMISTIC_WRITE);
            // Re-read once the lock is held: sees an ended_at committed by the previous holder
            $this->entityManager->refresh($intervention);

            // Throws if already closed; otherwise sets the antenna UP, in the same transaction
            $intervention->close($this->clock->now());

            return $intervention;
        });
    }
}
