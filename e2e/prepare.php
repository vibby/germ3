<?php

/*
 * Data for the end-to-end tests: a germ_e2e database started from scratch, with invented people, a quarter,
 * the privacy policy's contact details, and Camille's personal links.
 * Writes these links' tokens as JSON on standard output.
 *   DATABASE_URL=… php e2e/prepare.php
 */

use App\Privacy\ContactDetails;
use App\Entity\Assignment;
use App\Entity\AvailabilityLink;
use App\Entity\PersonalLink;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Status;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\StartingDuties;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

$noyau = new App\Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$noyau->boot();
$conteneur = $noyau->getContainer();
$em = $conteneur->get('doctrine')->getManager();

$tool = new SchemaTool($em);
$metadata = $em->getMetadataFactory()->getAllMetadata();
$tool->dropSchema($metadata);
$tool->createSchema($metadata);
array_map($em->persist(...), StartingDuties::all());
$em->flush();

$duties = [];
foreach ($em->getRepository(\App\Entity\Duty::class)->findAll() as $duty) {
    $duties[$duty->getKey()] = $duty;
}
$gens = [];
foreach (['CAMILLE', 'NOAH', 'LÉA'] as $name) {
    $person = new \App\Entity\Person($name);
    $person->setRoles([$duties['sonorisation']->getRole(), $duties['diaporama']->getRole()]);
    $em->persist($person);
    $gens[$name] = $person;
}
$gens['CAMILLE']->setEmail('camille@example.org');
$gens['CAMILLE']->chooseChannel('email');

// The quarter after today's: its Saturdays are ahead.
$today = new DateTimeImmutable('today');
$number = intdiv((int) $today->format('n') - 1, 3) + 1;
$period = 4 === $number ? new QuarterPeriod((int) $today->format('Y') + 1, 1) : new QuarterPeriod((int) $today->format('Y'), $number + 1);
$quarter = new \App\Entity\Quarter($period->label(), 'e2e-e2e-e2e-e2e-e2e');
$quarter->setSaturdays($period->saturdays());
$em->persist($quarter);
[$first, $deuxieme] = $period->saturdays();
foreach ([[$first, 'sonorisation', Status::Confirmed], [$deuxieme, 'diaporama', Status::Planned]] as [$saturday, $key, $status]) {
    $assignment = new \App\Entity\Assignment($quarter, new DateTimeImmutable($saturday), $duties[$key], 0);
    $assignment->assign($gens['CAMILLE'], 'CAMILLE', \App\Entity\Assignment::BY_SHEET, $status);
    $em->persist($assignment);
}
$em->flush();

$settings = new App\Settings\Settings($em, $conteneur->getParameter('kernel.secret'));
(new ContactDetails($settings))->save('Association Exemple', 'contact@example.org', '1 rue de l’Exemple, 44000 Nantes');
(new ContactDetails($settings))->saveLegalNotice('Dominique Exemple', 'Hébergeur Exemple', '2 rue de l’Hébergeur, 75000 Paris', '01 00 00 00 00');
// WhatsApp configured with fake credentials, so that the choice is offered: nothing is sent by these pages.
(new App\Whatsapp\WhatsappSettings($settings))->save('numero-e2e', 'jeton-e2e-factice', 'rappel_planning');

$token = static fn (): string => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$tokens = ['signup' => $gens['CAMILLE']->inviteToChoose(new DateTimeImmutable())];
$tokens['availability'] = $token();
$em->persist(new \App\Entity\AvailabilityLink($gens['CAMILLE'], $period->code(), hash('sha256', $tokens['availability']), new DateTimeImmutable(), new DateTimeImmutable('+60 days')));
// A super admin for the pages behind the login, with a password drawn for this run only.
$tokens['password'] = $token();
$admin = new \App\Entity\Person('DOMINIQUE');
$admin->identify('Dominique', 'Exemple');
$admin->setEmail('admin-e2e@example.org');
$admin->setAdmin(true);
$admin->setPassword((new Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory([\App\Security\AdminUser::class => ['algorithm' => 'auto']]))->getPasswordHasher(\App\Security\AdminUser::class)->hash($tokens['password']));
$em->persist($admin);
$tokens['services'] = $token();
$em->persist(new \App\Entity\PersonalLink($gens['CAMILLE'], hash('sha256', $tokens['services']), new DateTimeImmutable(), new DateTimeImmutable('+30 days')));
$em->flush();

// The rate limits (sign-ups per hour…) start again from zero.
$console = new Symfony\Bundle\FrameworkBundle\Console\Application($noyau);
$console->setAutoExit(false);
$console->run(new Symfony\Component\Console\Input\ArrayInput(['command' => 'cache:pool:clear', 'pools' => ['cache.rate_limiter']]), new Symfony\Component\Console\Output\NullOutput());

echo json_encode($tokens), "\n";
