<?php

/**
 * @file classes/user/Repository.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Repository
 *
 * @brief A repository to find and manage users.
 */

namespace PKP\user;

use APP\core\Application;
use APP\facades\Repo;
use APP\submission\Submission;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use PKP\context\Context;
use PKP\context\SubEditorsDAO;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\facades\Locale;
use PKP\file\TemporaryFileDAO;
use PKP\plugins\Hook;
use PKP\security\AuditEvent;
use PKP\security\AuditLog;
use PKP\security\Role;
use PKP\security\RoleDAO;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\SubmissionCommentDAO;
use PKP\user\interest\UserInterest;
use PKP\userComment\relationships\UserCommentReport;
use PKP\userComment\UserComment;
use PKP\userGroup\relationships\UserUserGroup;
use PKP\workflow\WorkflowStageDAO;
use Psr\Log\LogLevel;

class Repository
{
    /** @var DAO $dao */
    public $dao;

    /** @var string $schemaMap The name of the class to map this entity to its schema */
    public $schemaMap = maps\Schema::class;

    public function __construct(DAO $dao)
    {
        $this->dao = $dao;
    }

    /** @copydoc DAO::newDataObject() */
    public function newDataObject(array $params = []): User
    {
        $object = $this->dao->newDataObject();
        if (!empty($params)) {
            $object->setAllData($params);
        }
        return $object;
    }

    /** @copydoc DAO::get() */
    public function get(int $id, $allowDisabled = false): ?User
    {
        return $this->dao->get($id, $allowDisabled);
    }

    /**
     * Retrieve a user by API key.
     */
    public function getByApiKey(string $apiKey): ?User
    {
        return $this->getCollector()
            ->filterBySettings(['apiKey' => $apiKey])
            ->getMany()
            ->first();
    }

    /** @copydoc DAO::get() */
    public function getByUsername(string $username, bool $allowDisabled = false): ?User
    {
        return $this->dao->getByUsername($username, $allowDisabled);
    }

    /** @copydoc DAO::get() */
    public function getByEmail(string $email, bool $allowDisabled = false): ?User
    {
        return $this->dao->getByEmail($email, $allowDisabled);
    }

    /** @copydoc DAO::getCollector() */
    public function getCollector(): Collector
    {
        return app(Collector::class);
    }

    /**
     * Get an instance of the map class for mapping users to their schema
     */
    public function getSchemaMap(): maps\Schema
    {
        return app('maps')->withExtensions($this->schemaMap);
    }

    /** @copydoc DAO::insert() */
    public function add(User $user): int
    {
        $id = $this->dao->insert($user);
        Hook::call('User::add', [$user]);

        AuditLog::log(AuditEvent::USER_CREATED, LogLevel::NOTICE, ['createdUserId' => $id]);

        return $id;
    }

    /** @copydoc DAO::update() */
    public function edit(User $user, array $params = [])
    {
        $newUser = clone $user;
        $newUser->setAllData(array_merge($newUser->_data, $params));

        Hook::call('User::edit', [$newUser, $user, $params]);

        $this->dao->update($newUser);
    }

    /** @copydoc DAO::delete */
    public function delete(User $user)
    {
        Hook::call('User::delete::before', [&$user]);

        $associatedCommentsId = UserComment::withUserIds([$user->getId()])->pluck('user_comment_id')->all();
        $reportIds = UserCommentReport::query()
            ->where('user_id', $user->getId())
            ->when(!empty($associatedCommentsId), fn ($q) => $q->orWhereIn('user_comment_id', $associatedCommentsId))
            ->pluck('user_comment_report_id')
            ->all();

        Repo::userComment()->deleteNotifications($associatedCommentsId, $reportIds);

        $this->dao->delete($user);

        AuditLog::log(AuditEvent::USER_DELETED, LogLevel::NOTICE, ['deletedUserId' => $user->getId()]);

        Hook::call('User::delete', [&$user]);
    }

