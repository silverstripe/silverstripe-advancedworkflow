<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Security;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;
use Symbiote\AdvancedWorkflow\Services\WorkflowStatusService;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestBlock;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestPage;

/**
 * Runs a two-stage workflow, saved the way the visual builder saves it,
 * through the engine and checks what the status panel reports at each point.
 *
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowPanelStatusTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ApprovalTestPage::class,
        ApprovalTestBlock::class,
    ];

    private const REVIEW_TITLE = 'Review & approve';

    private const AUTHOR_PERMISSIONS = ['CMS_ACCESS_CMSMain'];

    private const OTHER_AUTHOR_PERMISSIONS = ['CMS_ACCESS_CMSMain', 'VIEW_DRAFT_CONTENT'];

    private WorkflowStatusService $service;

    private WorkflowDefinition $definition;

    private ApprovalTestPage $page;

    private ApprovalTestBlock $block;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logInWithPermission('ADMIN');
        $this->service = WorkflowStatusService::create();
        $this->definition = $this->createBuilderDefinition();

        $this->page = ApprovalTestPage::create([
            'Title' => 'Reviewed page',
            'WorkflowDefinitionID' => $this->definition->ID,
        ]);
        $this->page->write();

        $this->block = ApprovalTestBlock::create(['Content' => 'Original', 'PageID' => $this->page->ID]);
        $this->block->write();
    }

    public function testApprovingTheFirstStageWaitsForTheSecond(): void
    {
        $instance = $this->startWorkflow();
        $this->decide($instance, 'Approve');

        $instance = WorkflowInstance::get()->byID($instance->ID);
        $status = $this->panelStatus();

        $this->assertSame('Paused', $instance->WorkflowStatus);
        $this->assertFalse($status['isRejected']);
        $this->assertSame(['completed', 'completed', 'active', 'pending'], array_column($status['steps'], 'status'));
    }

    public function testApprovingTheLastStageApprovesTheContent(): void
    {
        $instance = $this->startWorkflow();
        $this->decide($instance, 'Approve');
        $this->decide($instance, 'Approve');

        $status = $this->panelStatus();

        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $status['workflowStatus']);
        $this->assertFalse($status['isRejected']);
        $this->assertFalse($status['isChangedSinceApproval']);
        $this->assertSame('Approved — Ready to publish', $status['current']);
        $this->assertSame(
            ['completed', 'completed', 'completed', 'completed'],
            array_column($status['steps'], 'status')
        );
    }

    public function testRejectedStageIsMarkedRejectedNotCompleted(): void
    {
        $instance = $this->startWorkflow();
        $this->decide($instance, 'Approve');
        $this->decide($instance, 'Reject');

        $status = $this->panelStatus();

        $this->assertTrue($status['isRejected']);
        $this->assertSame('Rejected', $status['current']);
        $this->assertSame(['completed', 'completed', 'rejected', 'rejected'], array_column($status['steps'], 'status'));
    }

    public function testStepWaitingForADecisionIsNotInTheHistory(): void
    {
        $this->startWorkflow();

        $status = $this->panelStatus();

        $this->assertSame([], $status['history']);
    }

    public function testDecidedStepsShowTheirDecisionInTheHistory(): void
    {
        $instance = $this->startWorkflow();
        $this->decide($instance, 'Approve');
        $this->decide($instance, 'Reject');

        $types = array_column($this->panelStatus()['history'], 'actionType', 'id');

        $this->assertSame(['rejection', 'rejection', 'approval'], array_values($types));
    }

    public function testRepeatedStepTitlesAreNumbered(): void
    {
        $this->startWorkflow();

        $titles = array_column($this->panelStatus()['steps'], 'title');

        $this->assertSame([
            'Submitted',
            WorkflowPanelStatusTest::REVIEW_TITLE . ' (1)',
            WorkflowPanelStatusTest::REVIEW_TITLE . ' (2)',
            'Approved',
        ], $titles);
    }

    public function testEditingOwnedContentAfterApprovalIsReportedAsChanged(): void
    {
        $instance = $this->startWorkflow();
        $this->decide($instance, 'Approve');
        $this->decide($instance, 'Approve');

        $this->block->Content = 'Changed after approval';
        $this->block->write();

        $status = $this->panelStatus();

        $this->assertTrue($status['isChangedSinceApproval']);
        $this->assertFalse($status['isPublished']);
        $this->assertSame('Changed since approval', $status['current']);
    }

    public function testFinishedWorkflowHasNoAssignee(): void
    {
        $instance = $this->startWorkflow();
        $instance->Users()->add(Security::getCurrentUser());
        $this->assertNotNull($this->panelStatus()['assignedTo']);

        $this->decide($instance, 'Approve');
        $this->decide($instance, 'Approve');

        $this->assertNull($this->panelStatus()['assignedTo']);
    }

    public function testAuthorWhoStartedTheWorkflowCanReadWhyItWasRejected(): void
    {
        $this->logInWithPermission(WorkflowPanelStatusTest::AUTHOR_PERMISSIONS);
        $instance = $this->startWorkflow();

        $this->logInWithPermission('ADMIN');
        $this->decide($instance, 'Reject', 'Needs a better introduction');

        $this->logInWithPermission(WorkflowPanelStatusTest::AUTHOR_PERMISSIONS);
        $status = $this->panelStatus();

        $this->assertTrue($status['canViewDetails']);
        $this->assertSame('Needs a better introduction', $status['latestComment']['comment']);
    }

    public function testOtherAuthorsCannotReadTheWorkflowDetails(): void
    {
        $this->logInWithPermission(WorkflowPanelStatusTest::AUTHOR_PERMISSIONS);
        $instance = $this->startWorkflow();

        $this->logInWithPermission('ADMIN');
        $this->decide($instance, 'Reject', 'Needs a better introduction');

        $this->logInWithPermission(WorkflowPanelStatusTest::OTHER_AUTHOR_PERMISSIONS);
        $status = $this->panelStatus();

        $this->assertFalse($status['canViewDetails']);
        $this->assertNull($status['latestComment']);
    }

    /**
     * Two review stages sharing one rejection path, with the last stage's
     * approval leading to an end step, as the builder saves them.
     */
    private function createBuilderDefinition(): WorkflowDefinition
    {
        $definition = WorkflowDefinition::create(['Title' => 'Two stages']);
        $definition->write();

        Injector::inst()->get(WorkflowBuilderService::class)->saveSteps($definition, [
            $this->approvalStep('new-r1', 'new-r2'),
            $this->approvalStep('new-r2', 'new-end'),
            ['id' => 'new-end', 'title' => 'Approved', 'type' => 'end', 'transitions' => []],
            ['id' => 'new-cancel', 'title' => 'Reject changes', 'type' => 'cancel', 'transitions' => []],
        ]);

        return $definition;
    }

    /**
     * @return array<string, mixed>
     */
    private function approvalStep(string $id, string $approveTo): array
    {
        return [
            'id' => $id,
            'title' => WorkflowPanelStatusTest::REVIEW_TITLE,
            'type' => 'approval',
            'transitions' => [
                ['title' => 'Approve', 'nextStepId' => $approveTo],
                ['title' => 'Reject', 'nextStepId' => 'new-cancel'],
            ],
        ];
    }

    private function startWorkflow(): WorkflowInstance
    {
        $page = ApprovalTestPage::get()->byID($this->page->ID);
        Injector::inst()->get(WorkflowService::class)->startWorkflow($page, $this->definition->ID);

        return WorkflowInstance::get()->filter('TargetID', $page->ID)->sort('ID', 'DESC')->first();
    }

    private function decide(WorkflowInstance $instance, string $transitionTitle, string $comment = ''): void
    {
        $instance = WorkflowInstance::get()->byID($instance->ID);
        $current = $instance->CurrentAction();
        $current->Comment = $comment;
        $current->write();

        $transition = WorkflowTransition::get()->filter([
            'ActionID' => $current->BaseActionID,
            'Title' => $transitionTitle,
        ])->first();
        $instance->performTransition($transition);
    }

    /**
     * @return array<string, mixed>
     */
    private function panelStatus(): array
    {
        return $this->service->getStatusForTarget((int)$this->page->ID, ApprovalTestPage::class);
    }
}
