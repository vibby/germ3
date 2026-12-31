<?php

namespace App\Api;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/** The token's rate is exceeded. */
final class TooManyRequests extends AuthenticationException
{
}