    /**
     * Can the current user view and edit the gossip field for a user
     *
     * @param int $userId The user who's gossip field should be accessed
     */
    public function canCurrentUserGossip(int $userId): bool
    {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $contextId = $context ? $context->getId() : \PKP\core\PKPApplication::SITE_CONTEXT_ID;
        $currentUser = $request->getUser();

        // Logged out users can never view gossip fields
        if (!$currentUser) {
            return false;
        }

        // Users can never view their own gossip fields
        if ($currentUser->getId() === $userId) {
            return false;
        }

        $roleDao = DAORegistry::getDAO('RoleDAO'); /** @var RoleDAO $roleDao */
        // Only reviewers have gossip fields
        if (!$roleDao->userHasRole($contextId, $userId, Role::ROLE_ID_REVIEWER)) {
            return false;
        }

        // Only admins, editors and subeditors can view gossip fields
        if (!$roleDao->userHasRole($contextId, $currentUser->getId(), [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_SUB_EDITOR])) {
            return false;
        }

        return true;
    }

    /**
     * Can this user access the requested workflow stage
     *
     * The user must have an assigned role in the specified stage or
     * be a manager or site admin that has no assigned role in the
     * submission.
     *
     * @param string $stageId One of the WORKFLOW_STAGE_ID_* constants.
     * @param string $workflowType Accessing the editorial or author workflow? PKPApplication::WORKFLOW_TYPE_*
     * @param array $userAccessibleStages User's assignments to the workflow stages. Application::ASSOC_TYPE_ACCESSIBLE_WORKFLOW_STAGES
     * @param array $userRoles User's roles in the context
     *
     * @return bool
     */
    public function canUserAccessStage($stageId, $workflowType, $userAccessibleStages, $userRoles)
    {
        $workflowRoles = Application::get()->getWorkflowTypeRoles()[$workflowType];

        if (
            array_key_exists($stageId, $userAccessibleStages)
            && !empty(array_intersect($workflowRoles, $userAccessibleStages[$stageId]))
        ) {
            return true;
        }
        if (empty($userAccessibleStages) && count(array_intersect([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SITE_ADMIN], $userRoles))) {
            return true;
        }
        return false;
    }

    /**
     * Retrieve user roles which give access to (certain) submission workflow stages
     * returns [
     *   stage ID => [role IDs]
     * ]
     *
     */
    public function getAccessibleWorkflowStages(int $userId, int $contextId, Submission $submission, ?array $userRoleIds = null): array
    {
        if (is_null($userRoleIds)) {
            $roleDao = DAORegistry::getDAO('RoleDAO'); /** @var RoleDAO $roleDao */
            $userRoles = $roleDao->getByUserIdGroupedByContext($userId);

            $userRoleIds = [];
            if (array_key_exists($contextId, $userRoles)) {
                $contextRoles = $userRoles[$contextId];

                foreach ($contextRoles as $contextRole) {
                    $userRoleIds[] = $contextRole->getRoleId();
                }
            }

            // Has admin role?
            if (
                $contextId != PKPApplication::SITE_CONTEXT_ID &&
                array_key_exists(PKPApplication::SITE_CONTEXT_ID, $userRoles) &&
                in_array(Role::ROLE_ID_SITE_ADMIN, $userRoles[PKPApplication::SITE_CONTEXT_ID])
            ) {
                $userRoleIds[] = Role::ROLE_ID_SITE_ADMIN;
            }
        }

        $accessibleWorkflowStages = [];
        // Replaces StageAssignmentDAO::getBySubmissionAndUserIdAndStageId
        $stageAssignments = StageAssignment::with(['userGroup.userGroupStages'])
            ->withSubmissionIds([$submission->getId()])
            ->withUserId($userId)
            ->get();

        foreach ($stageAssignments as $stageAssignment) {
            $userGroup = $stageAssignment->userGroup;
            $roleId = $userGroup->roleId;

            // Check global user roles within the context, e.g., user can be assigned in the role, which was revoked
            if (!in_array($roleId, $userRoleIds)) {
                continue;
            }

            $stageAssignment->userGroupStages->each(function ($userGroupStage) use (&$accessibleWorkflowStages, $roleId) {
                $accessibleWorkflowStages[$userGroupStage->stageId][] = $roleId;
            });
        }

        // Managers and admin have access if not assigned to the submission or are assigned in a revoked role
        $managerRoles = array_intersect($userRoleIds, [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER]);
        if (empty($accessibleWorkflowStages) && !empty($managerRoles)) {
            $workflowStages = Application::getApplicationStages();
            foreach ($workflowStages as $stageId) {
                $accessibleWorkflowStages[$stageId] = $managerRoles;
            }
        }

        return $accessibleWorkflowStages;
    }

