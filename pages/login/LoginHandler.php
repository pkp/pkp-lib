<?php

/**
 * @file pages/login/LoginHandler.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class LoginHandler
 *
 * @ingroup pages_login
 *
 * @brief Handle login/logout requests.
 */

namespace PKP\pages\login;

use APP\core\Application;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\template\TemplateManager;
use Exception;
use Illuminate\Support\Facades\Mail;
use PKP\config\Config;
use PKP\context\Context;
use PKP\core\PKPApplication;
use PKP\core\PKPRequest;
use PKP\form\validation\FormValidatorAltcha;
use PKP\form\validation\FormValidatorReCaptcha;
use PKP\mail\mailables\PasswordResetRequested;
use PKP\security\AuditEvent;
use PKP\security\AuditLog;
use PKP\security\authorization\RoleBasedHandlerOperationPolicy;
use PKP\security\RateLimitingService;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\site\Site;
use PKP\user\form\LoginChangePasswordForm;
use PKP\user\form\ResetPasswordForm;
use Psr\Log\LogLevel;

class LoginHandler extends Handler
{
    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        switch ($op = $request->getRequestedOp()) {
            case 'signInAsUser':
                $this->addPolicy(new RoleBasedHandlerOperationPolicy($request, [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN], ['signInAsUser']));
                break;
        }
        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * Display user login form.
     * Redirect to user index page if user is already validated.
     */
    public function index($args, $request)
    {
        $this->setupTemplate($request);
        if (Validation::isLoggedIn()) {
            $this->sendHome($request);
        }

        if (Config::getVar('security', 'force_login_ssl') && $request->getProtocol() != 'https') {
            // Force SSL connections for login
            $request->redirectSSL();
        }

        $loginMessageKey = $request->getUserVar('loginMessage');
        $loginMessage = is_string($loginMessageKey) && preg_match('/^[a-zA-Z0-9.]+$/', $loginMessageKey) ? __($loginMessageKey) : null;

        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'loginMessage' => $loginMessage,
            'username' => $request->getSession()->get('email') ?? $request->getSession()->get('username'),
            'remember' => $request->getUserVar('remember'),
            'source' => $request->getUserVar('source'),
        ]);

        $this->_assignLoginFormData($request, $templateMgr);
        $templateMgr->display('frontend/pages/userLogin.tpl');
    }

    /**
     * After a login has completed, direct the user somewhere.
     *
     * @param PKPRequest $request
     */
    public function _redirectAfterLogin($request)
    {
        $context = $this->getTargetContext($request);

        // If there's a context, send them to the dashboard after login.
        if ($context && $request->getUserVar('source') == '' && array_intersect(
            [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_AUTHOR, Role::ROLE_ID_REVIEWER, Role::ROLE_ID_ASSISTANT],
            (array) $this->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES)
        )) {
            return $request->redirect($context->getPath(), 'dashboard');
        }

        $pkpPageRouter = $request->getRouter(); /** @var \PKP\core\PKPPageRouter $pkpPageRouter */
        $pkpPageRouter->redirectHome($request);
    }

    /**
     * Validate a user's credentials and log the user in.
     */
    public function signIn(array $args, PKPRequest $request): void
    {
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);

        if (Validation::isLoggedIn()) {
            $this->sendHome($request);
        }
        if (Config::getVar('security', 'force_login_ssl') && $request->getProtocol() != 'https') {
            // Force SSL connections for login
            $request->redirectSSL();
        }

        $username = $request->getUserVar('username');
        $ip = $request->getRemoteAddr();
        $rateLimiter = app()->get(RateLimitingService::class);

        if ($rateLimiter->isRateLimitEnabled() && $rateLimiter->isLoginLimited($username ?? '', $ip)) {
            $rateLimiter->applyRateLimitDelay(); // Apply artificial delay to prevent timing attacks

            // Show generic error (don't reveal rate limiting)
            $templateMgr->assign([
                'username' => $username,
                'remember' => $request->getUserVar('remember'),
                'source' => $request->getUserVar('source'),
                'error' => 'user.login.loginError',
                'reason' => null,
            ]);
            $this->_assignLoginFormData($request, $templateMgr);
            $templateMgr->display('frontend/pages/userLogin.tpl');
            return;
        }

        $error = null;
        $isCaptchaEnabled = Config::getVar('captcha', 'captcha_on_login') && Config::getVar('captcha', 'recaptcha');
        if ($isCaptchaEnabled) {
            try {
                FormValidatorReCaptcha::validateResponse($request->getUserVar('g-recaptcha-response'), $request->getRemoteAddr(), $request->getServerHost());
            } catch (Exception $exception) {
                $error = 'common.captcha.error.missing-input-response';
            }
        }

        if ($error === null) {
            $isAltchaEnabled = Config::getVar('captcha', 'altcha_on_login') && Config::getVar('captcha', 'altcha');
            if ($isAltchaEnabled) {
                $error = $this->_validateAltchasResponse($request, 'altcha_on_login');
            }
        }

        // Check CAPTCHA failure before recording rate limit attempt as failure should not be counted
        $captchaPassed = ($error === null);

        $reason = null;
        $user = $error || !strlen($username ?? '')
            ? null
            : Validation::login($username, $request->getUserVar('password'), $reason, !!$request->getUserVar('remember'));
        if ($user) {
            if ($rateLimiter->isRateLimitEnabled()) {
                $rateLimiter->clearLoginLimit($username, $ip);
            }

            if ($user->getMustChangePassword()) {
                // User must change their password in order to log in
                Validation::logout();
                $request->redirect(null, null, 'changePassword', [$user->getUsername()]);
            }
            $source = str_replace('@', '', $request->getUserVar('source'));
            if (preg_match('#^/\w#', (string) $source) === 1) {
                $request->redirectUrl($source);
            }
            $redirectNonSsl = Config::getVar('security', 'force_login_ssl') && !Config::getVar('security', 'force_ssl');
            if ($redirectNonSsl) {
                $request->redirectNonSSL();
            }
            $this->_redirectAfterLogin($request);
        }

        if ($rateLimiter->isRateLimitEnabled() && strlen($username ?? '') > 0 && $captchaPassed) {
            $rateLimiter->recordLoginAttempt($username, $ip);
        }

        if ($reason) {
            $error = 'user.login.accountDisabledWithReason';
        } elseif ($reason !== null) {
            $error = 'user.login.accountDisabled';
        }
        $error ??= 'user.login.loginError';

        // record the failed authentication attempt
        $auditDetails = [
            'attemptedUsername' => $username,
            'ip' => $ip,
            'userId' => null,
        ];
        if ($reason !== null) {
            $auditDetails['disabledReason'] = $reason;
            AuditLog::log(AuditEvent::AUTH_LOGIN_DISABLED, LogLevel::WARNING, $auditDetails);
        } else {
            AuditLog::log(AuditEvent::AUTH_LOGIN_FAILED, LogLevel::WARNING, $auditDetails);
        }

        $templateMgr->assign([
            'username' => $username,
            'remember' => $request->getUserVar('remember'),
            'source' => $request->getUserVar('source'),
            'error' => $error,
            'reason' => htmlspecialchars($reason),
        ]);

        $this->_assignLoginFormData($request, $templateMgr);
        $templateMgr->display('frontend/pages/userLogin.tpl');
    }

    /**
     * Log a user out.
     */
    public function signOut($args, $request)
    {
        $this->setupTemplate($request);
        if (Validation::isLoggedIn()) {
            Validation::logout();
        }

        $source = str_replace('@', '', $request->getUserVar('source'));
        if (isset($source) && !empty($source)) {
            $request->redirectUrl($request->getProtocol() . '://' . $request->getServerHost() . '/' . $source, false);
        } else {
            $request->redirect(null, $request->getRequestedPage());
        }
    }

    /**
     * Display form to reset a user's password.
     */
    public function lostPassword($args, $request)
    {
        if (Validation::isLoggedIn()) {
            $this->sendHome($request);
        }

        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);

        $this->_generateAltchaComponent('altcha_on_lost_password', $templateMgr);
        $templateMgr->display('frontend/pages/userLostPassword.tpl');
    }

    /**
     * Send a request to reset a user's password
     */
    public function requestResetPassword($args, $request)
    {
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);

        $ip = $request->getRemoteAddr();
        $email = (string) $request->getUserVar('email');
        $rateLimiter = app()->get(RateLimitingService::class);

        if ($rateLimiter->isRateLimitEnabled() && $rateLimiter->isPasswordResetLimited($ip, $email)) {
            $rateLimiter->applyRateLimitDelay(); // Apply artificial delay to prevent timing attacks

            // Show generic success message (don't reveal rate limiting)
            $templateMgr->displaySystemMessage(
                title: __('user.login.resetPassword'),
                message: __('user.login.lostPassword.confirmationSent'),
                backLink: $request->url(null, $request->getRequestedPage(), null, null),
                backLinkLabel: __('user.login'),
            );
            return;
        }

        // Check CAPTCHA failure before recording rate limit attempt as failure should not be counted
        $altchaHasError = $this->_validateAltchasResponse($request, 'altcha_on_lost_password');

        if ($altchaHasError) {
            $this->_generateAltchaComponent('altcha_on_lost_password', $templateMgr);

            $templateMgr
                ->assign([
                    'error' => 'user.login.lostPassword.confirmationSentFailedWithReason',
                    'reason' => __($altchaHasError)
                ])
                ->display('frontend/pages/userLostPassword.tpl');

            return;
        }

        if ($rateLimiter->isRateLimitEnabled()) {
            $rateLimiter->recordPasswordResetAttempt($ip, $email);
        }

        $user = $email ? Repo::user()->getByEmail($email, true) : null;
        if ($user !== null) {
            if ($user->getDisabled()) {
                $this->_generateAltchaComponent('altcha_on_lost_password', $templateMgr);

                $templateMgr
                    ->assign([
                        'error' => 'user.login.lostPassword.confirmationSentFailedWithReason',
                        'reason' => empty($reason = $user->getDisabledReason() ?? '')
                            ? __('user.login.accountDisabled')
                            : __('user.login.accountDisabledWithReason', ['reason' => htmlspecialchars($reason)])
                    ])
                    ->display('frontend/pages/userLostPassword.tpl');

                return;
            }

            // Send email confirming password reset
            $site = $request->getSite(); /** @var Site $site */
            $context = $request->getContext(); /** @var Context $context */
            $template = Repo::emailTemplate()->getByKey(
                $context ? $context->getId() : PKPApplication::SITE_CONTEXT_ID,
                PasswordResetRequested::getEmailTemplateKey()
            );
            $mailable = (new PasswordResetRequested($site))
                ->recipients($user)
                ->from($site->getLocalizedContactEmail(), $site->getLocalizedContactName())
                ->body($template->getLocalizedData('body'))
                ->subject($template->getLocalizedData('subject'));
            Mail::send($mailable);

            AuditLog::log(AuditEvent::AUTH_PASSWORD_RESET_REQUEST, LogLevel::NOTICE, [
                'targetUserId' => $user->getId(),
                'email' => $email,
            ]);
        }

        $templateMgr->displaySystemMessage(
            title: __('user.login.resetPassword'),
            message: __('user.login.lostPassword.confirmationSent'),
            backLink: $request->url(null, $request->getRequestedPage(), null, null),
            backLinkLabel: __('user.login'),
        );
    }

    /**
     * Present the password reset form to reset user's password
     *
     * @param array $args first param contains the username of the user whose password is to be reset
     */
    public function resetPassword($args, $request)
    {
        if (Validation::isLoggedIn()) {
            $this->sendHome($request);
        }

        $this->_isBackendPage = true;
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->setupBackendPage();
        $templateMgr->assign([
            'pageTitle' => __('user.login.resetPassword'),
        ]);

        $username = $args[0] ?? null;
        $confirmHash = $request->getUserVar('confirm');

        if ($username == null || ($user = Repo::user()->getByUsername($username, true)) == null) {
            return $request->redirect(null, null, 'lostPassword');
        }

        if ($user->getDisabled()) {
            $templateMgr->displaySystemMessage(
                title: __('user.login.resetPassword'),
                backLink: $request->url(null, $request->getRequestedPage()),
                backLinkLabel: __('user.login'),
                message: __('user.login.lostPassword.confirmationSentFailedWithReason', [
                    'reason' => empty($reason = $user->getDisabledReason() ?? '')
                        ? __('user.login.accountDisabled')
                        : __('user.login.accountDisabledWithReason', ['reason' => htmlspecialchars($reason)])
                ]),
            );
            return;
        }

        $passwordResetForm = new ResetPasswordForm($user, $request->getSite(), $confirmHash);
        $passwordResetForm->initData();

        if ($passwordResetForm->validatePasswordResetHash()) {
            $passwordResetForm->display($request);
        } else {
            AuditLog::log(AuditEvent::AUTH_PASSWORD_RESET_INVALID, LogLevel::WARNING, [
                'targetUserId' => $user->getId(),
                'attemptedUsername' => $username,
            ]);
            $passwordResetForm->displayInvalidHashErrorMessage($request);
        }
    }

    /**
     * Reset a user's password
     *
     * @param array $args first param contains the username of the user whose password is to be reset
     */
    public function updateResetPassword($args, $request)
    {
        $this->_isBackendPage = true;
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);

        $username = $request->getUserVar('username');
        $confirmHash = $request->getUserVar('hash');

        if ($username == null || ($user = Repo::user()->getByUsername($username, true)) == null) {
            return $request->redirect(null, null, 'lostPassword');
        }

        $passwordResetForm = new ResetPasswordForm($user, $request->getSite(), $confirmHash);
        $passwordResetForm->readInputData();

        if (!$passwordResetForm->validatePasswordResetHash()) {
            return $passwordResetForm->displayInvalidHashErrorMessage($request);
        }

        if ($passwordResetForm->validate()) {
            if ($passwordResetForm->execute()) {
                $templateMgr->displaySystemMessage(
                    title: __('user.login.resetPassword'),
                    message: __('user.login.resetPassword.passwordUpdated'),
                    backLink: $request->url(null, $request->getRequestedPage(), null, null, ['username' => $user->getUsername()]),
                    backLinkLabel: __('user.login'),
                );
            }
        } else {
            $passwordResetForm->display($request);
        }
    }

    /**
     * Display form to change user's password.
     *
     * @param array $args first argument may contain user's username
     */
    public function changePassword($args, $request)
    {
        $this->_isBackendPage = true;
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->setupBackendPage();
        $templateMgr->assign([
            'pageTitle' => __('user.changePassword'),
        ]);

        $passwordForm = new LoginChangePasswordForm($request->getSite());
        $passwordForm->initData();
        if (isset($args[0])) {
            $passwordForm->setData('username', $args[0]);
        }
        $passwordForm->display($request);
    }

    /**
     * Save user's new password.
     */
    public function savePassword($args, $request)
    {
        $this->_isBackendPage = true;
        $this->setupTemplate($request);

        $passwordForm = new LoginChangePasswordForm($request->getSite());
        $passwordForm->readInputData();

        if ($passwordForm->validate()) {
            if ($passwordForm->execute()) {
                $user = Validation::login($passwordForm->getData('username'), $passwordForm->getData('password'), $reason);
            }
            $this->sendHome($request);
        } else {
            $passwordForm->display($request);
        }
    }

    /**
     * Sign in as another user.
     */
    public function signInAsUser($args, $request)
    {
        if (isset($args[0]) && !empty($args[0])) {
            $userId = (int)$args[0];
            $sessionGuard = $request->getSessionGuard();
            if (Validation::getAdministrationLevel($userId, $sessionGuard->getUserId()) !== Validation::ADMINISTRATION_FULL) {
                AuditLog::log(AuditEvent::SESSION_IMPERSONATE_DENIED, LogLevel::WARNING, [
                    'impersonatedAsUserId' => $userId,
                ]);
                $this->setupTemplate($request);
                // We don't have administrative rights
                // over this user. Display an error.
                $templateMgr = TemplateManager::getManager($request);
                return $templateMgr->displaySystemMessage(
                    title: __('manager.people'),
                    message: __('manager.people.noAdministrativeRights'),
                    type: 'error',
                    backLink: $request->url(null, 'management', 'settings', ['access']),
                    backLinkLabel: __('manager.people.allUsers'),
                );
            }

            $newUser = Repo::user()->get($userId, true);

            if (isset($newUser) && $sessionGuard->getUserId() != $newUser->getId()) {
                $request->getSessionGuard()->signInAs($newUser);
                AuditLog::log(AuditEvent::SESSION_IMPERSONATE_START, LogLevel::NOTICE, [
                    'impersonatedAsUserId' => $newUser->getId(),
                ]);
                $this->_redirectByURL($request);
            }
        }

        $request->redirect(null, $request->getRequestedPage());
    }

    /**
     * Restore original user account after signing in as a user.
     */
    public function signOutAsUser($args, $request)
    {
        $session = $request->getSession();
        $signedInAs = $session->get('signedInAs');

        if (isset($signedInAs) && !empty($signedInAs)) {
            $signedInAs = (int)$signedInAs;

            $oldUser = Repo::user()->get($signedInAs, true);

            if (isset($oldUser)) {
                AuditLog::log(AuditEvent::SESSION_IMPERSONATE_END, LogLevel::NOTICE, [
                    'impersonatedAsUserId' => $request->getUser()?->getId(),
                ]);
                $request->getSessionGuard()->signOutAs($oldUser);
            }
        }
        $this->_redirectByURL($request);
    }

    /**
     * Redirect to redirectURL if exists else send to Home
     */
    public function _redirectByURL($request)
    {
        $redirectUrl = $request->getUserVar('redirectUrl');
        if (is_string($redirectUrl) && $this->isSiteUrl($request, $redirectUrl)) {
            $request->redirectUrl($redirectUrl);
        }
        $this->sendHome($request);
    }

    /**
     * Whether a redirect target stays on this site: a path on this host
     * ("/index.php/..."), or an http(s) address whose host is the one
     * serving this request. "//host" and "/\\host" are other hosts.
     */
    protected function isSiteUrl($request, string $url): bool
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        if (preg_match('#^/(?!/)#', $url)) {
            return true;
        }
        $parts = parse_url($url);
        if (!isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = $parts['host'] . (isset($parts['port']) ? ":{$parts['port']}" : '');
        return in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && strcasecmp($host, $request->getServerHost()) === 0;
    }

    /**
     * Send the user "home" (typically to the dashboard, but that may not
     * always be available).
     */
    protected function sendHome($request)
    {
        $pkpPageRouter = $request->getRouter(); /** @var \PKP\core\PKPPageRouter $pkpPageRouter */
        $pkpPageRouter->redirectHome($request);
    }

    /**
     * Validate if ALTCHA user's response is valid
     *
     * @param string $altchaConfigKey the key to search on config.inc.php
     */
    private function _validateAltchasResponse($request, $altchaConfigKey): ?string
    {
        if (Config::getVar('captcha', 'altcha') && Config::getVar('captcha', $altchaConfigKey)) {
            try {
                FormValidatorAltcha::validateResponse($request->getUserVar('altcha'), $request->getRemoteAddr());
                return null;
            } catch (Exception $exception) {
                return 'common.captcha.error.missing-input-response';
            }
        }
        return null;
    }

    /**
     * Assign the template data required to render the login form
     */
    private function _assignLoginFormData(PKPRequest $request, TemplateManager $templateMgr): void
    {
        // For force_login_ssl with base_url[...]: make sure SSL used for login form
        $loginUrl = $request->url(null, 'login', 'signIn');
        if (Config::getVar('security', 'force_login_ssl')) {
            $loginUrl = preg_replace('/^http:/', 'https:', $loginUrl);
        }
        $templateMgr->assign('loginUrl', $loginUrl);

        if (Config::getVar('captcha', 'recaptcha') && Config::getVar('captcha', 'captcha_on_login')) {
            $templateMgr->assign('recaptchaPublicKey', Config::getVar('captcha', 'recaptcha_public_key'));
        }

        $this->_generateAltchaComponent('altcha_on_login', $templateMgr);
    }

    /**
     * Generate ALTCHA challenge to use it on form in case ALTCHA
     * is enabled on the specific page
     *
     * @param string $altchaConfigKey the key to search on config.inc.php
     */
    private function _generateAltchaComponent($altchaConfigKey, &$templateMgr): void
    {
        if (Config::getVar('captcha', 'altcha') && Config::getVar('captcha', $altchaConfigKey)) {
            FormValidatorAltcha::addAltchaJavascript($templateMgr);
            FormValidatorAltcha::insertFormChallenge($templateMgr);
        }
    }
}
