<?php

namespace App\Controller;

use App\Entity\MessageRecu;
use App\Entity\Trimestre;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Telephone;
use App\Repository\MessageRecuRepository;
use App\Repository\PersonneRepository;
use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ExpediteursInconnus;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WhatsappController extends AbstractController
{
    private const MESSAGES_MAX = 100;

    public function __construct(private readonly ReglagesWhatsapp $reglages)
    {
    }

    /** Aperçu des rappels d'un samedi, puis envoi à ceux qu'on a cochés. */
    #[Route('/rappels/{id}/{date}', name: 'rappels', requirements: ['id' => '\d+', 'date' => '\d{4}-\d{2}-\d{2}'], methods: ['GET', 'POST'])]
    public function rappels(Trimestre $trimestre, string $date, Request $request, Rappels $rappels, ClockInterface $horloge): Response
    {
        if (!\in_array($date, $trimestre->getSamedis(), true)) {
            throw $this->createNotFoundException();
        }
        $passe = $date < $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rappels', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ($passe || !$this->reglages->estConfigure()) {
                $this->addFlash('erreur', $passe ? 'Ce samedi est passé.' : 'WhatsApp n’est pas configuré.');

                return $this->redirectToRoute('rappels', ['id' => $trimestre->getId(), 'date' => $date]);
            }
            $derniers = $request->request->all('derniers');
            $choisis = [];
            foreach ($request->request->all('personnes') as $id) {
                $choisis[(int) $id] = (int) ($derniers[$id] ?? 0);
            }
            $resultat = $rappels->envoyer($trimestre, $date, $choisis);
            foreach ($resultat['erreurs'] as $erreur) {
                $this->addFlash('erreur', $erreur);
            }
            if ($resultat['envoyes'] > 0) {
                $this->addFlash('succes', sprintf('%d rappel(s) envoyé(s).', $resultat['envoyes']));
            } elseif ([] === $resultat['erreurs']) {
                $this->addFlash('erreur', 'Aucun rappel envoyé : personne n’est coché, ou ces rappels viennent déjà de partir.');
            }

            return $this->redirectToRoute('rappels', ['id' => $trimestre->getId(), 'date' => $date]);
        }

        return $this->render('rappels/apercu.html.twig', [
            'trimestre' => $trimestre,
            'date' => Synchroniseur::dateLisible($date),
            'rappels' => $rappels->preparer($trimestre, $date),
            'configure' => $this->reglages->estConfigure(),
            'passe' => $passe,
        ]);
    }

    /** Les derniers messages reçus. */
    #[Route('/messages', name: 'messages', methods: ['GET'])]
    public function messages(MessageRecuRepository $recus, ExpediteursInconnus $inconnus, PersonneRepository $personnes): Response
    {
        $messages = $recus->findBy([], ['envoyeLe' => 'DESC', 'id' => 'DESC'], self::MESSAGES_MAX);

        return $this->render('messages/liste.html.twig', [
            'messages' => $messages,
            'inconnus' => $inconnus->parmi($messages),
            'personnes' => $personnes->findBy([], ['nom' => 'ASC']),
            'max' => self::MESSAGES_MAX,
            'whatsapp' => $this->reglages,
        ]);
    }

    /** Qui a écrit ce message ? Une nouvelle personne, ou quelqu'un de déjà connu. */
    #[Route('/messages/{id}/identifier', name: 'message_identifier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function identifier(MessageRecu $message, Request $request, ExpediteursInconnus $inconnus, PersonneRepository $personnes): Response
    {
        if (!$this->isCsrfTokenValid('message_identifier', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            if ('creer' === $request->request->get('action')) {
                $personne = $inconnus->creer($message, trim((string) $request->request->get('nom')), $request->request->getBoolean('accord_whatsapp'));
                $this->addFlash('succes', sprintf('%s est maintenant dans la liste des personnes. Complétez ses rôles et son lieu dans sa fiche.', $personne->getNom()));
            } else {
                $personne = $personnes->find($request->request->getInt('personne')) ?? throw new \DomainException('Choisissez la personne à associer.');
                $ancien = $inconnus->associer($message, $personne);
                $this->addFlash('succes', sprintf('Cet expéditeur est maintenant reconnu comme %s.', $personne->getNom())
                    .(null === $ancien ? '' : sprintf(' Son numéro remplace le %s dans sa fiche.', $ancien)));
            }
        } catch (\DomainException $e) {
            $this->addFlash('erreur', $e->getMessage());
        }

        return $this->redirectToRoute('messages');
    }

    #[Route('/parametres/whatsapp/reponse-automatique', name: 'parametres_whatsapp_reponse_automatique', methods: ['POST'])]
    public function reponseAutomatique(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_reponse_automatique', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $active = $request->request->getBoolean('active');
        $this->reglages->enregistrerReponseAutomatique($active);
        $this->addFlash('succes', $active ? 'Réponse automatique activée : chaque message reçu aura la réponse « Oui ».' : 'Réponse automatique désactivée.');

        return $this->redirectToRoute('parametres');
    }

    #[Route('/parametres/whatsapp/reception', name: 'parametres_whatsapp_reception', methods: ['POST'])]
    public function reception(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_reception', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $secret = trim((string) $request->request->get('secret'));
        if ('' === $secret ? '' === $this->reglages->secretApplication() : !preg_match('/^[0-9a-f]{32}$/i', $secret)) {
            $this->addFlash('erreur', 'La clé secrète de l’application Meta compte 32 caractères, chiffres et lettres de a à f.');
        } else {
            $this->reglages->enregistrerReception($secret);
            $this->addFlash('succes', 'Réception enregistrée. Recopiez l’adresse et le jeton de vérification chez Meta.');
        }

        return $this->redirectToRoute('parametres');
    }

    #[Route('/parametres/whatsapp', name: 'parametres_whatsapp', methods: ['POST'])]
    public function enregistrer(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = trim((string) $request->request->get('id_numero'));
        $jeton = trim((string) $request->request->get('jeton'));
        $compte = trim((string) $request->request->get('id_compte'));
        $erreur = match (true) {
            !preg_match('/^\d{5,30}$/', $id) => 'L’identifiant du numéro ne contient que des chiffres. Ce n’est pas le numéro de téléphone.',
            !preg_match('/^(\d{5,30})?$/', $compte) => 'L’identifiant du compte WhatsApp ne contient que des chiffres.',
            '' === $jeton && '' === $this->reglages->jeton() => 'Indiquez le jeton d’accès.',
            default => null,
        };
        if (null === $erreur) {
            $this->reglages->enregistrer($id, $jeton, $this->reglages->modele(), $compte);
        }
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? 'Réglages WhatsApp enregistrés. Envoyez-vous un message d’essai.');

        return $this->redirectToRoute('parametres');
    }

    /** Demande à Meta l'état du numéro d'envoi et de son nom affiché. */
    #[Route('/parametres/whatsapp/numero', name: 'parametres_whatsapp_numero', methods: ['POST'])]
    public function verifierLeNumero(Request $request, ClientWhatsapp $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_numero', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->reglages->estConfigure()) {
            $this->addFlash('erreur', 'Renseignez d’abord l’accès à l’API WhatsApp.');
        } else {
            try {
                $numero = $client->lireNumero();
                $this->addFlash($numero->peutEnvoyer() ? 'succes' : 'erreur', $numero->resume());
            } catch (EnvoiRefuse $e) {
                $this->addFlash('erreur', $e->getMessage());
            }
        }

        return $this->redirect($this->generateUrl('parametres').'#whatsapp');
    }

    #[Route('/parametres/whatsapp/nom', name: 'parametres_whatsapp_nom', methods: ['POST'])]
    public function nomDuModele(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_nom', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $modele = trim((string) $request->request->get('modele'));
        if (preg_match('/^[a-z0-9_]{1,512}$/', $modele)) {
            $this->reglages->enregistrer($this->reglages->idNumero(), '', $modele, $this->reglages->idCompte());
            $this->addFlash('succes', 'Modèle du rappel enregistré.');
        } else {
            $this->addFlash('erreur', 'Le nom du modèle s’écrit en minuscules, chiffres et tirets bas.');
        }

        return $this->redirectToRoute('parametres');
    }

    #[Route('/parametres/whatsapp/essai', name: 'parametres_whatsapp_essai', methods: ['POST'])]
    public function essai(Request $request, ClientWhatsapp $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_essai', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $numero = Telephone::normaliser((string) $request->request->get('numero'));
        try {
            if (null === $numero) {
                throw new EnvoiRefuse('Ce numéro de téléphone n’est pas valable.');
            }
            if (ReglagesWhatsapp::MODELE_DE_META === $this->reglages->modele()) {
                $client->envoyerModele($numero, ReglagesWhatsapp::MODELE_DE_META, 'en_US', []);
            } else {
                $client->envoyerModele($numero, $this->reglages->modele(), ReglagesWhatsapp::LANGUE, ['Camille', 'samedi 1 janv.', 'sonorisation (essai)']);
            }
            $this->addFlash('succes', 'Message d’essai accepté par WhatsApp. Il doit arriver dans quelques secondes.');
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', $e->getMessage());
        }

        return $this->redirectToRoute('parametres');
    }
}
