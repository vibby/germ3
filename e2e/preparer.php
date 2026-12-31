<?php

/*
 * Données des tests de bout en bout : une base germ_e2e repartie de zéro, avec des personnes inventées, un
 * trimestre, les coordonnées de la politique de confidentialité, et les liens personnels de Camille.
 * Écrit les jetons de ces liens en JSON sur la sortie standard.
 *   DATABASE_URL=… php e2e/preparer.php
 */

use App\Confidentialite\Coordonnees;
use App\Entity\Assignment;
use App\Entity\AvailabilityLink;
use App\Entity\PersonalLink;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Statut;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Tests\Support\PostesDeDepart;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$noyau = new App\Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$noyau->boot();
$conteneur = $noyau->getContainer();
$em = $conteneur->get('doctrine')->getManager();

$outil = new SchemaTool($em);
$metadonnees = $em->getMetadataFactory()->getAllMetadata();
$outil->dropSchema($metadonnees);
$outil->createSchema($metadonnees);
array_map($em->persist(...), PostesDeDepart::tous());
$em->flush();

$postes = [];
foreach ($em->getRepository(\App\Entity\Duty::class)->findAll() as $poste) {
    $postes[$poste->getKey()] = $poste;
}
$gens = [];
foreach (['CAMILLE', 'NOAH', 'LÉA'] as $nom) {
    $personne = new \App\Entity\Person($nom);
    $personne->setRoles([$postes['sonorisation']->getRole(), $postes['diaporama']->getRole()]);
    $em->persist($personne);
    $gens[$nom] = $personne;
}
$gens['CAMILLE']->setEmail('camille@example.org');
$gens['CAMILLE']->chooseChannel('email');

// Le trimestre qui suit celui d'aujourd'hui : ses samedis sont à venir.
$aujourdhui = new DateTimeImmutable('today');
$numero = intdiv((int) $aujourdhui->format('n') - 1, 3) + 1;
$periode = 4 === $numero ? new PeriodeTrimestre((int) $aujourdhui->format('Y') + 1, 1) : new PeriodeTrimestre((int) $aujourdhui->format('Y'), $numero + 1);
$trimestre = new \App\Entity\Quarter($periode->libelle(), 'e2e-e2e-e2e-e2e-e2e');
$trimestre->setSaturdays($periode->samedis());
$em->persist($trimestre);
[$premier, $deuxieme] = $periode->samedis();
foreach ([[$premier, 'sonorisation', Statut::Confirme], [$deuxieme, 'diaporama', Statut::Planifie]] as [$samedi, $cle, $statut]) {
    $affectation = new \App\Entity\Assignment($trimestre, new DateTimeImmutable($samedi), $postes[$cle], 0);
    $affectation->assign($gens['CAMILLE'], 'CAMILLE', \App\Entity\Assignment::BY_SHEET, $statut);
    $em->persist($affectation);
}
$em->flush();

$reglages = new App\Reglages\Reglages($em, $conteneur->getParameter('kernel.secret'));
(new Coordonnees($reglages))->enregistrer('Association Exemple', 'contact@example.org', '1 rue de l’Exemple, 44000 Nantes');
(new Coordonnees($reglages))->enregistrerMentions('Dominique Exemple', 'Hébergeur Exemple', '2 rue de l’Hébergeur, 75000 Paris', '01 00 00 00 00');
// WhatsApp configuré avec de faux identifiants, pour que le choix soit proposé : rien n'est envoyé par ces pages.
(new App\Whatsapp\ReglagesWhatsapp($reglages))->enregistrer('numero-e2e', 'jeton-e2e-factice', 'rappel_planning');

$jeton = static fn (): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$jetons = ['inscription' => $gens['CAMILLE']->inviteToChoose(new DateTimeImmutable())];
$jetons['disponibilites'] = $jeton();
$em->persist(new \App\Entity\AvailabilityLink($gens['CAMILLE'], $periode->code(), hash('sha256', $jetons['disponibilites']), new DateTimeImmutable(), new DateTimeImmutable('+60 days')));
$jetons['services'] = $jeton();
$em->persist(new \App\Entity\PersonalLink($gens['CAMILLE'], hash('sha256', $jetons['services']), new DateTimeImmutable(), new DateTimeImmutable('+30 days')));
$em->flush();

// Les limites de débit (inscriptions par heure…) repartent de zéro.
$console = new Symfony\Bundle\FrameworkBundle\Console\Application($noyau);
$console->setAutoExit(false);
$console->run(new Symfony\Component\Console\Input\ArrayInput(['command' => 'cache:pool:clear', 'pools' => ['cache.rate_limiter']]), new Symfony\Component\Console\Output\NullOutput());

echo json_encode($jetons), "\n";
