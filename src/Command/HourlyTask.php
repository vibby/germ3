<?php

namespace App\Command;

use App\Settings\Settings;
use Symfony\Component\Clock\ClockInterface;

/** Result of the hourly task's last run, shown in Settings. The stored JSON keeps its French keys (le, erreurs). */
final class HourlyTask
{
    private const SETTING = 'tache_horaire';

    public function __construct(
        private readonly Settings $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param list<string> $errors */
    public function record(array $errors): void
    {
        $this->settings->write(self::SETTING, json_encode([
            'le' => $this->clock->now()->format(\DATE_ATOM),
            'erreurs' => $errors,
        ], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    /** @return array{on: \DateTimeImmutable, errors: list<string>, late: bool}|null */
    public function lastRun(): ?array
    {
        $data = json_decode((string) $this->settings->read(self::SETTING), true);
        if (!\is_array($data) || !isset($data['le'])) {
            return null;
        }
        $the = new \DateTimeImmutable($data['le']);

        return [
            'on' => $the,
            'errors' => array_values(array_map('strval', $data['erreurs'] ?? [])),
            // Run every hour: three hours without a run, it has probably stopped.
            'late' => $the < $this->clock->now()->modify('-3 hours'),
        ];
    }
}
