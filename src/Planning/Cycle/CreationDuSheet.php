<?php

namespace App\Planning\Cycle;

use App\Entity\Alerte;
use App\Entity\Trimestre;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Repository\PersonneRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * J-90 : le Google Sheet du trimestre, copié du précédent s'il est relié, sinon
 * vierge. Les responsables sont prévenus, dans germ et par e-mail : le fichier
 * est dans le Drive du compte Google de germ, à ranger et à partager.
 */
final class CreationDuSheet implements EtapeDuCycle
{
    public function __construct(
        private readonly GenerateurTrimestre $generateur,
        private readonly PersonneRepository $personnes,
        private readonly EntityManagerInterface $em,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function code(): string
    {
        return 'sheet';
    }

    public function executer(PeriodeTrimestre $periode): string
    {
        if (null !== $existant = $this->generateur->trimestreDe($periode)) {
            return sprintf('le Google Sheet « %s » était déjà relié.', $existant->getLibelle());
        }
        $precedent = $this->generateur->trimestreDe($periode->precedent());
        if (null !== $precedent && $this->generateur->periodeSuivante($precedent)?->code() === $periode->code()) {
            $nouveau = $this->generateur->generer($precedent);
            $resume = sprintf('Google Sheet « %s » créé à partir de « %s ».', $nouveau->getLibelle(), $precedent->getLibelle());
        } else {
            $nouveau = $this->generateur->genererVierge($periode);
            $resume = sprintf('Google Sheet vierge « %s » créé.', $nouveau->getLibelle());
        }

        return $resume.$this->prevenir($nouveau);
    }

    private function prevenir(Trimestre $nouveau): string
    {
        $texte = sprintf('germ a créé le Google Sheet « %s » : rangez-le dans le bon dossier du Drive et partagez-le avec les responsables. %s', $nouveau->getLibelle(), $nouveau->getAdresse());
        $this->em->persist(new Alerte($nouveau, $texte));
        $this->em->flush();

        $prevenus = 0;
        foreach ($this->personnes->findBy(['admin' => true]) as $admin) {
            if (null === $admin->getEmail()) {
                continue;
            }
            try {
                $this->mailer->send((new Email())
                    ->to($admin->getEmail())
                    ->subject(sprintf('germ : le planning %s est créé', mb_strtolower($nouveau->getLibelle())))
                    ->text(sprintf("Bonjour %s,\n\n%s\n\n%s\n\n— germ", mb_convert_case($admin->getNom(), \MB_CASE_TITLE), $texte, 'Vous pourrez ensuite y inscrire les responsables ; chaque personne au planning recevra le lien de leurs disponibilités un mois avant le trimestre.')));
                ++$prevenus;
            } catch (\Throwable $e) {
                // Le Sheet est créé : un e-mail refusé ne doit pas faire refaire l'étape.
                $this->logger->warning('E-mail du nouveau Google Sheet non envoyé : {erreur}', ['erreur' => $e->getMessage()]);
            }
        }

        return sprintf(' %d responsable(s) prévenu(s) par e-mail.', $prevenus);
    }
}