    /**
     * Retrieves a filtered user report instance
     *
     * @param array $args
     * - @option int[] contextIds Context IDs (required)
     * - @option int[] userGroupIds List of user groups (all groups by default)
     *
     * @hook User::getReport [[$report]]
     */
    public function getReport(array $args): Report
    {
        $dataSource = $this->getCollector()
            ->filterByUserGroupIds($args['userGroupIds'] ?? null)
            ->filterByContextIds($args['contextIds'] ?? [])
            ->getMany();

        $report = new Report($dataSource);

        Hook::call('User::getReport', [$report]);

        return $report;
    }

    public function getRolesOverview(Collector $collector)
    {
        $result = [
            [
                'id' => 'total',
                'name' => 'stats.allUsers',
                'value' => $this->dao->getCount($collector),
            ],
        ];

        $roleNames = Application::get()->getRoleNames();

        foreach ($roleNames as $roleId => $roleName) {
            $result[] = [
                'id' => $roleId,
                'name' => $roleName,
                'value' => $this->dao->getCount($collector->filterByRoleIds([$roleId])),
            ];
        }

        return $result;
    }

    /**
     * Merge user accounts and delete the old user account.
     *
     * @param int $oldUserId The user ID to remove
     * @param int $newUserId The user ID to receive all "assets" (i.e. submissions) from old user
     *
     * @hook UserAction::mergeUsers [[&$oldUserId, &$newUserId]]
     */
    public function mergeUsers(int $oldUserId, int $newUserId)
    {
        // Need both user ids for merge
        if (empty($oldUserId) || empty($newUserId)) {
            return false;
        }

        Hook::call('UserAction::mergeUsers', [&$oldUserId, &$newUserId]);

        $submissionFiles = Repo::submissionFile()
            ->getCollector()
            ->filterByUploaderUserIds([$oldUserId])
            ->includeDependentFiles()
            ->getMany();

        foreach ($submissionFiles as $submissionFile) {
            Repo::submissionFile()->edit($submissionFile, ['uploaderUserId' => $newUserId]);
        }

        Repo::note()->transfer($oldUserId, $newUserId);

        Repo::decision()->dao->reassignDecisions($oldUserId, $newUserId);

        $reviewAssignments = Repo::reviewAssignment()->getCollector()->filterByReviewerIds([$oldUserId])->getMany();
        foreach ($reviewAssignments as $reviewAssignment) {
            Repo::reviewAssignment()->edit($reviewAssignment, ['reviewerId' => $newUserId]);
        }

        Repo::emailLogEntry()->changeUser($oldUserId, $newUserId);
        Repo::eventLog()->dao->changeUser($oldUserId, $newUserId);

        $submissionCommentDao = DAORegistry::getDAO('SubmissionCommentDAO'); /** @var SubmissionCommentDAO $submissionCommentDao */
        $submissionComments = $submissionCommentDao->getByUserId($oldUserId);

        while ($submissionComment = $submissionComments->next()) { /** @var \PKP\submission\SubmissionComment $submissionComment */
            $submissionComment->setAuthorId($newUserId);
            $submissionCommentDao->updateObject($submissionComment);
        }

        Repo::notification()->transfer($oldUserId, $newUserId);

        // Delete the old user and associated info.
        Application::get()->getRequest()->getSessionGuard()->invalidateOtherSessions($oldUserId);

        $temporaryFileDao = DAORegistry::getDAO('TemporaryFileDAO'); /** @var TemporaryFileDAO $temporaryFileDao */
        $temporaryFileDao->deleteByUserId($oldUserId);
        $subEditorsDao = DAORegistry::getDAO('SubEditorsDAO'); /** @var SubEditorsDAO $subEditorsDao */
        $subEditorsDao->deleteByUserId($oldUserId);

        // Transfer old user's roles
        $userUserGroups = UserUserGroup::query()
            ->withUserId($oldUserId)
            ->get();

        // Transfer assignments to the new user
        foreach ($userUserGroups as $userUserGroup) {
            // Check if the new user is already assigned to this user group
            $exists = UserUserGroup::query()
                ->withUserId($newUserId)
                ->withUserGroupIds([$userUserGroup->userGroupId])
                ->exists();

            if (!$exists) {
                UserUserGroup::create([
                    'userId' => $newUserId,
                    'userGroupId' => $userUserGroup->userGroupId,
                    'dateStart' => $userUserGroup->dateStart,
                    'dateEnd' => $userUserGroup->dateEnd,
                    'masthead' => $userUserGroup->masthead,
                ]);
            }
        }

        // Delete all user group assignments for the old user
        Repo::userGroup()->deleteAssignmentsByUserId($oldUserId);

        // Transfer stage assignments.
        $stageAssignments = StageAssignment::withUserId($oldUserId)->get();
        foreach ($stageAssignments as $stageAssignment) {
            // Replaces StageAssignmentDAO::getBySubmissionAndStageId
            $duplicateAssignments = StageAssignment::withSubmissionIds([$stageAssignment->submissionId])
                ->withUserGroupId($stageAssignment->userGroupId)
                ->withUserId($newUserId)
                ->get();

            if ($duplicateAssignments->isEmpty()) {
                // If no similar assignments already exist, transfer this one.
                $stageAssignment->userId = $newUserId;
                $stageAssignment->save();
            } else {
                // There's already a stage assignment for the new user; delete.
                $stageAssignment->delete();
            }
        }

        Repo::userComment()->transfer($oldUserId, $newUserId);

        AuditLog::log(AuditEvent::USER_MERGED, LogLevel::NOTICE, ['oldUserId' => $oldUserId, 'newUserId' => $newUserId]);

        $this->delete($this->get($oldUserId, true));

        return true;
    }

