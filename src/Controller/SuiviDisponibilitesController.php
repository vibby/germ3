<?php

namespace App\Controller;

use App\Entity\Person;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Entity\SentMessage;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function Symfony\Component\Translation\t;

/** Pour les responsables : qui a donné ses disponibilités, et combien de personnes sont libres chaque samedi. */
#[Route('/trimestres/{periode}/disponibilites', requirements: ['periode' => '\d{4}-T[1-4]'])]
final class SuiviDisponibilitesController extends AbstractController
{
    public function __construct(private readonly Disponibilites $disponibilites)
    {
    }

    #[Route('', name: 'suivi_disponibilites', methods: ['GET'])]
    public function suivi(string $periode, \App\Repository\PersonRepository $personnes, \App\Repository\SentMessageRepository $messages, Request $request): Response
    {
        $periode = self::periode($periode);
        $reponses = $this->disponibilites->reponsesDu($periode);
        $liste = $personnes->findBy([], ['name' => 'ASC']);
        // Le dernier envoi WhatsApp du lien, par personne.
        $envois = [];
        foreach ($messages->findBy(['subject' => \App\Entity\SentMessage::SUBJECT_AVAILABILITY, 'date' => $periode->debut()], ['id' => 'ASC']) as $message) {
            $envois[$message->getPerson()->getId()] = $message;
        }
        $samedis = [];
        foreach ($periode->samedis() as $samedi) {
            $libres = array_filter($liste, fn (\App\Entity\Person $p) => ($reponses[$p->getId()] ?? null)?->isAvailable($samedi) ?? true);
            $incertains = array_filter($libres, fn (\App\Entity\Person $p) => ($reponses[$p->getId()] ?? null)?->isUncertain($samedi) ?? false);
            $samedis[] = ['libelle' => Synchroniseur::dateLisible($samedi, $request->getLocale()), 'libres' => \count($libres) - \count($incertains), 'incertains' => \count($incertains)];
        }

        return $this->render('disponibilites/suivi.html.twig', [
            'periode' => $periode,
            'personnes' => array_map(fn (\App\Entity\Person $p) => [
                'personne' => $p,
                'reponse' => $reponses[$p->getId()] ?? null,
                'envoi' => $envois[$p->getId()] ?? null,
                'indisponible' => array_map(static fn (string $d) => Synchroniseur::dateLisible($d, $request->getLocale()), ($reponses[$p->getId()] ?? null)?->getUnavailable() ?? []),
                'incertain' => array_map(static fn (string $d) => Synchroniseur::dateLisible($d, $request->getLocale()), ($reponses[$p->getId()] ?? null)?->getUncertain() ?? []),
            ], $liste),
            'samedis' => $samedis,
            'total' => \count($liste),
            'repondu' => \count($reponses),
        ]);
    }

    #[Route('/{id}/lien', name: 'suivi_disponibilites_lien', methods: ['POST'])]
    public function creerLien(string $periode, \App\Entity\Person $personne, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('disponibilites', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $jeton = $this->disponibilites->creerLien($personne, self::periode($periode));
        $this->addFlash('succes', t('Personal link for %nom%, to send them (it won’t be shown again): %lien%', [
            '%nom%' => $personne->getFullName(),
            '%lien%' => $this->generateUrl('disponibilites', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL),
        ]));

        return $this->redirectToRoute('suivi_disponibilites', ['periode' => $periode]);
    }

    #[Route('/{id}/revoquer', name: 'suivi_disponibilites_revoquer', methods: ['POST'])]
    public function revoquer(string $periode, \App\Entity\Person $personne, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('disponibilites', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $n = $this->disponibilites->revoquer($personne, self::periode($periode));
        $this->addFlash('succes', t('%n% link(s) of %nom% revoked.', ['%n%' => $n, '%nom%' => $personne->getFullName()]));

        return $this->redirectToRoute('suivi_disponibilites', ['periode' => $periode]);
    }

    private static function periode(string $code): PeriodeTrimestre
    {
        [$annee, $numero] = explode('-T', $code);

        return new PeriodeTrimestre((int) $annee, (int) $numero);
    }
}
