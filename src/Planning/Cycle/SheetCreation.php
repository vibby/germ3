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
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function code(): string
    {
        return 'sheet';
    }

    public function run(QuarterPeriod $period): string
    {
        if (null !== $existingOne = $this->generator->quarterOf($period)) {
            return sprintf('le Google Sheet « %s » était déjà relié.', $existingOne->getLabel());
        }
        $previous = $this->generator->quarterOf($period->previous());
        if (null !== $previous && $this->generator->nextPeriod($previous)?->code() === $period->code()) {
            $new = $this->generator->generate($previous);
            $summary = sprintf('Google Sheet « %s » créé à partir de « %s ».', $new->getLabel(), $previous->getLabel());
        } else {
            $new = $this->generator->generateBlank($period);
            $summary = sprintf('Google Sheet vierge « %s » créé.', $new->getLabel());
        }

        return $summary.$this->notify($new);
    }

    private function notify(\App\Entity\Quarter $new): string
    {
        $text = sprintf('germ a créé le Google Sheet « %s » : rangez-le dans le bon dossier du Drive et partagez-le avec les responsables. %s', $new->getLabel(), $new->getUrl());
        $this->em->persist(new \App\Entity\Alert($new, $text));
        $this->em->flush();

        $notified = 0;
        foreach ($this->people->findBy(['admin' => true]) as $admin) {
            if (null === $admin->getEmail()) {
                continue;
            }
            try {
                $this->mailer->send((new Email())
                    ->to($admin->getEmail())
                    ->subject(sprintf('germ : le planning %s est créé', mb_strtolower($new->getLabel())))
                    ->text(sprintf("Bonjour %s,\n\n%s\n\n%s\n\n— germ", $admin->getFirstName(), $text, 'Vous pourrez ensuite y inscrire les responsables ; chaque personne au planning recevra le lien de leurs disponibilités un mois avant le trimestre.')));
                ++$notified;
            } catch (\Throwable $e) {
                // The Sheet is created: a refused e-mail must not make the step run again.
                $this->logger->warning('E-mail du nouveau Google Sheet non envoyé : {erreur}', ['error' => $e->getMessage()]);
            }
        }

        return sprintf(' %d responsable(s) prévenu(s) par e-mail.', $notified);
    }
}
