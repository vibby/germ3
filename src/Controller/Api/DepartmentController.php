<?php

namespace App\Controller\Api;

use App\Api\Output;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The departments. */
#[Route('/api/v1')]
final class DepartmentController extends ApiController
{
    #[Route('/departments', name: 'api_departments', methods: ['GET'])]
    public function departments(): JsonResponse
    {
        return self::data(array_map(Output::department(...), $this->em->getRepository(\App\Entity\Department::class)->findBy([], ['name' => 'ASC'])));
    }
}
