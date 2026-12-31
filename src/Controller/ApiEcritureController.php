<?php

namespace App\Controller;

use App\Api\AuthentificationParJeton;
use App\Api\Conflit;
use App\Api\SaisieInvalide;
use App\Api\Sortie;
use App\Carte\Localisation;
use App\Entity\Assignment;
use App\Entity\Venue;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Role;
use App\Entity\Quarter;
use App\Personnes\NomDuPlanning;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Telephone;
use App\Repository\ReplacementRequestRepository;
use App\Repository\PersonRepository;
use App\Security\Perimetre;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API v1, écriture : il faut un jeton qui a le droit d'écriture. Chaque route
 * passe par le même code que les pages de germ : le Google Sheet est écrit de
 * la même façon, avec les mêmes garde-fous (une case modifiée dans le Sheet
 * entre-temps n'est pas écrasée : 409). Le corps des requêtes est du JSON.
 */
#[Route('/api/v1')]
final class ApiEcritureController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Perimetre $perimetre,
        private readonly Synchroniseur $synchroniseur,
        private readonly Reponses $reponses,
        private readonly Remplacements $remplacements,
        private readonly \App\Repository\ReplacementRequestRepository $demandes,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly NomDuPlanning $nomDuPlanning,
        private readonly Localisation $localisation,
    ) {
    }

    /**
     * Place une personne sur une place libre d'un poste, à une date :
     * {"date": "2027-01-09", "poste_id": 3, "personne_id": 12}. 201 avec
     * l'affectation ; 409 si plus aucune place n'est libre, si la personne y
     * est déjà, ou si la case a été modifiée dans le Sheet.
     */
    #[Route('/planning/places', name: 'api_placer', methods: ['POST'])]
    public function placer(Request $request): JsonResponse
    {
        $corps = $this->corps($request);
        $poste = $this->poste($corps);
        $personne = $this->personneDuCorps($corps, 'personne_id');
        $date = $this->date($corps, 'date');
        $samedi = $poste->saturdayOf($date);
        $trimestre = null;
        foreach ($this->em->getRepository(\App\Entity\Quarter::class)->findAll() as $t) {
            if (\in_array($samedi, $t->getSaturdays(), true)) {
                $trimestre = $t;
            }
        }
        // Le jour de l'événement du poste : son samedi est bien un samedi, d'un trimestre connu.
        if (null === $trimestre || '6' !== (new \DateTimeImmutable($samedi))->format('N')) {
            throw SaisieInvalide::champ('date', sprintf('Le poste « %s » n’a pas lieu le %s dans un trimestre de germ.', $poste->getLabel(), $date));
        }
        if (!$personne->canHold($poste)) {
            throw SaisieInvalide::champ('personne_id', sprintf('%s n’a pas le rôle « %s » dans ce lieu.', $personne->getFullName(), $poste->getLabel()));
        }
        $resultat = $this->synchroniseur->remplir($trimestre, [$date => [$poste->getId() => [$personne]]]);
        if (0 === $resultat['ecrites']) {
            throw new Conflit('Rien n’est écrit : plus de place libre, la personne y est déjà, ou la case a été modifiée dans le Google Sheet entre-temps.');
        }
        $affectation = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['quarter' => $trimestre, 'date' => new \DateTimeImmutable($date), 'duty' => $poste, 'person' => $personne], ['id' => 'DESC']);

        return new JsonResponse(['donnees' => Sortie::affectation($affectation)], Response::HTTP_CREATED);
    }

    /**
     * Remplace la personne d'une place par une autre : {"personne_id": 12}.
     * Le statut repart à « planifie », sauf {"statut": "confirme"}.
     */
    #[Route('/planning/affectations/{id}/personne', name: 'api_remplacer', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function remplacer(int $id, Request $request): JsonResponse
    {
        $place = $this->place($id);
        $corps = $this->corps($request);
        $personne = $this->personneDuCorps($corps, 'personne_id');
        $statut = $this->statutDuCorps($corps, Statut::Planifie);
        if (Statut::Refuse === $statut) {
            throw SaisieInvalide::champ('statut', 'Une personne qu’on place n’est pas désistée : « planifie » ou « confirme ».');
        }
        if (!$this->synchroniseur->remplacer($place, $personne, $statut)) {
            throw new Conflit('La case a été modifiée dans le Google Sheet entre-temps : rien n’est écrit, la modification du Sheet est gardée (une alerte le signale dans germ).');
        }

        return new JsonResponse(['donnees' => Sortie::affectation($place)]);
    }

    /**
     * Confirme ou désiste la personne d'une place : {"statut": "confirme"},
     * « refuse » ou « planifie ». Comme sa propre réponse : un désistement
     * libère la place, prévient les responsables (alerte) et propose la place
     * aux personnes disponibles par leur canal.
     */
    #[Route('/planning/affectations/{id}/statut', name: 'api_statut', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function statut(int $id, Request $request): JsonResponse
    {
        $place = $this->place($id);
        $statut = $this->statutDuCorps($this->corps($request));
        if (null === $statut) {
            throw SaisieInvalide::champ('statut', 'Indiquez « statut » : planifie, confirme ou refuse.');
        }
        if (null === $place->getPerson()) {
            throw new Conflit('Personne n’est placé ici : rien à confirmer ni à désister.');
        }
        if (Statut::Planifie === $statut) {
            $place->setStatus($statut);
        } else {
            $this->reponses->appliquer([$place], $statut);
        }
        $this->em->flush();

        return new JsonResponse(['donnees' => Sortie::affectation($place)]);
    }

    /**
     * Propose la place aux personnes disponibles (WhatsApp, e-mail, Telegram).
     * 202 avec le nombre de personnes jointes ; 409 si une demande est déjà en
     * cours, si la date est passée ou si personne n'est disponible.
     */
    #[Route('/planning/affectations/{id}/remplacement', name: 'api_demander_remplacement', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function demanderUnRemplacement(int $id, Request $request): JsonResponse
    {
        $this->exigerLEcriture($request);
        $place = $this->place($id);
        if (null !== $this->demandes->enCoursPour($place)) {
            throw new Conflit('Une demande de remplacement est déjà en cours pour cette place.');
        }
        $joints = $this->remplacements->demander($place);
        if (0 === $joints) {
            throw new Conflit('Aucune demande envoyée : la date est passée, ou personne de disponible n’a pu être joint.');
        }

        return new JsonResponse(['donnees' => ['personnes_jointes' => $joints, 'affectation' => Sortie::affectation($place)]], Response::HTTP_ACCEPTED);
    }

    /**
     * Modifie une fiche (super admins) : seuls les champs envoyés changent.
     * prenom, nom_de_famille, telephone, accord_whatsapp, email, canal,
     * roles (identifiants), lieu_id (null : lieu par défaut), adresse
     * {rue, code_postal, commune}. Le groupe admin ne se change pas ici.
     */
    #[Route('/personnes/{id}', name: 'api_modifier_personne', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function modifierUnePersonne(int $id, Request $request): JsonResponse
    {
        $this->exigerLEcriture($request);
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
        $personne = $this->em->find(\App\Entity\Person::class, $id) ?? throw new NotFoundHttpException('Introuvable.');
        $corps = $this->corps($request);
        $connus = ['prenom', 'nom_de_famille', 'telephone', 'accord_whatsapp', 'email', 'canal', 'roles', 'lieu_id', 'adresse'];
        if ([] !== $inconnus = array_diff(array_keys($corps), $connus)) {
            throw new SaisieInvalide(array_fill_keys($inconnus, 'Champ inconnu ou non modifiable par l’API.'));
        }
        $erreurs = [];
        $texte = function (string $champ, int $max) use ($corps, &$erreurs): ?string {
            if (!\array_key_exists($champ, $corps)) {
                return null;
            }
            if (!\is_string($corps[$champ]) && null !== $corps[$champ]) {
                $erreurs[$champ] = 'Un texte est attendu.';

                return null;
            }
            $valeur = trim((string) preg_replace('/\s+/u', ' ', (string) $corps[$champ]));
            if (mb_strlen($valeur) > $max) {
                $erreurs[$champ] = sprintf('Au plus %d caractères.', $max);
            }

            return $valeur;
        };

        $prenom = $texte('prenom', 100) ?? $personne->getEnteredFirstName();
        $famille = $texte('nom_de_famille', 100) ?? $personne->getLastName();
        if (\array_key_exists('prenom', $corps) || \array_key_exists('nom_de_famille', $corps)) {
            if ('' === (string) $prenom) {
                $erreurs['prenom'] = 'Le prénom est obligatoire.';
            }
            if ('' === (string) $famille) {
                $erreurs['nom_de_famille'] = 'Le nom de famille est obligatoire.';
            }
        }
        $telephone = $personne->getPhone();
        if (null !== $saisi = $texte('telephone', 30)) {
            $telephone = '' === $saisi ? null : Telephone::normaliser($saisi);
            if ('' !== $saisi && null === $telephone) {
                $erreurs['telephone'] = 'This phone number is not valid.';
            }
        }
        $email = $personne->getEmail();
        if (null !== $saisi = $texte('email', 180)) {
            $email = '' === $saisi ? null : mb_strtolower($saisi);
            if (null !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                $erreurs['email'] = 'This e-mail address is not valid.';
            } elseif (null !== $email && null !== ($autre = $this->personnes->findOneBy(['email' => $email])) && $autre !== $personne) {
                $erreurs['email'] = sprintf('Cette adresse e-mail est déjà celle de %s.', $autre->getFullName());
            } elseif (null === $email && $personne->isAdmin()) {
                $erreurs['email'] = 'Un responsable garde son adresse e-mail : elle sert à se connecter.';
            }
        }
        $canal = $personne->getChannel();
        if (\array_key_exists('canal', $corps)) {
            $canal = (string) $corps['canal'];
            if (!isset(\App\Entity\Person::CHANNELS[$canal])) {
                $erreurs['canal'] = 'Canal inconnu : '.implode(', ', array_keys(\App\Entity\Person::CHANNELS)).'.';
            }
        }
        if (\App\Entity\Person::CHANNEL_EMAIL === $canal && null === $email) {
            $erreurs['canal'] = 'Une adresse e-mail est nécessaire pour recevoir les messages par e-mail.';
        }
        $accord = \array_key_exists('accord_whatsapp', $corps) ? $corps['accord_whatsapp'] : null;
        if (null !== $accord && !\is_bool($accord)) {
            $erreurs['accord_whatsapp'] = 'true ou false.';
        }
        $roles = null;
        if (\array_key_exists('roles', $corps)) {
            $ids = $corps['roles'];
            if (!\is_array($ids) || [] !== array_filter($ids, fn ($i) => !\is_int($i))) {
                $erreurs['roles'] = 'Une liste d’identifiants de rôles est attendue.';
            } else {
                $roles = [] === $ids ? [] : $this->em->getRepository(Role::class)->findBy(['id' => $ids]);
                if (\count($roles) !== \count(array_unique($ids))) {
                    $erreurs['roles'] = 'Un de ces rôles n’existe pas.';
                }
            }
        }
        $lieu = $personne->getVenue();
        if (\array_key_exists('lieu_id', $corps)) {
            $lieu = null === $corps['lieu_id'] ? null : (\is_int($corps['lieu_id']) ? $this->em->find(\App\Entity\Venue::class, $corps['lieu_id']) : null);
            if (null !== $corps['lieu_id'] && null === $lieu) {
                $erreurs['lieu_id'] = 'Ce lieu n’existe pas.';
            }
        }
        $adresse = null;
        if (\array_key_exists('adresse', $corps)) {
            $saisie = \is_array($corps['adresse']) ? $corps['adresse'] : null;
            if (null === $saisie || [] !== array_diff(array_keys($saisie), ['rue', 'code_postal', 'commune'])) {
                $erreurs['adresse'] = 'Un objet {rue, code_postal, commune} est attendu.';
            } else {
                $adresse = array_map(fn ($v) => trim((string) $v), $saisie + ['rue' => '', 'code_postal' => '', 'commune' => '']);
                $probleme = $this->localisation->completer($adresse);
                if (null !== $message = $probleme['message'] ?? Localisation::erreur($adresse)) {
                    $erreurs['adresse'] = $message;
                }
            }
        }
        $nom = $personne->getName();
        if ([] === $erreurs && null !== $prenom && null !== $famille && '' !== $prenom && '' !== $famille) {
            $nom = $this->nomDuPlanning->pour($prenom, $famille, $personne);
            if (null !== $refus = $this->personnes->refusDuNom($nom, $personne)) {
                $erreurs['prenom'] = $refus;
            }
        }
        if ([] !== $erreurs) {
            throw new SaisieInvalide($erreurs);
        }

        if ($nom !== $personne->getName()) {
            $personne->rename($nom);
        }
        if (null !== $prenom && null !== $famille && '' !== $prenom && '' !== $famille) {
            $personne->identify($prenom, $famille);
        }
        if ($telephone !== $personne->getPhone()) {
            // Un nouveau numéro demande un nouvel accord, sauf s'il est donné avec.
            $personne->setPhone($telephone);
            $personne->giveWhatsappConsent(true === $accord);
        } elseif (null !== $accord) {
            $personne->giveWhatsappConsent($accord);
        }
        $personne->setEmail($email);
        $personne->chooseChannel($canal);
        if (null !== $roles) {
            $personne->setRoles($roles);
        }
        $personne->setVenue(null === $lieu || $lieu->isDefault() ? null : $lieu);
        if (null !== $adresse) {
            $this->localisation->situer($personne, $adresse);
        }
        $this->em->flush();

        return new JsonResponse(['donnees' => Sortie::personne($personne, ['contact', 'adresse'])]);
    }

    private function exigerLEcriture(Request $request): void
    {
        if (true !== $request->attributes->get(AuthentificationParJeton::ECRITURE)) {
            throw new AccessDeniedHttpException('Ce jeton est en lecture seule : créez un jeton avec le droit d’écriture.');
        }
    }

    /** Le corps JSON, et le droit d'écriture (vérifié d'abord). @return array<string, mixed> */
    private function corps(Request $request): array
    {
        $this->exigerLEcriture($request);
        if ('' === $request->getContent()) {
            return [];
        }
        try {
            $corps = json_decode($request->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Le corps de la requête n’est pas du JSON valable.');
        }
        if (!\is_array($corps) || array_is_list($corps) && [] !== $corps) {
            throw new BadRequestHttpException('Le corps de la requête est un objet JSON.');
        }

        return $corps;
    }

    /** Une place du planning, dans le périmètre du jeton, qui n'est pas une note. */
    private function place(int $id): \App\Entity\Assignment
    {
        $place = $this->em->find(\App\Entity\Assignment::class, $id) ?? throw new NotFoundHttpException('Introuvable.');
        if (!$this->perimetre->couvre($place->getDuty())) {
            throw $this->createAccessDeniedException();
        }
        if ($place->isNote()) {
            throw new Conflit('Cette case contient une note du Google Sheet, pas une personne : corrigez-la dans le Sheet.');
        }

        return $place;
    }

    /** @param array<string, mixed> $corps */
    private function poste(array $corps): \App\Entity\Duty
    {
        if (!\is_int($corps['poste_id'] ?? null)) {
            throw SaisieInvalide::champ('poste_id', 'L’identifiant du poste (un nombre) est obligatoire.');
        }
        $poste = $this->em->find(\App\Entity\Duty::class, $corps['poste_id']) ?? throw SaisieInvalide::champ('poste_id', 'Ce poste n’existe pas.');
        if (!$this->perimetre->couvre($poste)) {
            throw $this->createAccessDeniedException();
        }

        return $poste;
    }

    /** @param array<string, mixed> $corps */
    private function personneDuCorps(array $corps, string $champ): \App\Entity\Person
    {
        if (!\is_int($corps[$champ] ?? null)) {
            throw SaisieInvalide::champ($champ, 'L’identifiant de la personne (un nombre) est obligatoire.');
        }

        return $this->em->find(\App\Entity\Person::class, $corps[$champ]) ?? throw SaisieInvalide::champ($champ, 'Cette personne n’existe pas.');
    }

    /** @param array<string, mixed> $corps */
    private function date(array $corps, string $champ): string
    {
        $valeur = $corps[$champ] ?? null;
        $date = \is_string($valeur) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur) : false;
        if (false === $date || $date->format('Y-m-d') !== $valeur) {
            throw SaisieInvalide::champ($champ, 'Une date AAAA-MM-JJ est attendue.');
        }

        return $valeur;
    }

    /** @param array<string, mixed> $corps */
    private function statutDuCorps(array $corps, ?Statut $parDefaut = null): ?Statut
    {
        if (!\array_key_exists('statut', $corps)) {
            return $parDefaut;
        }

        return Statut::tryFrom((string) $corps['statut']) ?? throw SaisieInvalide::champ('statut', 'planifie, confirme ou refuse.');
    }
}