    /**
     * Create a user object from the Context contact details
     */
    public function getUserFromContextContact(Context $context): User
    {
        $contextUser = $this->newDataObject();
        $supportedLocales = $context->getSupportedFormLocales();
        $contextUser->setData('email', $context->getData('contactEmail'));
        $contextUser->setData('givenName', array_fill_keys($supportedLocales, $context->getData('contactName')));
        return $contextUser;
    }

    /**
     * Get the locale to use when sending an email to a user from a context
     *
     * Returns the context's primary locale if the user has it as a working
     * language, or if the user has no working language supported by the
     * context. Otherwise returns the first working language of the user
     * that is supported by the context.
     *
     * @return string Locale key. Example: en
     */
    public function getEmailLocale(User $user, Context $context): string
    {
        $primaryLocale = $context->getPrimaryLocale();
        $userLocales = $user->getLocales();

        // A user's locales may not be an array due to bug with data structure, return the primary locale in that case
        // See: https://github.com/pkp/pkp-lib/issues/8023
        if (!is_array($userLocales)) {
            return $primaryLocale;
        }

        // Include only user locales that are supported by the Context.
        $locales = array_values(array_intersect($userLocales, $context->getSupportedLocales()));

        // If no user language is supported by the Context, return the primary locale
        // If the primary locale is not supported by the user, return the first supported user locale
        if (!empty($locales) && !in_array($primaryLocale, $locales)) {
            return $locales[0];
        } 

        return $primaryLocale;
    }

