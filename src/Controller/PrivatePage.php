<?php

namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;

/**
 * Pages outside a session, reached through a personal link: no search engine,
 * no cache, no address passed on to another site.
 */
trait PrivatePage
{
    private static function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
