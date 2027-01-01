<?php

namespace App\Messaging;

use App\Entity\ReviewLink;
use App\Entity\TranslationProposal;
use App\Messaging\Templates\Templates;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The review of a language's translations: what is shown side by side, the links given to people who
 * speak it, and the corrections they propose.
 */
final class TranslationReview
{
    /** A proposal longer than this is refused (Meta's limit is 1,024 characters). */
    public const MAX_LENGTH = 2000;

    public function __construct(
        private readonly Templates $templates,
        private readonly Outgoing $outgoing,
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Each message (its text can be corrected, its buttons are shown) then the short sentences.
     *
     * @return list<array{title: string, code: string, rows: list<array{part: string, fr: string, other: string, modified: bool, field: ?string}>}>
     */
    public function sections(string $language): array
    {
        $sections = [];
        foreach (Templates::CODES as $code) {
            $french = $this->templates->template($code);
            $other = $this->templates->template($code, $language);
            $rows = [['part' => 'Text', 'fr' => $this->templates->text($code), 'other' => $this->templates->text($code, $language), 'modified' => $this->templates->isModified($code, $language), 'field' => self::field(TranslationProposal::MESSAGE, $code)]];
            foreach ($french->buttons as $i => $button) {
                $rows[] = ['part' => 'Button', 'fr' => $button, 'other' => $other->buttons[$i] ?? '', 'modified' => false, 'field' => null];
            }
            if ($french->link) {
                $rows[] = ['part' => 'Link button', 'fr' => $french->linkButton, 'other' => $other->linkButton, 'modified' => false, 'field' => null];
            }
            $sections[] = ['title' => $french->title, 'code' => $code, 'rows' => $rows];
        }
        $sentences = [];
        foreach (Outgoing::SENTENCES as $key) {
            $sentences[] = ['part' => 'Sentence', 'fr' => $this->outgoing->text($key, 'fr'), 'other' => $this->outgoing->text($key, $language), 'modified' => $this->outgoing->isModified($key, $language), 'field' => self::field(TranslationProposal::SENTENCE, $key)];
        }
        $sections[] = ['title' => 'Short sentences sent to people', 'code' => 'sentences', 'rows' => $sentences];

        return $sections;
    }

    /** @return array{0: ReviewLink, 1: string} the link and its token, shown once */
    public function createLink(string $language, string $label): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $link = new ReviewLink($language, mb_substr(trim($label), 0, 100), $token, $this->clock->now());
        $this->em->persist($link);
        $this->em->flush();

        return [$link, $token];
    }

    public function link(string $token): ?ReviewLink
    {
        $link = $this->em->getRepository(ReviewLink::class)->findOneBy(['fingerprint' => ReviewLink::fingerprint($token)]);

        return null !== $link && $link->isValid($this->clock->now()) ? $link : null;
    }

    /** @return list<ReviewLink> the links still valid */
    public function links(): array
    {
        return array_values(array_filter(
            $this->em->getRepository(ReviewLink::class)->findBy([], ['id' => 'DESC']),
            fn (ReviewLink $l) => $l->isValid($this->clock->now()),
        ));
    }

    /**
     * Keeps a proposal for each text the person changed.
     *
     * @param array<string, string> $texts    by field (see field())
     * @param array<string, string> $comments by field
     *
     * @return int number of proposals
     */
    public function propose(ReviewLink $link, array $texts, array $comments): int
    {
        $count = 0;
        foreach ($this->sections($link->getLanguage()) as $section) {
            foreach ($section['rows'] as $row) {
                if (null === $row['field'] || !isset($texts[$row['field']])) {
                    continue;
                }
                $text = trim(str_replace("\r\n", "\n", $texts[$row['field']]));
                $comment = trim((string) ($comments[$row['field']] ?? ''));
                if ('' === $text || mb_strlen($text) > self::MAX_LENGTH || ($text === $row['other'] && '' === $comment)) {
                    continue;
                }
                [$kind, $target] = self::target($row['field']);
                $this->em->persist(new TranslationProposal($link, $kind, $target, $row['other'], $text, '' === $comment ? null : mb_substr($comment, 0, self::MAX_LENGTH), $this->clock->now()));
                ++$count;
            }
        }
        $this->em->flush();

        return $count;
    }

    /** @return list<TranslationProposal> waiting for a decision, in this language */
    public function pending(string $language): array
    {
        $all = $this->em->getRepository(TranslationProposal::class)->findBy(['decidedAt' => null], ['id' => 'ASC']);

        return array_values(array_filter($all, static fn (TranslationProposal $p) => $p->getLanguage() === $language));
    }

    /** What the proposal is about: a message's title or the sentence itself (a key). */
    public function subject(TranslationProposal $proposal): string
    {
        return TranslationProposal::MESSAGE === $proposal->getKind() ? $this->templates->template($proposal->getTarget())->title : 'Short sentences sent to people';
    }

    /** A sentence keeps its %values%: the same ones, each once. */
    public static function sentenceError(string $key, string $text): ?string
    {
        preg_match_all('/%\w+%/', $key, $expected);
        preg_match_all('/%\w+%/', $text, $found);
        $sort = static function (array $a): array {
            sort($a);

            return $a;
        };

        return $sort($expected[0]) === $sort($found[0]) ? null : 'Keep the same %…% values as the original sentence.';
    }

    /** The name of a row's field in the form: it must survive HTML and PHP's handling of names. */
    public static function field(string $kind, string $target): string
    {
        return TranslationProposal::MESSAGE === $kind ? 'm_'.$target : 's_'.sha1($target);
    }

    /** @return array{0: string, 1: string} kind and target of a field */
    private static function target(string $field): array
    {
        if (str_starts_with($field, 'm_')) {
            return [TranslationProposal::MESSAGE, substr($field, 2)];
        }
        foreach (Outgoing::SENTENCES as $key) {
            if ('s_'.sha1($key) === $field) {
                return [TranslationProposal::SENTENCE, $key];
            }
        }
        throw new \InvalidArgumentException('Unknown field.');
    }
}
