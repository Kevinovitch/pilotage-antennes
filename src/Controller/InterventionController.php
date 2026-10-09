<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\CreateInterventionRequest;
use App\Http\ResourcePresenter;
use App\Service\InterventionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

#[AsController]
final readonly class InterventionController
{
    public function __construct(
        private InterventionService $interventions,
        private ResourcePresenter $presenter,
    ) {
    }

    // The UUID requirement turns a malformed identifier into a routing 404, before any SQL query
    #[Route('/api/antennas/{antennaId}/interventions', name: 'api_interventions_create', requirements: ['antennaId' => Requirement::UUID], methods: ['POST'])]
    public function create(
        Uuid $antennaId,
        // Nullable: an empty body would otherwise be a 422 without violations; it is not a JSON document, hence 400
        #[MapRequestPayload(acceptFormat: 'json')]
        ?CreateInterventionRequest $request = null,
    ): JsonResponse {
        $intervention = $this->interventions->create($antennaId, $request ?? throw new BadRequestHttpException());

        return new JsonResponse($this->presenter->intervention($intervention), Response::HTTP_CREATED);
    }

    #[Route('/api/interventions/{id}/close', name: 'api_interventions_close', requirements: ['id' => Requirement::UUID], methods: ['PATCH'])]
    public function close(Uuid $id, Request $request): JsonResponse
    {
        // The server sets ended_at: any body, even {}, is refused rather than silently ignored
        if ('' !== $request->getContent()) {
            throw new BadRequestHttpException();
        }

        return new JsonResponse($this->presenter->intervention($this->interventions->close($id)));
    }
}
