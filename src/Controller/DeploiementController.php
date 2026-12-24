<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Passe les migrations après un déploiement, faute d'accès SSH sur OVH Perso.
 * Appelé par la CI juste après l'envoi FTP, avec le jeton DEPLOIEMENT_JETON.
 */
final class DeploiementController
{
    public function __construct(
        private readonly KernelInterface $kernel,
        #[Autowire('%env(DEPLOIEMENT_JETON)%')] private readonly string $jeton,
    ) {
    }

    #[Route('/_deploiement/migrations', name: 'deploiement_migrations', methods: ['POST'])]
    public function migrations(Request $request): Response
    {
        $recu = (string) $request->headers->get('X-Deploiement-Jeton');
        if (\strlen($this->jeton) < 32 || !hash_equals($this->jeton, $recu)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $sortie = new BufferedOutput();
        $code = $application->run(new ArrayInput([
            'command' => 'doctrine:migrations:migrate',
            '--no-interaction' => true,
            '--allow-no-migration' => true,
        ]), $sortie);

        return new Response($sortie->fetch(), 0 === $code ? 200 : 500, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
