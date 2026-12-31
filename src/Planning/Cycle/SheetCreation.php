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
 * J-90 : le Google Sheet du trimestre, copié du précédent s'il est relié, sinon
 * vierge. Les responsables sont prévenus, dans germ et par e-mail : le fichier
 * est dans le Drive du compte Google de germ, à ranger et à partager.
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

    public function run(QuarterPeriod $periode): string
    {
        if (null !== $existant = $this->generator->quarterOf($periode)) {
            return sprintf('le Google Sheet « %s » était déjà relié.', $existant->getLabel());
        }
        $precedent = $this->generator->quarterOf($periode->previous());
        if (null !== $precedent && $this->generator->nextPeriod($precedent)?->code() === $periode->code()) {
            $nouveau = $this->generator->generate($precedent);
            $resume = sprintf('Google Sheet « %s » créé à partir de « %s ».', $nouveau->getLabel(), $precedent->getLabel());
        } else {
            $nouveau = $this->generator->generateBlank($periode);
            $resume = sprintf('Google Sheet vierge « %s » créé.', $nouveau->getLabel());
        }

        return $resume.$this->notify($nouveau);
    }

    private function notify(\App\Entity\Quarter $nouveau): string
    {
        $texte = sprintf('germ a créé le Google Sheet « %s » : rangez-le dans le bon dossier du Drive et partagez-le avec les responsables. %s', $nouveau->getLabel(), $nouveau->getUrl());
        $this->em->persist(new \App\Entity\Alert($nouveau, $texte));
        $this->em->flush();

        $prevenus = 0;
        foreach ($this->people->findBy(['admin' => true]) as $admin) {
            if (null === $admin->getEmail()) {
                continue;
            }
            try {
                $this->mailer->send((new Email())
                    ->to($admin->getEmail())
                    ->subject(sprintf('germ : le planning %s est créé', mb_strtolower($nouveau->getLabel())))
                    ->text(sprintf("Bonjour %s,\n\n%s\n\n%s\n\n— germ", $admin->getFirstName(), $texte, 'Vous pourrez ensuite y inscrire les responsables ; chaque personne au planning recevra le lien de leurs disponibilités un mois avant le trimestre.')));
                ++$prevenus;
            } catch (\Throwable $e) {
                // Le Sheet est créé : un e-mail refusé ne doit pas faire refaire l'étape.
                $this->logger->warning('E-mail du nouveau Google Sheet non envoyé : {erreur}', ['erreur' => $e->getMessage()]);
            }
        }

        return sprintf(' %d responsable(s) prévenu(s) par e-mail.', $prevenus);
    }
}
