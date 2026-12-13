<?php

declare(strict_types=1);

namespace Morfeditorial\MachinimaTelegramAdapter\Controller;

use Morfeditorial\MachinimaCoreBundle\Event\UserAuthenticatedEvent;
use Morfeditorial\MachinimaTelegramAdapter\Oidc\TelegramOidcProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TelegramOidcController extends AbstractController
{
    public function __construct(
        private TelegramOidcProvider $provider,
        private EventDispatcherInterface $eventDispatcher,
        private RequestStack $requestStack,
        private Security $security,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/oauth/login/telegram', name: 'telegram_oidc_login')]
    public function login(): RedirectResponse
    {
        $state = bin2hex(random_bytes(32));
        $codeVerifier = bin2hex(random_bytes(32));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $session = $this->requestStack->getSession();
        $session->set('telegram_oidc_state', $state);
        $session->set('telegram_oidc_code_verifier', $codeVerifier);

        return new RedirectResponse($this->provider->getAuthorizationUrl($state, $codeChallenge));
    }

    #[Route('/oauth/callback/telegram', name: 'telegram_oidc_callback')]
    public function callback(Request $request): Response
    {
        $code = $request->query->get('code');
        $state = $request->query->get('state');

        if (null === $code || null === $state) {
            $this->addFlash('error', $this->translator->trans('telegram_oidc.authorization_failed'));

            return $this->redirectToRoute('app_login');
        }

        $session = $this->requestStack->getSession();
        $expectedState = $session->get('telegram_oidc_state');
        $codeVerifier = $session->get('telegram_oidc_code_verifier');

        $session->remove('telegram_oidc_state');
        $session->remove('telegram_oidc_code_verifier');

        if ($state !== $expectedState) {
            $this->addFlash('error', $this->translator->trans('telegram_oidc.invalid_state'));

            return $this->redirectToRoute('app_login');
        }

        try {
            $idToken = $this->provider->exchangeCodeForToken($code, $codeVerifier);
            $assertion = $this->provider->validateAssertion($idToken);

            $event = new UserAuthenticatedEvent($assertion);
            $this->eventDispatcher->dispatch($event);

            $user = $event->getUser();
            if ($user) {
                $this->security->login($user, 'form_login', 'main');

                return $this->redirectToRoute('app_index');
            }

            $this->addFlash('error', $this->translator->trans('telegram_oidc.authentication_failed'));

            return $this->redirectToRoute('app_login');
        } catch (\Throwable $e) {
            $this->addFlash('error', $this->translator->trans('telegram_oidc.authentication_failed_reason', [
                '%error%' => $e->getMessage(),
            ]));

            return $this->redirectToRoute('app_login');
        }
    }
}
