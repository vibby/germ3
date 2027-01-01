<?php

namespace App\Controller\Api;

use App\Api\Output;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The duties (positions), within the token's scope. */
#[Route('/api/v1')]
final class DutyController extends ApiController
{
    public function __construct(
        private readonly \App\Repository\DutyRepository $duties,
    ) {
    }

    #[Route('/duties', name: 'api_duties', methods: ['GET'])]
    public function duties(): JsonResponse
    {
        return self::data(array_map(Output::duty(...), $this->scope->duties($this->duties->inOrder())));
    }

    #[Route('/duties/{id}', name: 'api_duty', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function duty(int $id): JsonResponse
    {
        $duty = $this->find(\App\Entity\Duty::class, $id);
        if (!$this->scope->covers($duty)) {
            throw $this->createAccessDeniedException();
        }

        return self::data(Output::duty($duty));
    }
}
