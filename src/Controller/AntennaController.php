<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ListAntennasQuery;
use App\Http\ResourcePresenter;
use App\Repository\AntennaRepository;
use App\Repository\InterventionRepository;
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
