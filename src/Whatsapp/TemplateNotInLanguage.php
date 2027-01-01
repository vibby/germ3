<?php

namespace App\Whatsapp;

/**
 * Meta has no approved version of the template in this language (not submitted, under review,
 * paused or disabled): the message can go in another language.
 */
final class TemplateNotInLanguage extends SendRefused
{
    /** Template missing in the translation, paused, disabled. */
    public const CODES = [132001, 132015, 132016];
}
