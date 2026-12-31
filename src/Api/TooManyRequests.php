<?php

namespace App\Api;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/** Le débit du jeton est dépassé. */
final class TooManyRequests extends AuthenticationException
{
}
