<?php

namespace App\Controller\Api;

use App\Support\Values;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Yaml\Yaml;

/** The API's OpenAPI description: public. */
#[Route('/api/v1')]
final class DocController extends ApiController
{
    #[Route('/doc', name: 'api_doc', methods: ['GET'])]
    public function doc(): JsonResponse
    {
        $doc = Values::map(Yaml::parseFile(__DIR__.'/../../../config/api/openapi.yaml'));
        $address = $this->generateUrl('api_doc', [], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL);
        $doc['servers'] = [['url' => substr($address, 0, -\strlen('/doc'))]];

        return new JsonResponse($doc);
    }
}
