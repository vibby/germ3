<?php

namespace App\Language;

/** An input or a request that was refused, to show to the person. Its text is translated (see HasMessage). */
final class Refusal extends \InvalidArgumentException
{
    use HasMessage;
}
