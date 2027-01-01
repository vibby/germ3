<?php

namespace App\Planning\Sync;

use App\Planning\Grid\Text;
use App\Settings\Settings;

/**
 * The Sheet texts a coordinator said are not people ("Keep as text"): on the
 * following imports, they stay notes. One line per text in the setting,
 * editable in the settings.
 */
final class KnownNotes
{
    public const SETTING = 'planning.notes';

    /** @var ?array<string, string> key => text */
    private ?array $cache = null;

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_values($this->byKey());
    }

    public function contains(string $text): bool
    {
        return isset($this->byKey()[Text::key($text)]);
    }

    /** A cell that looks like a note, or that a coordinator has already kept as text. */
    public function isNote(string $text): bool
    {
        return Text::looksLikeNote($text) || $this->contains($text);
    }

    public function add(string $text): void
    {
        $list = $this->byKey();
        $list[Text::key($text)] = Text::note($text);
        $this->save($list);
    }

    /** @param list<string> $texts */
    public function replace(array $texts): void
    {
        $list = [];
        foreach ($texts as $text) {
            if ('' !== Text::note($text)) {
                $list[Text::key($text)] = Text::note($text);
            }
        }
        $this->save($list);
    }

    /** @return array<string, string> */
    private function byKey(): array
    {
        if (null === $this->cache) {
            $this->cache = [];
            foreach (explode("\n", (string) $this->settings->read(self::SETTING)) as $row) {
                if ('' !== Text::note($row)) {
                    $this->cache[Text::key($row)] = Text::note($row);
                }
            }
        }

        return $this->cache;
    }

    /** @param array<string, string> $list */
    private function save(array $list): void
    {
        natcasesort($list);
        $this->settings->write(self::SETTING, implode("\n", $list));
        $this->cache = $list;
    }
}
