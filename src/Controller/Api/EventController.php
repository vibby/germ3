<?php

namespace App\Controller\Api;

use App\Api\Output;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** The events (services of a Saturday). */
#[Route('/api/v1')]
final class EventController extends ApiController
{
    #[Route('/events', name: 'api_events', methods: ['GET'])]
    public function events(): JsonResponse
    {
        return self::data(array_map(Output::event(...), $this->em->getRepository(\App\Entity\Event::class)->findBy([], ['rank' => 'ASC'])));
    }
}
