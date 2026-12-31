<?php

/**
 * @file pages/invitation/InvitationHandler.php
 *
 * Copyright (c) 2023 Simon Fraser University
 * Copyright (c) 2023 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class InvitationHandler
 *
 * @ingroup pages_invitation
 *
 * @brief Handles page requests for invitations op
 */

namespace PKP\pages\invitation;

use APP\core\Application;
use APP\core\Request;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\template\TemplateManager;
use Illuminate\Http\Response;
use PKP\invitation\core\enums\InvitationAction;
use PKP\invitation\core\exceptions\InvitedUserDisabledException;
use PKP\invitation\core\exceptions\SignedInAsDifferentUserException;
use PKP\invitation\core\Invitation;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class InvitationHandler extends Handler
{
    public $_isBackendPage = true;
    public const REPLY_PAGE = 'invitation';
    public const REPLY_OP_ACCEPT = 'accept';
    public const REPLY_OP_DECLINE = 'decline';

    /**
     * Accept invitation handler
     */
    public function accept(array $args, Request $request): void
    {
        $this->setupTemplate($request);
        $invitation = $this->getInvitationByKey($request);
        $invitationHandler = $invitation->getInvitationActionRedirectController();

        try {
            $invitationHandler->preRedirectActions(InvitationAction::ACCEPT);
            $invitationHandler->acceptHandle($request);
        } catch (SignedInAsDifferentUserException $e) {
            $this->displaySignedInAsDifferentUserPage($request);
        } catch (InvitedUserDisabledException $e) {
            $this->displayInvitedUserDisabledPage($request);
        }
    }

    /**
     * Decline invitation handler
     */
    public function decline(array $args, Request $request): void
    {
        $this->setupTemplate($request);
        $invitation = $this->getInvitationByKey($request);
        $invitationHandler = $invitation->getInvitationActionRedirectController();
        $invitationHandler->declineHandle($request);
    }

    /**
     * Confirm decline invitation handler
     * 
     * This force a POST request to confrim the invitation decline from user
     * @see https://github.com/pkp/pkp-lib/issues/11690 and https://github.com/pkp/pkp-lib/issues/12332
     */
    public function confirmDecline(array $args, Request $request): void
    {
        if (!$request->isPost()) {
            throw new MethodNotAllowedHttpException(['POST']);
        }

        if (!$request->checkCSRF()) {
            throw new HttpException(Response::HTTP_FORBIDDEN);
        }
        
        $invitation = $this->getInvitationByKey($request);
        $invitationHandler = $invitation->getInvitationActionRedirectController();
        $invitationHandler->preRedirectActions(InvitationAction::DECLINE);
        $invitationHandler->confirmDecline($request);
    }

    private function getInvitationByKey(Request $request): Invitation
    {
        // The address of these pages contains the invitation key, do not send it to other pages
        header('Referrer-Policy: strict-origin');

        $key = $request->getUserVar('key') ?: null;
        $id = (int) $request->getUserVar('id') ?: null;

        if (!$id || !$key) {
            throw new NotFoundHttpException();
        }

        $invitation = Repo::invitation()
            ->getByIdAndKey($id, $key);
            
        if (!is_null($invitation)) {
            return $invitation;
        }

        // Check if invitation exists but is no longer actionable (already used or expired).
        // If so, display a friendly landing page instead of a 404 to avoid confusion
        if ($id && $key) {
            $expiredInvitation = Repo::invitation()->getById($id);

            if ($expiredInvitation && password_verify($key, $expiredInvitation->invitationModel->keyHash)) {
                $this->displayInvitationNotAvailablePage($request, $expiredInvitation);
            }
        }

        throw new NotFoundHttpException();
    }

    public static function getActionUrl(InvitationAction $action, Invitation $invitation): ?string
    {
        $invitationId = $invitation->getId();
        $invitationKey = $invitation->getKey();

        if (!isset($invitationId) || !isset($invitationKey)) {
            return null;
        }

        $request = Application::get()->getRequest();

        return $request->getDispatcher()
            ->url(
                $request,
                Application::ROUTE_PAGE,
                $invitation->getContextPath(),
                static::REPLY_PAGE,
                $action->value,
                null,
                [
                    'id' => $invitationId,
                    'key' => $invitationKey,
                ],
                null,
                false,
                ''
            );
    }

    /**
     * Display a friendly landing page when an invitation is no longer actionable.
     */
    private function displayInvitationNotAvailablePage(Request $request, Invitation $invitation): never
    {
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);

        $contextPath = $invitation->getContextPath();

        $loginUrl = Application::get()->getDispatcher()->url(
            $request,
            Application::ROUTE_PAGE,
            $contextPath,
            'login',
        );

        $registerUrl = Application::get()->getDispatcher()->url(
            $request,
            Application::ROUTE_PAGE,
            $contextPath,
            'user',
            'register',
        );

        $templateMgr->assign([
            'loginUrl' => $loginUrl,
            'registerUrl' => $registerUrl,
            'pageComponent' => 'Page',
        ]);

        $templateMgr->display('invitation/invitationUnavailable.tpl');
        exit;
    }

    /**
     * Display a landing page when someone other than the invited user is signed in,
     * providing the choice to sign out and return to the invitation.
     */
    private function displaySignedInAsDifferentUserPage(Request $request): never
    {
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);

        $contextPath = $request->getContext()?->getData('urlPath');

        // Return to this same invitation after signing out.
        $source = ltrim($_SERVER['REQUEST_URI'] ?? '', '/');

        $signOutUrl = Application::get()->getDispatcher()->url(
            $request,
            Application::ROUTE_PAGE,
            $contextPath,
            'login',
            'signOut',
            null,
            ['source' => $source]
        );

        $templateMgr->assign([
            'signOutUrl' => $signOutUrl,
            'pageComponent' => 'Page',
        ]);

        $templateMgr->display('invitation/invitationSignedInAsDifferentUser.tpl');
        exit;
    }

    /**
     * Display a message when the account of the invited user is disabled.
     */
    private function displayInvitedUserDisabledPage(Request $request): void
    {
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'isUserDisabled' => true,
            'pageComponent' => 'Page',
        ]);

        $templateMgr->display('invitation/invitationUnavailable.tpl');
    }
}
