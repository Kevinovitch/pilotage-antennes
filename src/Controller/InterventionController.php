<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\CreateInterventionRequest;
use App\Http\ResourcePresenter;
use App\Service\InterventionService;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[OA\Post(summary: 'Créer une intervention et passer l\'antenne à DOWN')]
    // Inferred as optional and nullable from the argument, which is nullable only to turn an empty body into a 400
    #[OA\RequestBody(required: true, content: new Model(type: CreateInterventionRequest::class))]
    #[Security(name: 'bearerAuth')]
    #[OA\Response(
        response: 201,
        description: 'Intervention créée ; son `id` sert à la clôture. Aucun en-tête `Location`.',
        content: new OA\JsonContent(ref: '#/components/schemas/Intervention', example: [
            'id' => '0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10',
            'description' => 'Remplacement du module radio',
            'technician_identity' => 'Camille Martin',
            'priority' => 'HIGH',
            'created_at' => '2026-10-07T09:30:00+00:00',
            'ended_at' => null,
        ]),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/BadRequest', description: 'Corps vide ou JSON malformé')]
    #[OA\Response(response: 401, ref: '#/components/responses/Unauthorized')]
    #[OA\Response(
        response: 404,
        description: 'Antenne inexistante, ou identifiant qui n\'est pas un UUID (rejeté avant l\'authentification)',
        content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/ProblemDetails'), examples: [
            new OA\Examples(example: 'antenna_not_found', summary: 'Antenne inexistante', value: [
                'type' => 'https://api.example/errors/antenna-not-found',
                'title' => 'Antenna not found',
                'status' => 404,
                'detail' => 'Antenna 0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41 not found.',
            ]),
            new OA\Examples(example: 'not_a_uuid', summary: 'Identifiant qui n\'est pas un UUID', value: [
                'type' => 'https://api.example/errors/not-found',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Not Found',
            ]),
        ]),
    )]
    #[OA\Response(
        response: 409,
        description: 'L\'antenne a déjà une intervention active ; rien n\'est modifié',
        content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/ProblemDetails'), examples: [
            new OA\Examples(example: 'active_intervention_exists', summary: 'Intervention active déjà existante', value: [
                'type' => 'https://api.example/errors/active-intervention-exists',
                'title' => 'Active intervention already exists',
                'status' => 409,
                'detail' => 'Antenna 0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41 already has an active intervention (0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10).',
            ]),
            new OA\Examples(example: 'unique_index_violation', summary: 'Doublon arrêté par l\'index unique partiel : intervention active inconnue après l\'annulation', value: [
                'type' => 'https://api.example/errors/active-intervention-exists',
                'title' => 'Active intervention already exists',
                'status' => 409,
                'detail' => 'Antenna 0192f3a1-7c2e-7b4a-9f10-3d5e8a6b2c41 already has an active intervention.',
            ]),
        ]),
    )]
    #[OA\Response(
        response: 415,
        description: 'Corps non vide qui n\'est pas déclaré en JSON (`text/plain`, formulaire, `Content-Type` absent)',
        content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/ProblemDetails'), example: [
            'type' => 'https://api.example/errors/unsupported-media-type',
            'title' => 'Unsupported Media Type',
            'status' => 415,
            'detail' => 'Unsupported Media Type',
        ]),
    )]
    #[OA\Response(
        response: 422,
        description: 'Champ manquant, de mauvais type ou invalide : une entrée par champ dans `violations`',
        content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/ProblemDetails'), example: [
            'type' => 'https://api.example/errors/validation-failed',
            'title' => 'Validation Failed',
            'status' => 422,
            'detail' => 'priority: The value you selected is not a valid choice.',
            'violations' => [['propertyPath' => 'priority', 'title' => 'The value you selected is not a valid choice.']],
        ]),
    )]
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
    #[OA\Patch(summary: 'Clôturer une intervention et repasser l\'antenne à UP')]
    #[Security(name: 'bearerAuth')]
    #[OA\Response(
        response: 200,
        description: 'Intervention clôturée ; `ended_at` est fixé par le serveur',
        content: new OA\JsonContent(ref: '#/components/schemas/Intervention', example: [
            'id' => '0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10',
            'description' => 'Remplacement du module radio',
            'technician_identity' => 'Camille Martin',
            'priority' => 'HIGH',
            'created_at' => '2026-10-07T09:30:00+00:00',
            'ended_at' => '2026-10-07T11:45:00+00:00',
        ]),
    )]
    #[OA\Response(response: 400, ref: '#/components/responses/BadRequest', description: 'Corps non vide : la clôture n\'en accepte aucun, `{}` compris')]
    #[OA\Response(response: 401, ref: '#/components/responses/Unauthorized')]
    #[OA\Response(
        response: 404,
        description: 'Intervention inexistante, ou identifiant qui n\'est pas un UUID (rejeté avant l\'authentification)',
        content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/ProblemDetails'), examples: [
            new OA\Examples(example: 'intervention_not_found', summary: 'Intervention inexistante', value: [
                'type' => 'https://api.example/errors/intervention-not-found',
                'title' => 'Intervention not found',
                'status' => 404,
                'detail' => 'Intervention 0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10 not found.',
            ]),
            new OA\Examples(example: 'not_a_uuid', summary: 'Identifiant qui n\'est pas un UUID', value: [
                'type' => 'https://api.example/errors/not-found',
                'title' => 'Not Found',
                'status' => 404,
                'detail' => 'Not Found',
            ]),
        ]),
    )]
    #[OA\Response(
        response: 409,
        description: 'Intervention déjà clôturée ; rien n\'est modifié',
        content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/ProblemDetails'), example: [
            'type' => 'https://api.example/errors/intervention-already-closed',
            'title' => 'Intervention already closed',
            'status' => 409,
            'detail' => 'Intervention 0192f4b7-1a9d-7e33-8c02-5f7a1b9e4d10 is already closed.',
        ]),
    )]
    public function close(Uuid $id, Request $request): JsonResponse
    {
        // The server sets ended_at: any body, even {}, is refused rather than silently ignored
        if ('' !== $request->getContent()) {
            throw new BadRequestHttpException();
        }

        return new JsonResponse($this->presenter->intervention($this->interventions->close($id)));
    }
}
