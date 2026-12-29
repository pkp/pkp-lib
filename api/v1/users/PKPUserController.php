<?php

/**
 * @file api/v1/users/PKPUserController.php
 *
 * Copyright (c) 2023 Simon Fraser University
 * Copyright (c) 2023 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PKPUserController
 *
 * @ingroup api_v1_users
 *
 * @brief Base class to handle API requests for user operations.
 *
 */

namespace PKP\API\v1\users;

use APP\core\Application;
use APP\facades\Repo;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\LazyCollection;
use PKP\context\Context;
use PKP\core\Core;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\core\PKPString;
use PKP\facades\Locale;
use PKP\mail\mailables\UserRoleEndNotify;
use PKP\mail\mailables\UserRoleMastheadUpdateNotify;
use PKP\plugins\Hook;
use PKP\security\authorization\CanAccessSettingsPolicy;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\authorization\UserRolesRequiredPolicy;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\userGroup\relationships\UserUserGroup;
use PKP\userGroup\UserGroup;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PKPUserController extends PKPBaseController
{
    /** @var string[] Handlers that must be authorized to access user and role settings */
    public array $requiresSettingsAccess = [
        'endRole',
        'masthead',
    ];

    /**
     * @copydoc \PKP\core\PKPBaseController::getHandlerPath()
     */
    public function getHandlerPath(): string
    {
        return 'users';
    }

    /**
     * @copydoc \PKP\core\PKPBaseController::getRouteGroupMiddleware()
     */
    public function getRouteGroupMiddleware(): array
    {
        return [
            'has.user',
            'has.context',
        ];
    }

    /**
     * @copydoc \PKP\core\PKPBaseController::getGroupRoutes()
     */
    public function getGroupRoutes(): void
    {
        Route::middleware([
            self::roleAuthorizer([
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
            ])
        ])->group(function () {
            Route::get('reviewers', $this->getReviewers(...))
                ->name('user.getReviewers');

            Route::get('report', $this->getReport(...))
                ->name('user.getReport');

            Route::get('{userId}', $this->get(...))
                ->name('user.getUser')
                ->whereNumber('userId');

            Route::get('', $this->getMany(...))
                ->name('user.getManyUsers');
        });


        Route::middleware([
            self::roleAuthorizer([
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
            ])
        ])->group(function () {
            Route::put('{userId}/endRole/{userGroupId}', $this->endRole(...))
                ->name('user.endRole')
                ->whereNumber(['userId', 'userGroupId']);

            Route::put('{userId}/masthead/{userUserGroupId}', $this->masthead(...))
                ->name('user.masthead')
                ->whereNumber(['userId', 'userUserGroupId']);
        });
    }

    /**
     * @copydoc \PKP\core\PKPBaseController::authorize()
     */
    public function authorize(PKPRequest $request, array &$args, array $roleAssignments): bool
    {
        /** @var Request $illuminateRequest */
        $illuminateRequest = $args[0];
        $actionName = static::getRouteActionName($illuminateRequest);

        $this->addPolicy(new UserRolesRequiredPolicy($request), true);
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));

        if (in_array($actionName, $this->requiresSettingsAccess)) {
            $this->addPolicy(new CanAccessSettingsPolicy());
        }

        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * Get a single user
     */
    public function get(Request $request): JsonResponse
    {
        $userId = $request->route('userId', null);
        if (in_array(
            Validation::getAdministrationLevel($userId, $this->getRequest()->getUser()->getId(), $this->getRequest()->getContext()->getId()),
            [Validation::ADMINISTRATION_FULL, Validation::ADMINISTRATION_PARTIAL]
        )) {
            $user = Repo::user()->get($userId, true);
        }

        if (!isset($user)) {
            return response()->json([
                'error' => __('api.404.resourceNotFound')
            ], Response::HTTP_NOT_FOUND);
        }
        $map = Repo::user()->getSchemaMap();
        $currentUser = Application::get()->getRequest()->getUser();
        $options = [
            'currentUserId' => $currentUser?->getId(),
            'isSiteAdmin' => Validation::isSiteAdmin(),
        ];

        $mapped = $map->mapManyWithOptions(collect([$user]), $options)->first();
        return response()->json($mapped, Response::HTTP_OK);
    }

    /**
     * Get a collection of users
     *
     * @hook API::users::params [[&$params, $request]]
     */
    public function getMany(Request $request): JsonResponse
    {
        $context = $request->attributes->get('context'); /** @var Context $context */

        $params = $this->_processAllowedParams($request->query(null), [
            'assignedToCategory',
            'assignedToSection',
            'assignedToSubmission',
            'assignedToSubmissionStage',
            'count',
            'offset',
            'orderBy',
            'orderDirection',
            'roleIds',
            'searchPhrase',
            'status',
        ]);

        $params['contextId'] = $context->getId();

        Hook::call('API::users::params', [&$params, $request]);
        $collector = Repo::user()->getCollector();

        // Convert from $params array to what the Collector expects
        $orderBy = null;

        switch ($params['orderBy'] ?? 'id') {
            case 'id': $orderBy = $collector::ORDERBY_ID;
                break;
            case 'givenName': $orderBy = $collector::ORDERBY_GIVENNAME;
                break;
            case 'familyName': $orderBy = $collector::ORDERBY_FAMILYNAME;
                break;
            default: throw new Exception('Unknown orderBy specified');
        }

        $orderDirection = null;
        switch ($params['orderDirection'] ?? 'ASC') {
            case 'ASC': $orderDirection = $collector::ORDER_DIR_ASC;
                break;
            case 'DESC': $orderDirection = $collector::ORDER_DIR_DESC;
                break;
            default: throw new Exception('Unknown orderDirection specified');
        }

        $collector->assignedTo($params['assignedToSubmission'] ?? null, $params['assignedToSubmissionStage'] ?? null)
            ->assignedToSectionIds(isset($params['assignedToSection']) ? [$params['assignedToSection']] : null)
            ->assignedToCategoryIds(isset($params['assignedToCategory']) ? [$params['assignedToCategory']] : null)
            ->filterByRoleIds($params['roleIds'] ?? null)
            ->searchPhrase($params['searchPhrase'] ?? null)
            ->orderBy($orderBy, $orderDirection, [Locale::getLocale(), Application::get()->getRequest()->getSite()->getPrimaryLocale()])
            ->limit($params['count'] ?? null)
            ->offset($params['offset'] ?? null)
            ->filterByStatus($params['status'] ?? $collector::STATUS_ALL)
            ->filterByContextIds([ $params['contextId'] ]);

        $users = $collector->getMany();

        $map = Repo::user()->getSchemaMap();
        $currentUser = Application::get()->getRequest()->getUser();
        $options = [
            'currentUserId' => $currentUser?->getId(),
            'isSiteAdmin' => Validation::isSiteAdmin(),
        ];
        $items = $map->summarizeMany($users, $options)->values()->all();

        return response()->json([
            'itemsMax' => $collector->getCount(),
            'items' => $items,
        ], Response::HTTP_OK);
    }

    /**
     * Get a collection of reviewers
     *
     * @hook API::users::reviewers::params [[&$params, $request]]
     */
    public function getReviewers(Request $request): JsonResponse
    {
        $context = $request->attributes->get('context'); /** @var Context $context */

        $params = $this->_processAllowedParams($request->query(), [
            'averageCompletion',
            'count',
            'daysSinceLastAssignment',
            'offset',
            'orderBy',
            'orderDirection',
            'reviewerRating',
            'reviewsActive',
            'reviewsCompleted',
            'reviewStage',
            'searchPhrase',
            'reviewerIds',
            'status',
        ]);

        Hook::call('API::users::reviewers::params', [&$params, $request]);

        $collector = Repo::user()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->includeReviewerData()
            ->filterByRoleIds([Role::ROLE_ID_REVIEWER])
            ->filterByWorkflowStageIds($params['reviewStage'] ? [$params['reviewStage']] : null)
            ->searchPhrase($params['searchPhrase'] ?? null)
            ->filterByReviewerRating($params['reviewerRating'] ?? null)
            ->filterByReviewsCompleted($params['reviewsCompleted'][0] ?? null)
            ->filterByReviewsActive(...($params['reviewsActive'] ?? []))
            ->filterByDaysSinceLastAssignment(...($params['daysSinceLastAssignment'] ?? []))
            ->filterByAverageCompletion($params['averageCompletion'][0] ?? null)
            ->filterByUserIds($params['reviewerIds'] ?? null)
            ->limit($params['count'] ?? null)
            ->offset($params['offset'] ?? null);
        $usersCollection = $collector->getMany();
        $map = Repo::user()->getSchemaMap();
        $currentUser = Application::get()->getRequest()->getUser();
        $options = [
            'currentUserId' => $currentUser ? (int)$currentUser->getId() : null,
            'isSiteAdmin' => Validation::isSiteAdmin(),
        ];

        $items = $map->summarizeManyReviewers($usersCollection, $options)->values()->all();
        return response()->json([
            'itemsMax' => $collector->getCount(),
            'items' => $items,
        ], Response::HTTP_OK);
    }

    /**
     * Retrieve the user report
     *
     * @hook API::users::user::report::params [[&$params, $request]]
     */
    public function getReport(Request $request): StreamedResponse|JsonResponse
    {
        $context = $request->attributes->get('context'); /** @var Context $context */
        $params = ['contextIds' => [$context->getId()]];

        foreach ($request->query() as $param => $value) {
            switch ($param) {
                case 'userGroupIds':
                    if (is_string($value) && str_contains($value, ',')) {
                        $value = explode(',', $value);
                    } elseif (!is_array($value)) {
                        $value = [$value];
                    }
                    $params[$param] = array_map(intval(...), $value);
                    break;
                case 'mappings':
                    if (is_string($value) && str_contains($value, ',')) {
                        $value = explode(',', $value);
                    } elseif (!is_array($value)) {
                        $value = [$value];
                    }
                    $params[$param] = $value;
                    break;
            }
        }

        Hook::call('API::users::user::report::params', [&$params, $request]);

        $report = Repo::user()->getReport($params);

        return response()->stream(
            function () use ($report) {
                $handle = fopen('php://output', 'w+');
                $report->serialize($handle);
                fclose($handle);
            },
            Response::HTTP_OK,
            [
                'content-type' => 'application/force-download',
                'content-disposition' => 'attachment; filename=user-report-' . date('Y-m-d') . '.csv',
            ]
        );
    }

    public function endRole(Request $request): JsonResponse
    {
        // Ensure user exists
        $userId = $request->route('userId');
        $user = Repo::user()->get($userId, true);
        if (!$user) {
            return response()->json([
                'error' => __('api.404.resourceNotFound')
            ], Response::HTTP_NOT_FOUND);
        }

        /** @var Context $context */
        $context = $request->attributes->get('context');
        $currentUser = $this->getRequest()->getUser();

        // Ensure authenticated user has authority to change specified user's role
        if (!$this->canAdministerUser($userId, $currentUser->getId(), $context->getId())) {
            return response()->json([
                'error' => __('api.403.unauthorized'),
            ], Response::HTTP_FORBIDDEN);
        }


        // Ensure user has role
        // Will not appear if role has ended or if user never had role to begin with
        $userGroupId = $request->route('userGroupId');
        $userUserGroups = Repo::userGroup()->userUserGroups($userId, $context->getId()); /** @var LazyCollection<UserGroup> $userUserGroups */
        $userGroup = $userUserGroups->first(fn (UserGroup $userGroup) => $userGroup->id === (int) $userGroupId); /** @var UserGroup $userGroup */
        if (!$userGroup) {
            return response()->json([
                'error' => __('api.404.resourceNotFound')
            ], Response::HTTP_NOT_FOUND);
        }

        // Users can't end their own last active role, to not lock themselves out.
        // The last role falls back to Reader, so a last Reader role can't be ended.
        if ($userUserGroups->count() === 1
            && ($user->getId() === $currentUser->getId() || $userGroup->roleId === Role::ROLE_ID_READER)
        ) {
            return response()->json([
                'error' => __('user.removeRole.roleRemainMessage'),
            ], Response::HTTP_BAD_REQUEST);
        }

        // Set end date for role and save
        Repo::userGroup()->endAssignments($context->getId(), $userId, $userGroupId);

        // Keep the user in the context as a reader
        $this->assignFallbackRole($userId, $context->getId());

        // Send email notification
        $mailable = new UserRoleEndNotify($context, Repo::userGroup()->get($userGroupId));
        $emailTemplate = Repo::emailTemplate()->getByKey($context->getId(), $mailable::getEmailTemplateKey());

        $mailable->sender($request->user())
            ->recipients([$user])
            ->body($emailTemplate->getLocalizedData('body'))
            ->subject($emailTemplate->getLocalizedData('subject'));
        Mail::send($mailable);

        // Return updated user model
        $user = Repo::user()->get($userId, true);
        $map = Repo::user()->getSchemaMap();
        $currentUser = Application::get()->getRequest()->getUser();
        $options = [
            'currentUserId' => $currentUser?->getId(),
            'isSiteAdmin' => Validation::isSiteAdmin(),
        ];
        $mapped = $map->mapManyWithOptions(collect([$user]), $options)->first();
        return response()->json($mapped, Response::HTTP_OK);
    }

    /**
     * Update the masthead display status for a user in a specific user group.
     */
    public function masthead(Request $request): JsonResponse
    {
        // Ensure user exists
        $userId = (int) $request->route('userId');
        $user = Repo::user()->get($userId, true);
        if (!$user) {
            return response()->json([
                'error' => __('api.404.resourceNotFound')
            ], Response::HTTP_NOT_FOUND);
        }

        /** @var Context $context */
        $context = $request->attributes->get('context');
        $currentUser = $this->getRequest()->getUser();

        // Ensure authenticated user has authority to set specified user's masthead information
        if (!$this->canAdministerUser($userId, $currentUser->getId(), $context->getId())) {
            return response()->json([
                'error' => __('api.403.unauthorized'),
            ], Response::HTTP_FORBIDDEN);
        }

        // Ensure UserUserGroup exists and belongs to the current context and user
        $userUserGroupId = (int) $request->route('userUserGroupId');
        $userUserGroup = UserUserGroup::query()
            ->withUserId($userId)
            ->withContextId($context->getId())
            ->withUserUserGroupId($userUserGroupId)
            ->first();
        if (!$userUserGroup) {
            return response()->json([
                'error' => __('api.404.resourceNotFound')
            ], Response::HTTP_NOT_FOUND);
        }

        if ($userUserGroup->userGroup->roleId === Role::ROLE_ID_REVIEWER) {
            return response()->json([
                'error' => __('api.400.reviewerMastheadCannotBeChanged')
            ], Response::HTTP_BAD_REQUEST);
        }

        $masthead = $request->input('masthead');
        if (isset($masthead) && !is_bool($masthead)) {
            $masthead = PKPString::strictConvertToBoolean($masthead);
        }
        if (!is_bool($masthead)) {
            return response()->json([
                'error' => __('api.400.invalidMastheadParameter')
            ], Response::HTTP_BAD_REQUEST);
        }

        $map = Repo::user()->getSchemaMap();
        $options = [
            'currentUserId' => $currentUser?->getId(),
            'isSiteAdmin' => Validation::isSiteAdmin(),
        ];
        // No change, return current state without sending email
        if ($userUserGroup->masthead == $masthead) {
            $mapped = $map->mapManyWithOptions(collect([$user]), $options)->first();
            return response()->json($mapped, Response::HTTP_OK);
        }

        // Update via repository to ensure cache invalidation is handled
        Repo::userGroup()->setUserUserGroupMasthead($userUserGroup, $masthead);

        // Send email notification
        $mailable = new UserRoleMastheadUpdateNotify($context, $userUserGroup);
        $emailTemplate = Repo::emailTemplate()->getByKey($context->getId(), $mailable::getEmailTemplateKey());

        if (!$emailTemplate) {
            $message = 'Email template ' . $mailable::getEmailTemplateKey() . ' not found. The migration script I11800_AddUserRoleMastheadUpdateEmail needs to be run.';
            throw new Exception($message);
        }

        $locale = $context->getPrimaryLocale();
        $mailable->sender($request->user())
            ->recipients([$user])
            ->setLocale($locale)
            ->body($emailTemplate->getLocalizedData('body', $locale))
            ->subject($emailTemplate->getLocalizedData('subject', $locale));
        Mail::send($mailable);

        // Return updated user model
        $user = Repo::user()->get($userId, true);
        $mapped = $map->mapManyWithOptions(collect([$user]), $options)->first();
        return response()->json($mapped, Response::HTTP_OK);
    }

    /**
     * Assign the default user group of a role to a user who has no current or upcoming role in the context.
     */
    protected function assignFallbackRole(int $userId, int $contextId, int $roleId = Role::ROLE_ID_READER): void
    {
        $hasCurrentOrUpcomingRole = UserUserGroup::query()
            ->withUserId($userId)
            ->withContextId($contextId)
            ->where(
                fn (Builder $query) => $query
                    ->whereNull('date_end')
                    ->orWhere('date_end', '>', Core::getCurrentDate())
            )
            ->exists();

        if ($hasCurrentOrUpcomingRole) {
            return;
        }

        $fallbackUserGroup = Repo::userGroup()
            ->getByRoleIds([$roleId], $contextId, true)
            ->first();

        if ($fallbackUserGroup) {
            Repo::userGroup()->assignUserToGroup($userId, $fallbackUserGroup->id, masthead: false);
        }
    }

    /**
     * Checks whether a user has authority to make change to another user, e.g. change their role.
     *
     * @param int $administeredUserId User ID to check against
     * @param int $administratorUserId User ID doing the checking
     */
    protected function canAdministerUser(int $administeredUserId, int $administratorUserId, ?int $contextId = null): bool
    {
        $administratorLevel = Validation::getAdministrationLevel($administeredUserId, $administratorUserId, $contextId);
        return $administratorLevel !== Validation::ADMINISTRATION_PROHIBITED;
    }

    /**
     * Convert the query params passed to the end point. Exclude unsupported
     * params and coerce the type of those passed.
     *
     * @param array $params         Key/value of request params
     * @param array $allowedKeys    The param keys which should be processed and returned
     *
     */
    private function _processAllowedParams(array $params, array $allowedKeys): array
    {
        // Merge query params over default params
        $defaultParams = [
            'count' => 20,
            'offset' => 0,
        ];

        $requestParams = array_merge($defaultParams, $params);

        // Process query params to format incoming data as needed
        $returnParams = [];
        foreach ($requestParams as $param => $val) {
            if (!in_array($param, $allowedKeys)) {
                continue;
            }
            switch ($param) {
                case 'orderBy':
                    if (in_array($val, ['id', 'familyName', 'givenName'])) {
                        $returnParams[$param] = $val;
                    }
                    break;

                case 'orderDirection':
                    $returnParams[$param] = $val === 'ASC' ? $val : 'DESC';
                    break;

                case 'status':
                    if (in_array($val, ['all', 'active', 'disabled'])) {
                        $returnParams[$param] = $val;
                    }
                    break;

                    // Always convert roleIds to array
                case 'reviewerIds':
                case 'roleIds':
                    if (is_string($val)) {
                        $val = explode(',', $val);
                    } elseif (!is_array($val)) {
                        $val = [$val];
                    }
                    $returnParams[$param] = array_map(intval(...), $val);
                    break;
                case 'assignedToCategory':
                case 'assignedToSection':
                case 'assignedToSubmissionStage':
                case 'assignedToSubmission':
                case 'reviewerRating':
                case 'reviewStage':
                case 'searchPhrase':
                    $returnParams[$param] = trim($val);
                    break;
                case 'offset':
                    $returnParams[$param] = max(0, (int) $val);
                    break;
                case 'reviewsCompleted':
                case 'reviewsActive':
                case 'daysSinceLastAssignment':
                case 'averageCompletion':
                    if (is_array($val)) {
                        $val = array_map(intval(...), $val);
                    } elseif (strpos($val, '-') !== false) {
                        $val = array_map(intval(...), explode('-', $val));
                    } else {
                        $val = [(int) $val];
                    }
                    $returnParams[$param] = $val;
                    break;

                    // Enforce a maximum count per request
                case 'count':
                    $returnParams[$param] = min(100, (int) $val);
                    break;
            }
        }

        return $returnParams;
    }
}
