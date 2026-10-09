<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ListAntennasQuery;
use App\Http\ResourcePresenter;
use App\Repository\AntennaRepository;
use App\Repository\InterventionRepository;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class AntennaController
{
    public function __construct(
        private AntennaRepository $antennas,
        private InterventionRepository $interventions,
        private ResourcePresenter $presenter,
    ) {
    }

    #[Route('/api/antennas', name: 'api_antennas_list', methods: ['GET'])]
    #[OA\Get(summary: 'Lister les antennes avec leur dernière intervention')]
    #[OA\Response(
        response: 200,
        description: 'Page d\'antennes filtrée',
        content: new OA\JsonContent(ref: '#/components/schemas/AntennaList', example: [
            'data' => [[
                'id' => '0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41',
                'name' => 'LYO-PART-0042',
                'city' => 'Lyon',
                'status' => 'DOWN',
                'created_at' => '2026-09-14T08:12:00+00:00',
                'last_intervention' => [
                    'id' => '0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10',
                    'description' => 'Remplacement du module radio',
                    'technician_identity' => 'Camille Martin',
                    'priority' => 'HIGH',
                    'created_at' => '2026-10-07T09:30:00+00:00',
                    'ended_at' => null,
                ],
            ]],
            'meta' => ['page' => 1, 'limit' => 50, 'total' => 1284, 'total_pages' => 26],
        ]),
    )]
    #[OA\Response(
        response: 422,
        description: 'Filtre ou pagination invalide',
        content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/ProblemDetails'), example: [
            'type' => 'https://api.example/errors/validation-failed',
            'title' => 'Validation Failed',
            'status' => 422,
            'detail' => 'status: The value you selected is not a valid choice.',
            'violations' => [['propertyPath' => 'status', 'title' => 'The value you selected is not a valid choice.']],
        ]),
    )]
    public function list(
        // 404 by default: an invalid filter is a validation error, not a missing resource
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        ListAntennasQuery $query = new ListAntennasQuery(),
    ): JsonResponse {
        $antennas = $this->antennas->findPage($query);

        return new JsonResponse($this->presenter->antennaList(
            $query,
            $antennas,
            $this->interventions->findLatestByAntenna($antennas),
            $this->antennas->countMatching($query),
        ));
    }
}
