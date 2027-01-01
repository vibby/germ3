<?php

namespace App\Controller\Api;

use App\Api\Output;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The venues. */
#[Route('/api/v1')]
final class VenueController extends ApiController
{
    #[Route('/venues', name: 'api_venues', methods: ['GET'])]
    public function venues(): JsonResponse
    {
        return self::data(array_map(Output::venue(...), $this->em->getRepository(\App\Entity\Venue::class)->findBy([], ['rank' => 'ASC'])));
    }
}