    /**
     * Delete unvalidated expired users
     *
     * @param Carbon $dateTillValid The dateTime till before which user will consider expired
     * @param array $excludableUsersId  The users id to exclude form delete operation
     *
     * @return int The number rows affected by DB operation
     */
    public function deleteUnvalidatedExpiredUsers(Carbon $dateTillValid, array $excludableUsersId = [])
    {
        return $this->dao->deleteUnvalidatedExpiredUsers($dateTillValid, $excludableUsersId);
    }

    /** Get admin users */
    public function getAdminUsers(): LazyCollection
    {
        return $this->dao->getAdminUsers();
    }

    /**
     * build a permission map for a manager over a set of users
     */
    public function permissionMapForManager(int $managerUserId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (empty($userIds)) {
            return [];
        }

        $unmanaged = DB::table('users as u')
            ->whereIn('u.user_id', $userIds)
            ->whereExists(function ($q) use ($managerUserId) {
                $q->from('user_user_groups as uug_t')
                    ->join('user_groups as ug_t', 'ug_t.user_group_id', '=', 'uug_t.user_group_id')
                    ->whereColumn('uug_t.user_id', 'u.user_id')
                    ->whereNotExists(function ($qq) use ($managerUserId) {
                        $qq->from('user_groups as ug_m')
                            ->join('user_user_groups as uug_m', 'ug_m.user_group_id', '=', 'uug_m.user_group_id')
                            ->where('ug_m.role_id', Role::ROLE_ID_MANAGER)
                            ->where('uug_m.user_id', $managerUserId)
                            ->whereColumn('ug_m.context_id', 'ug_t.context_id');
                    });
            })
            ->pluck('u.user_id')
            ->all();

        $map = array_fill_keys($userIds, true);
        foreach ($unmanaged as $id) {
            $map[(int)$id] = false;
        }
        return $map;
    }

    /**
     * Check if a user can view gossip notes for a context.
     * Site admins or users in Manager/Sub-editor groups for the given context
     * (or site-wide groups) are allowed.
     */
    public function canSeeGossip(int $currentUserId, int $contextId): bool
    {
        return DB::table('user_groups as ug')
            ->join('user_user_groups as uug', 'ug.user_group_id', '=', 'uug.user_group_id')
            ->where('uug.user_id', $currentUserId)
            ->whereIn('ug.role_id', [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR])
            ->where(function ($q) use ($contextId) {
                $q->where('ug.context_id', $contextId)
                    ->orWhereNull('ug.context_id');
            })
            ->exists();
    }

    /**
     * Preload user groups for a set of users, scoped to a context.
     * Returns: [userId => [ ...group payload... ], ...]
     */
    public function preloadGroups(array $userIds, int $contextId, ?string $locale = null): array
    {
        $locale = $locale ?: Locale::getLocale();

        $assignments = UserUserGroup::query()
            ->withContextId($contextId)
            ->withUserIds($userIds)
            ->with(['userGroup']) // eagerload UserGroup entity
            ->orderBy('user_user_groups.user_user_group_id', 'asc')
            ->get([
                'user_user_groups.user_user_group_id',
                'user_user_groups.user_id',
                'user_user_groups.user_group_id',
                'user_user_groups.date_start',
                'user_user_groups.date_end',
                'user_user_groups.masthead',
            ]);

        $map = [];
        foreach ($assignments as $a) {
            $ug = $a->userGroup;
            if (!$ug) {
                continue;
            }
            $map[(int) $a->userId][] = [
                'id' => (int) $ug->id,
                'name' => $ug->getLocalizedData('name'),
                'abbrev' => $ug->getLocalizedData('abbrev'),
                'roleId' => (int) $ug->roleId,
                'userUserGroupId' => (int) $a->userUserGroupId,
                'recommendOnly' => (bool) $ug->recommendOnly,
                'permitSelfRegistration' => (bool) $ug->permitSelfRegistration,
                'permitMetadataEdit' => (bool) $ug->permitMetadataEdit,
                'dateStart' => $a->dateStart,
                'dateEnd' => $a->dateEnd,
                'masthead' => (bool) $a->masthead,
            ];
        }
        return $map;
    }

