<?php

namespace App\Language;

/** A failure (external service, file…), to show to the person. Its text is translated (see HasMessage). */
final class Failure extends \RuntimeException
{
    use HasMessage;
}
