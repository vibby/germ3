<?php

namespace App\Planning\Insight;

use App\Settings\Settings;

/**
 * The link to the schedule in read-only mode, to share with the group: first names only, no search
 * engine. Off until a super admin creates it; only its fingerprint is kept, a new one replaces it.
 */
final class PublicSchedule
{
    private const SETTING = 'planning_public';

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return string the token, shown once */
    public function create(): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $this->settings->write(self::SETTING, hash('sha256', $token));

        return $token;
    }

    public function revoke(): void
    {
        $this->settings->write(self::SETTING, '');
    }

    public function exists(): bool
    {
        return '' !== (string) $this->settings->read(self::SETTING);
    }

    public function opens(string $token): bool
    {
        $fingerprint = (string) $this->settings->read(self::SETTING);

        return '' !== $fingerprint && hash_equals($fingerprint, hash('sha256', $token));
    }
}
