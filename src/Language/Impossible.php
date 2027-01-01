<?php

namespace App\Language;

/** An action that is impossible in the present state, to show to the person. Its text is translated (see HasMessage). */
final class Impossible extends \DomainException
{
    use HasMessage;
}