    /**
     * Preload interests for a set of users (ids only).
     */
    public function preloadInterests(array $userIds, ?string $locale = null): array
    {
        if (empty($userIds)) {
            return [];
        }

        $locale = $locale ?: Locale::getLocale();

        $rows = UserInterest::query()
            ->whereIn('user_interests.user_id', $userIds)
            ->leftJoin('controlled_vocab_entry_settings as cves', function ($join) {
                $join->on('cves.controlled_vocab_entry_id', '=', 'user_interests.controlled_vocab_entry_id')
                    ->whereIn('cves.setting_name', ['interest', 'name']);
            })
            ->orderBy('user_interests.user_id')
            ->orderBy('user_interests.controlled_vocab_entry_id')
            ->orderByRaw(
                "CASE
                    WHEN cves.locale = ? THEN 0
                    WHEN cves.locale IS NULL OR cves.locale = '' THEN 1
                    ELSE 2
                END",
                [$locale]
            )
            ->get([
                'user_interests.user_id',
                'user_interests.controlled_vocab_entry_id',
                'cves.setting_value as interest',
            ]);

        $map = [];
        foreach ($rows as $r) {
            $userId = (int) $r->user_id;
            $entryId = (int) $r->controlled_vocab_entry_id;
            $map[$userId][$entryId] ??= [
                'id' => $entryId,
                'interest' => null,
            ];

            if ($map[$userId][$entryId]['interest'] === null && $r->interest !== null && $r->interest !== '') {
                $map[$userId][$entryId]['interest'] = (string) $r->interest;
            }
        }
        foreach ($userIds as $userId) {
            $userId = (int) $userId;
            $map[$userId] = isset($map[$userId]) ? array_values($map[$userId]) : [];
        }
        return $map;
    }


    /**
     * Batch load stage assignments for many users for one submission + stage.
     *
     * @return array<int,array> [userId => [stageAssignmentPayload...]]
     */
    public function stageAssignmentsForUsers(array $userIds, int $submissionId, int $stageId, int $contextId): array
    {
        $rows = StageAssignment::query()
            ->with(['userGroup'])
            ->whereIn('user_id', $userIds)
            ->withSubmissionIds([$submissionId])
            ->withStageIds([$stageId])
            ->withContextId($contextId)
            ->get();

        /** @var WorkflowStageDAO $workflowStageDao */
        $workflowStageDao = DAORegistry::getDAO('WorkflowStageDAO');

        $label = __($workflowStageDao->getTranslationKeyFromId($stageId));

        $byUser = [];
        foreach ($rows as $sa) {
            $ug = $sa->userGroup;
            if ($ug && (int)$ug->roleId !== Role::ROLE_ID_REVIEWER) {
                $byUser[(int)$sa->userId][] = [
                    'stageAssignmentId' => $sa->id,
                    'stageAssignmentUserGroup' => [
                        'id' => (int)$ug->id,
                        'name' => $ug->getLocalizedData('name'),
                        'abbrev' => $ug->getLocalizedData('abbrev'),
                        'roleId' => (int)$ug->roleId,
                        'permitSelfRegistration' => (bool)$ug->permitSelfRegistration,
                        'permitMetadataEdit' => (bool)$ug->permitMetadataEdit,
                        'recommendOnly' => (bool)$ug->recommendOnly,
                    ],
                    'stageAssignmentStageId' => $stageId,
                    'recommendOnly' => (bool)$sa->recommendOnly,
                    'canChangeMetadata' => (bool)$sa->canChangeMetadata,
                    'stageAssignmentStage' => [
                        'id' => $stageId,
                        'label' => $label,
                    ],
                ];
            }
        }
        return $byUser;
    }
}
