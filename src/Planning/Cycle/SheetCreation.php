<?php

namespace App\Planning\Cycle;

use App\Entity\Alert;
use App\Entity\Quarter;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * D-90: the quarter's Google Sheet, copied from the previous one if it is
 * linked, otherwise blank. The coordinators are told, in germ and by e-mail:
 * the file is in the Drive of germ's Google account, to file and to share.
 */
final class SheetCreation implements CycleStep
{
    public function __construct(
        private readonly QuarterGenerator $generator,
        private readonly \App\Repository\PersonRepository $people,
        private readonly EntityManagerInterface $em,
        private readonly \App\Planning\Alerts $alerts,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function code(): string
    {
        return 'sheet';
    }

    public function run(QuarterPeriod $period): Summary
    {
        if (null !== $existingOne = $this->generator->quarterOf($period)) {
            return (new Summary())->with('The Google Sheet “%quarter%” was already linked.', ['%quarter%' => $existingOne->getLabel()]);
        }
        $previous = $this->generator->quarterOf($period->previous());
        if (null !== $previous && $this->generator->nextPeriod($previous)?->code() === $period->code()) {
            $new = $this->generator->generate($previous);
            $summary = (new Summary())->with('Google Sheet “%quarter%” created from “%previous%”.', ['%quarter%' => $new->getLabel(), '%previous%' => $previous->getLabel()]);
        } else {
            $new = $this->generator->generateBlank($period);
            $summary = (new Summary())->with('Blank Google Sheet “%quarter%” created.', ['%quarter%' => $new->getLabel()]);
        }

        return $summary->with('%count% coordinator(s) told by e-mail.', ['%count%' => (string) $this->notify($new)]);
    }

    /** @return int number of admins told by e-mail */
    private function notify(\App\Entity\Quarter $new): int
    {
        $key = 'germ created the Google Sheet “%quarter%”: put it in the right Drive folder and share it with the coordinators. %address%';
        $values = ['%quarter%' => $new->getLabel(), '%address%' => (string) $new->getUrl()];
        $this->alerts->add($new, $key, $values);
        $this->em->flush();

        $notified = 0;
        foreach ($this->people->findBy(['admin' => true]) as $admin) {
            if (null === $admin->getEmail()) {
                continue;
            }
            // In the admin's own language.
            $language = \App\Language\InLanguage::of($admin);
            $say = fn (string $text, array $v = []): string => $this->alerts->text($text, $v, $language);
            try {
                $this->mailer->send((new Email())
                    ->to($admin->getEmail())
                    ->subject($say('germ: the %quarter% schedule is created', ['%quarter%' => mb_strtolower($new->getLabel())]))
                    ->text(implode("\n\n", [
                        $say('Hello %first_name%,', ['%first_name%' => $admin->getFirstName()]),
                        $say($key, $values),
                        $say('You can then add the coordinators to it; each person on the schedule will receive the link to their availability one month before the quarter.'),
                        '— germ',
                    ])));
                ++$notified;
            } catch (\Throwable $e) {
                // The Sheet is created: a refused e-mail must not make the step run again.
                $this->logger->warning('New Google Sheet e-mail not sent: {error}', ['error' => $e->getMessage()]);
            }
        }

        return $notified;
    }
}
