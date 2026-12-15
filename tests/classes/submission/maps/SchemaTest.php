<?php

/**
 * @file tests/classes/submission/maps/SchemaTest.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SchemaTest
 *
 * @ingroup tests_classes_submission_maps
 *
 * @see \PKP\submission\maps\Schema
 *
 * @brief Tests which roles receive the declined and cancelled review assignments.
 */

namespace PKP\tests\classes\submission\maps;

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\security\Role;
use PKP\submission\maps\Schema;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\tests\PKPTestCase;

class TestSchemaMap extends Schema
{
    public function __construct()
    {
    }

    public function canSeeAllReviewAssignments(ReviewAssignment $reviewAssignment, array $stages): bool
    {
        return parent::canSeeAllReviewAssignments($reviewAssignment, $stages);
    }
}

#[CoversMethod(Schema::class, 'canSeeAllReviewAssignments')]
class SchemaTest extends PKPTestCase
{
    protected TestSchemaMap $map;

    protected function setUp(): void
    {
        parent::setUp();
        $this->map = new TestSchemaMap();
    }

    public static function provideRoles(): array
    {
        return [
            'assistant' => [[Role::ROLE_ID_ASSISTANT], true],
            'sub editor' => [[Role::ROLE_ID_SUB_EDITOR], true],
            'manager' => [[Role::ROLE_ID_MANAGER], true],
            'site administrator' => [[Role::ROLE_ID_SITE_ADMIN], true],
            'assistant and author' => [[Role::ROLE_ID_ASSISTANT, Role::ROLE_ID_AUTHOR], true],
            'author' => [[Role::ROLE_ID_AUTHOR], false],
            'reviewer' => [[Role::ROLE_ID_REVIEWER], false],
            'no role' => [[], false],
        ];
    }

    #[DataProvider('provideRoles')]
    public function testRolesAtTheAssignmentStage(array $roles, bool $expected): void
    {
        $this->assertSame($expected, $this->map->canSeeAllReviewAssignments(
            $this->reviewAssignment(WORKFLOW_STAGE_ID_EXTERNAL_REVIEW),
            [WORKFLOW_STAGE_ID_EXTERNAL_REVIEW => ['currentUserAssignedRoles' => $roles]]
        ));
    }

    public function testAssistantAtAnotherStage(): void
    {
        $this->assertFalse($this->map->canSeeAllReviewAssignments(
            $this->reviewAssignment(WORKFLOW_STAGE_ID_EXTERNAL_REVIEW),
            [WORKFLOW_STAGE_ID_EDITING => ['currentUserAssignedRoles' => [Role::ROLE_ID_ASSISTANT]]]
        ));
    }

    public function testAssistantAtTheInternalReviewStage(): void
    {
        $this->assertTrue($this->map->canSeeAllReviewAssignments(
            $this->reviewAssignment(WORKFLOW_STAGE_ID_INTERNAL_REVIEW),
            [WORKFLOW_STAGE_ID_INTERNAL_REVIEW => ['currentUserAssignedRoles' => [Role::ROLE_ID_ASSISTANT]]]
        ));
    }

    protected function reviewAssignment(int $stageId): ReviewAssignment
    {
        $reviewAssignment = new ReviewAssignment();
        $reviewAssignment->setStageId($stageId);

        return $reviewAssignment;
    }
}
