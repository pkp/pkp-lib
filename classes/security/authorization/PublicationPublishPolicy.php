<?php

/**
 * @file classes/security/authorization/PublicationPublishPolicy.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PublicationPublishPolicy
 *
 * @ingroup security_authorization
 *
 * @brief Class to control who may publish or unpublish a publication, or create a new version of it
 *
 * Managers and administrators may. An editor assigned to the production stage may when they
 * are allowed to edit the publication and the assignment is not "recommend only". Assistants
 * may not. The workflow page offers its publishing buttons by the same rule, in
 * useWorkflowPermissions() of the UI Library, except that it offers them to an administrator
 * only when they also have a manager role in the context.
 */

namespace PKP\security\authorization;

use PKP\core\PKPRequest;
use PKP\security\authorization\internal\ContextPolicy;
use PKP\security\authorization\internal\PublicationCanBeEditedPolicy;
use PKP\security\Role;

class PublicationPublishPolicy extends ContextPolicy
{
    /**
     * Constructor
     *
     * @param PKPRequest $request
     * @param array $args request arguments
     * @param array $roleAssignments
     * @param bool $allowAuthors Whether the application lets the authors of a submission
     *  publish. They do not need the permission to edit the publication, which an author
     *  never has once it is published.
     */
    public function __construct($request, &$args, $roleAssignments, bool $allowAuthors = false)
    {
        parent::__construct($request);

        // Can the user access this publication?
        $this->addPolicy(new PublicationAccessPolicy($request, $args, $roleAssignments));

        $publishPolicy = new PolicySet(PolicySet::COMBINING_PERMIT_OVERRIDES);

        if ($allowAuthors) {
            $publishPolicy->addPolicy(new StageRolePolicy([Role::ROLE_ID_AUTHOR], WORKFLOW_STAGE_ID_PRODUCTION, false));
        }

        $editorPolicy = new PolicySet(PolicySet::COMBINING_DENY_OVERRIDES);
        $editorPolicy->addPolicy(new StageRolePolicy([Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR], WORKFLOW_STAGE_ID_PRODUCTION, false));
        $editorPolicy->addPolicy(new PublicationCanBeEditedPolicy($request, 'api.submissions.403.userCantEdit'));
        $publishPolicy->addPolicy($editorPolicy);

        $this->addPolicy($publishPolicy);
    }
}
