<?php

namespace App\Controller;

use App\Entity\Personne;
use App\Entity\Role;
use App\Planning\Grille\Texte;
use App\Planning\Synchronisation\NomsInconnus;
use App\Planning\Synchronisation\RolesManquants;
use App\Planning\Telephone;
use App\Repository\AffectationRepository;
use App\Repository\PersonneRepository;
use App\Repository\RoleRepository;
use App\Repository\TrimestreRepository;
use App\Security\Responsable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/personnes')]
final class PersonneController extends AbstractController
{
    public function __construct(
        private readonly PersonneRepository $personnes,
        private readonly RoleRepository $roles,
        private readonly AffectationRepository $affectations,
        private readonly EntityManagerInterface $em,
        private readonly PasswordHasherFactoryInterface $hachage,
    ) {
    }

    /** Longueur minimale d'un mot de passe. */
    public const MOT_DE_PASSE_MIN = 10;

    #[Route('', name: 'personnes', methods: ['GET'])]
    public function liste(\App\Security\Invitations $invitations): Response
    {
        return $this->render('personnes/liste.html.twig', [
            'personnes' => $this->personnes->findBy([], ['nom' => 'ASC']),
            'invitations' => $invitations->enAttente(),
        ]);
    }

    #[Route('/nouvelle', name: 'personne_nouvelle', methods: ['GET', 'POST'])]
    public function nouvelle(Request $request): Response
    {
        return $this->formulaire($request, null);
    }

