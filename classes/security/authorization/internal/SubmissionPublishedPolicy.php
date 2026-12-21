<?php

/**
 * @file classes/security/authorization/internal/SubmissionPublishedPolicy.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionPublishedPolicy
 *
 * @ingroup security_authorization_internal
 *
 * @brief Checks whether a submission has been published at least once.
 */

namespace PKP\security\authorization\internal;

use APP\core\Application;
use APP\submission\Submission;
use PKP\security\authorization\AuthorizationPolicy;

class SubmissionPublishedPolicy extends AuthorizationPolicy
{
    public function effect(): int
    {
        /** @var Submission $submission */
        $submission = $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
        return !empty($submission->getPublishedPublications())
            ? AuthorizationPolicy::AUTHORIZATION_PERMIT
            : AuthorizationPolicy::AUTHORIZATION_DENY;
    }
}
