<?php

namespace App\Controller\Api;

use App\Api\Output;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The quarters. */
#[Route('/api/v1')]
final class QuarterController extends ApiController
{
    #[Route('/quarters', name: 'api_quarters', methods: ['GET'])]
    public function quarters(): JsonResponse
    {
        return self::data(array_map(Output::quarter(...), $this->em->getRepository(\App\Entity\Quarter::class)->findBy([], ['id' => 'DESC'])));
    }

    #[Route('/quarters/{id}', name: 'api_quarter', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function quarter(int $id): JsonResponse
    {
        return self::data(Output::quarter($this->find(\App\Entity\Quarter::class, $id)));
    }
}
