<?php

namespace App\Controller\Api;

use App\Api\Output;
use App\Entity\Role;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The roles. */
#[Route('/api/v1')]
final class RoleController extends ApiController
{
    #[Route('/roles', name: 'api_roles', methods: ['GET'])]
    public function roles(): JsonResponse
    {
        return self::data(array_map(Output::role(...), $this->em->getRepository(Role::class)->findBy([], ['label' => 'ASC'])));
    }
}
