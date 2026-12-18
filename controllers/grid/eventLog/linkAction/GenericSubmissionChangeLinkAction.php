<?php

/**
 * @file controllers/grid/eventLog/linkAction/GenericSubmissionChangeLinkAction.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class GenericSubmissionChangeLinkAction
 *
 * @ingroup controllers_grid_eventLog
 *
 * @brief An action to open up a modal showing the full detail of a generic submission log entry.
 */

namespace PKP\controllers\grid\eventLog\linkAction;

use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;

class GenericSubmissionChangeLinkAction extends LinkAction
{
    /**
     * Constructor
     *
     * @param string $label Text shown on the grid button (e.g. "View changes")
     * @param string $modalTitle Title of the modal
     * @param array $actionArgs The action arguments, including submissionId and logEntryId
     */
    public function __construct($request, $label, $modalTitle, $actionArgs)
    {
        $router = $request->getRouter();
        $ajaxModal = new AjaxModal(
            $router->url(
                $request,
                null,
                'grid.eventLog.SubmissionEventLogGridHandler',
                'viewGenericSubmissionChange',
                null,
                $actionArgs
            ),
            $modalTitle,
        );

        // Configure the link action.
        parent::__construct(
            'viewGenericSubmissionChange-' . $actionArgs['logEntryId'],
            $ajaxModal,
            $label,
            'notify'
        );
    }
}
