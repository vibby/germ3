<?php

namespace App\Controller;

use App\Entity\SignupRequest;
use App\Language\Translatable;
use App\Messaging\SignupRequests;
use App\Repository\PersonRepository;
use App\Security\AdminUser;
use App\Whatsapp\SendRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** Les demandes d'inscription faites sur la page publique, validées ou refusées par un responsable. */
final class SignupRequestController extends AbstractController
{
    public function __construct(private readonly SignupRequests $signupRequests)
    {
    }

    #[Route(['fr' => '/personnes/demandes/{id}/valider', 'en' => '/en/people/requests/{id}/approve', 'de' => '/de/personen/anfragen/{id}/annehmen', 'es' => '/es/personas/solicitudes/{id}/aprobar', 'pt' => '/pt/pessoas/pedidos/{id}/aprovar'], name: 'signup_request_approve', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function approve(\App\Entity\SignupRequest $signupRequest, Request $request, \App\Repository\PersonRepository $people): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $recordId = (int) $request->request->get('personne');
        $record = 0 === $recordId ? null : $people->find($recordId);
        $user = $this->getUser();
        try {
            $person = $this->signupRequests->approve($signupRequest, $record, $user instanceof AdminUser ? mb_convert_case($user->getName(), \MB_CASE_TITLE) : 'Un responsable du planning');
            $this->addFlash('success', t('Request approved: %nom% has received the e-mail to choose how to receive the messages.', ['%nom%' => $person->getFullName()]));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', Translatable::of($e));
        } catch (SendRefused $e) {
            $this->addFlash('error', t('The record is saved, but the e-mail was not sent: %erreur% Resend the invitation from the record.', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('people', ['_fragment' => 'demandes']);
    }

    #[Route(['fr' => '/personnes/demandes/{id}/refuser', 'en' => '/en/people/requests/{id}/reject', 'de' => '/de/personen/anfragen/{id}/ablehnen', 'es' => '/es/personas/solicitudes/{id}/rechazar', 'pt' => '/pt/pessoas/pedidos/{id}/recusar'], name: 'signup_request_reject', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reject(\App\Entity\SignupRequest $signupRequest, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->signupRequests->reject($signupRequest);
        $this->addFlash('success', t('The request from %nom% is refused and deleted. No e-mail is sent.', ['%nom%' => $signupRequest->getName()]));

        return $this->redirectToRoute('people', ['_fragment' => 'demandes']);
    }
}