    /** Depuis « À vérifier » : à qui correspond ce nom du Sheet ? */
    #[Route('/identifier', name: 'personne_identifier', methods: ['POST'])]
    public function identifier(Request $request, NomsInconnus $inconnus): Response
    {
        if (!$this->isCsrfTokenValid('personne_identifier', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $nom = (string) $request->request->get('nom');
        try {
            if ('creer' === $request->request->get('action')) {
                $this->addFlash('succes', sprintf('%s est maintenant dans la liste des personnes.', $inconnus->creer($nom)->getNom()));
            } else {
                $personne = $this->personnes->find($request->request->getInt('personne')) ?? throw new \DomainException('Choisissez la personne à associer.');
                $inconnus->associer($nom, $personne, $request->request->getBoolean('avec_roles'));
                $this->addFlash('succes', sprintf('« %s » est maintenant reconnu comme %s.', $nom, $personne->getNom()));
            }
        } catch (\DomainException $e) {
            $this->addFlash('erreur', $e->getMessage());
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $request->request->getInt('trimestre')]);
    }

    /** Depuis « À vérifier » : une personne placée sur un rôle qu'elle n'a pas. */
    #[Route('/{id}/role-manquant', name: 'personne_role_manquant', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function roleManquant(Personne $personne, Request $request, RolesManquants $manquants, TrimestreRepository $trimestres): Response
    {
        if (!$this->isCsrfTokenValid('role_manquant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $role = $this->roles->find($request->request->getInt('role')) ?? throw $this->createNotFoundException();
        $trimestre = $trimestres->find($request->request->getInt('trimestre')) ?? throw $this->createNotFoundException();
        if ('ajouter' === $request->request->get('action')) {
            $manquants->ajouterLeRole($personne, $role);
            $this->addFlash('succes', sprintf('%s a maintenant le rôle « %s ».', $personne->getNom(), $role->getLibelle()));
        } else {
            $manquants->accepter($personne, $role, $trimestre);
            $this->addFlash('succes', sprintf('%s reste au planning sans avoir le rôle « %s ».', $personne->getNom(), $role->getLibelle()));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    #[Route('/{id}', name: 'personne_modifier', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function modifier(Personne $personne, Request $request): Response
    {
        return $this->formulaire($request, $personne);
    }

    #[Route('/{id}/supprimer', name: 'personne_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(Personne $personne, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('personne_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->em->remove($personne);
        $this->em->flush();
        $this->addFlash('succes', sprintf('%s a été supprimé de la liste. Le Google Sheet n’a pas été touché.', $personne->getNom()));

        return $this->redirectToRoute('personnes');
    }

    private function formulaire(Request $request, ?Personne $personne): Response
    {
        $saisie = [
            'nom' => $personne?->getNom() ?? '',
            'alias' => implode(', ', $personne?->getAlias() ?? []),
            'telephone' => $personne?->getTelephoneLisible() ?? '',
            'accord_whatsapp' => null !== $personne?->getAccordWhatsappLe(),
            'roles' => array_map(fn (Role $r) => $r->getId(), $personne?->getRoles() ?? []),
            'admin' => $personne?->estAdmin() ?? false,
            'email' => $personne?->getEmail() ?? '',
        ];
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('personne', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $saisie = [
                'nom' => Texte::nom((string) $request->request->get('nom')),
                'alias' => trim((string) $request->request->get('alias')),
                'telephone' => trim((string) $request->request->get('telephone')),
                'accord_whatsapp' => $request->request->getBoolean('accord_whatsapp'),
                'roles' => array_map('intval', $request->request->all('roles')),
                'admin' => $request->request->getBoolean('admin'),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
            ];
            $motDePasse = (string) $request->request->get('mot_de_passe');
            $alias = array_values(array_filter(array_map([Texte::class, 'nom'], preg_split('/[,\n]/', $saisie['alias']) ?: [])));
            $telephone = Telephone::normaliser($saisie['telephone']);
            $erreur = $this->erreur($personne, $saisie['nom'], $alias);
            if (null === $erreur && '' !== $saisie['telephone'] && null === $telephone) {
                $erreur = 'Ce numéro de téléphone n’est pas valable. Exemples : 06 39 98 00 01, ou +44 7700 900123 pour l’étranger.';
            }
            $erreur ??= $this->erreurDeConnexion($personne, $saisie['admin'], $saisie['email'], $motDePasse);
            if (null === $erreur) {
                return $this->enregistrer($personne, $saisie['nom'], $alias, $saisie['roles'], $telephone, $saisie['accord_whatsapp'], $saisie['admin'], $saisie['email'], $motDePasse);
            }
        }

        return $this->render('personnes/formulaire.html.twig', [
            'personne' => $personne,
            'saisie' => $saisie,
            'erreur' => $erreur,
            'roles' => $this->roles->enOrdre(),
        ], new Response(status: null === $erreur ? 200 : 422));
    }

    /** @param list<string> $alias */
    private function erreur(?Personne $personne, string $nom, array $alias): ?string
    {
        foreach ([$nom, ...$alias] as $n) {
            if (null !== $refus = $this->personnes->refusDuNom($n, $personne)) {
                return $refus;
            }
        }

        return null;
    }

    /**
     * @param list<string> $alias
     * @param list<int>    $idRoles
     */
    private function erreurDeConnexion(?Personne $personne, bool $admin, string $email, string $motDePasse): ?string
    {
        if ('' !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'Cette adresse e-mail n’est pas valable.';
        }
        if ('' !== $email && null !== ($autre = $this->personnes->findOneBy(['email' => $email])) && $autre !== $personne) {
            return sprintf('Cette adresse e-mail est déjà celle de %s.', mb_convert_case($autre->getNom(), \MB_CASE_TITLE));
        }
        if (!$admin) {
            return null;
        }
        if ('' === $email) {
            return 'Un membre du groupe admin a besoin d’une adresse e-mail pour se connecter.';
        }
        if ('' === $motDePasse && !($personne?->aUnMotDePasse() ?? false)) {
            return 'Choisissez un mot de passe pour que cette personne puisse se connecter.';
        }
        if ('' !== $motDePasse && mb_strlen($motDePasse) < self::MOT_DE_PASSE_MIN) {
            return sprintf('Le mot de passe doit avoir au moins %d caractères.', self::MOT_DE_PASSE_MIN);
        }

        return null;
    }

    private function enregistrer(?Personne $personne, string $nom, array $alias, array $idRoles, ?string $telephone, bool $accordWhatsapp, bool $admin, string $email, string $motDePasse): Response
    {
        if (null === $personne) {
            $personne = new Personne($nom);
            $this->em->persist($personne);
        }
        $personne->setAlias($alias);
        $personne->renommer($nom);
        $personne->setTelephone($telephone);
        $personne->donnerAccordWhatsapp($accordWhatsapp);
        $personne->setRoles([] === $idRoles ? [] : $this->roles->findBy(['id' => $idRoles]));
        $personne->setEmail($email);
        $personne->setAdmin($admin);
        if ($admin && '' !== $motDePasse) {
            $personne->definirMotDePasse($this->hachage->getPasswordHasher(Responsable::class)->hash($motDePasse));
        }
        // Les noms du planning restés inconnus jusqu'ici.
        foreach ($this->affectations->findBy(['personne' => null]) as $affectation) {
            if ($personne->repondA($affectation->getNomDansLeSheet())) {
                $affectation->reconnaitre($personne);
            }
        }
        $this->em->flush();
        $this->addFlash('succes', sprintf('%s est enregistré.', $personne->getNom()));

        return $this->redirectToRoute('personnes');
    }
}
