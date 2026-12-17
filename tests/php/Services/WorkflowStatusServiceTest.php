<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;
use Symbiote\AdvancedWorkflow\Services\WorkflowApprovalService;
use Symbiote\AdvancedWorkflow\Services\WorkflowStatusService;
use Symbiote\AdvancedWorkflow\Tests\BuildsWorkflows;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestBlock;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestPage;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowStatusServiceTest\HideTransitionExtension;

/**
 * Runs a two-stage workflow, saved the way the visual builder saves it,
 * through the engine and checks what the status panel reports at each point.
 *
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowStatusServiceTest extends SapphireTest
{
    use BuildsWorkflows;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ApprovalTestPage::class,
        ApprovalTestBlock::class,
    ];

    protected static $required_extensions = [
        WorkflowActionInstance::class => [HideTransitionExtension::class],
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
        $this->definition = $this->createStagedDefinition(
            [WorkflowStatusServiceTest::REVIEW_TITLE, WorkflowStatusServiceTest::REVIEW_TITLE],
            'Two stages'
        );

        $this->page = ApprovalTestPage::create([
            'Title' => 'Reviewed page',
            'WorkflowDefinitionID' => $this->definition->ID,
        ]);
        $this->page->write();

        $this->block = ApprovalTestBlock::create(['Content' => 'Original', 'PageID' => $this->page->ID]);
        $this->block->write();
    }

    public function testRecordWithoutAWorkflowHasNoStatus(): void
    {
        $this->assertNull($this->service->getStatusForTarget((int)$this->page->ID, ApprovalTestPage::class));
        $this->assertSame(
            [['id' => (int)$this->definition->ID, 'title' => 'Submit for review']],
            $this->service->getPanelData($this->page)['availableWorkflows']
        );
    }

    public function testRunningWorkflowOffersItsDecisions(): void
    {
        $this->startWorkflow($this->page, $this->definition);

        $status = $this->panelStatus();

        $this->assertSame('Paused', $status['workflowStatus']);
        $this->assertSame(WorkflowStatusServiceTest::REVIEW_TITLE . ' (1)', $status['steps'][1]['title']);
        $this->assertSame(WorkflowStatusServiceTest::REVIEW_TITLE, $status['current']);
        $this->assertSame(['Approve' => false, 'Reject' => true], $this->offeredTransitions($status));
        $this->assertFalse($status['isPublished']);
        $this->assertFalse($status['isRejected']);
        $this->assertSame([], $status['availableWorkflows']);
    }

    public function testExplicitDecisionDecidesWhatIsARejection(): void
    {
        $reject = WorkflowTransition::get()->filter('Title', 'Reject')->first();
        $reject->update(['Title' => 'Approve changes later'])->write();
        $this->startWorkflow($this->page, $this->definition);

        $offered = $this->offeredTransitions($this->panelStatus());

        $this->assertSame(['Approve' => false, 'Approve changes later' => true], $offered);
    }

    public function testTransitionsHiddenByTheValidTransitionsHookAreNotOffered(): void
    {
        $review = $this->definition->Actions()->first();
        WorkflowTransition::create([
            'Title' => HideTransitionExtension::HIDDEN_TITLE,
            'ActionID' => $review->ID,
            'NextActionID' => $review->ID,
            'Decision' => WorkflowTransitionDecision::Neither->value,
        ])->write();
        $this->startWorkflow($this->page, $this->definition);

        $offered = $this->offeredTransitions($this->panelStatus());

        $this->assertArrayNotHasKey(HideTransitionExtension::HIDDEN_TITLE, $offered);
    }

    public function testApprovingTheFirstStageWaitsForTheSecond(): void
    {
        $instance = $this->decide($this->startWorkflow($this->page, $this->definition), 'Approve');

        $this->assertSame('Paused', $instance->WorkflowStatus);
        $this->assertSame(
            ['completed', 'completed', 'active', 'pending'],
            array_column($this->panelStatus()['steps'], 'status')
        );
    }

    public function testApprovingTheLastStageApprovesTheContent(): void
    {
        $this->approveBothStages();

        $status = $this->panelStatus();

        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $status['workflowStatus']);
        $this->assertFalse($status['isRejected']);
        $this->assertFalse($status['isUndecided']);
        $this->assertFalse($status['isChangedSinceApproval']);
        $this->assertFalse($status['isPublished']);
        $this->assertSame('Approved — Ready to publish', $status['current']);
        $this->assertSame(
            ['completed', 'completed', 'completed', 'completed'],
            array_column($status['steps'], 'status')
        );
        $this->assertNull($status['assignedTo']);
    }

    public function testPublishingApprovedContentShowsItAsPublished(): void
    {
        $this->approveBothStages();

        ApprovalTestPage::get()->byID($this->page->ID)->publishRecursive();
        $status = $this->panelStatus();

        $this->assertTrue($status['isPublished']);
        $this->assertFalse($status['isChangedSinceApproval']);
        $this->assertSame('Published', $status['current']);
    }

    public function testEditingOwnedContentAfterApprovalIsReportedAsChanged(): void
    {
        $this->approveBothStages();

        $this->block->Content = 'Changed after approval';
        $this->block->write();
        $status = $this->panelStatus();

        $this->assertTrue($status['isChangedSinceApproval']);
        $this->assertFalse($status['isPublished']);
        $this->assertSame('Changed since approval', $status['current']);
    }

    public function testRejectedStageIsMarkedRejectedNotCompleted(): void
    {
        $instance = $this->decide($this->startWorkflow($this->page, $this->definition), 'Approve');
        $this->decide($instance, 'Reject');

        $status = $this->panelStatus();

        $this->assertTrue($status['isRejected']);
        $this->assertSame('Rejected', $status['current']);
        $this->assertSame(['completed', 'completed', 'rejected', 'rejected'], array_column($status['steps'], 'status'));
        $this->assertSame(
            [['id' => (int)$this->definition->ID, 'title' => 'Submit for review']],
            $status['availableWorkflows']
        );
    }

    public function testStagesARejectedWorkflowNeverReachedAreMarkedSkipped(): void
    {
        $this->decide($this->startWorkflow($this->page, $this->definition), 'Reject');

        $status = $this->panelStatus();

        $this->assertSame(['completed', 'rejected', 'skipped', 'rejected'], array_column($status['steps'], 'status'));
    }

    public function testLeavingTheLastReviewWithoutADecisionIsNotAnApproval(): void
    {
        $this->addEscalationToLastReview();
        $instance = $this->decide($this->startWorkflow($this->page, $this->definition), 'Approve');
        $this->decide($instance, 'Escalate');

        $status = $this->panelStatus();

        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $status['workflowStatus']);
        $this->assertTrue($status['isUndecided']);
        $this->assertFalse($status['isChangedSinceApproval']);
        $this->assertSame('Finished without approval', $status['current']);
        $this->assertSame('Finished', end($status['steps'])['title']);
    }

    public function testCancelledWorkflowIsNotAnApproval(): void
    {
        $instance = $this->startWorkflow($this->page, $this->definition);
        $instance->update(['WorkflowStatus' => WorkflowInstance::STATUS_CANCELLED])->write();

        $status = $this->panelStatus();

        $this->assertTrue($status['isCancelled']);
        $this->assertFalse($status['isChangedSinceApproval']);
        $this->assertSame('Cancelled', $status['current']);
        $this->assertSame('rejected', end($status['steps'])['status']);
    }

    public function testRejectionRecordedBeforeOutcomesWereStoredStillShowsAsRejected(): void
    {
        $instance = $this->decide($this->startWorkflow($this->page, $this->definition), 'Reject');
        $instance->update(['Outcome' => WorkflowOutcome::Pending->value])->write();

        WorkflowApprovalService::create()->backfillOutcomes();

        $this->assertTrue($this->panelStatus()['isRejected']);
    }

    public function testStepWaitingForADecisionIsNotInTheHistory(): void
    {
        $this->startWorkflow($this->page, $this->definition);

        $this->assertSame([], $this->panelStatus()['history']);
    }

    public function testDecidedStepsShowTheirDecisionInTheHistory(): void
    {
        $instance = $this->decide($this->startWorkflow($this->page, $this->definition), 'Approve');
        $this->decide($instance, 'Reject');

        $types = array_column($this->panelStatus()['history'], 'actionType');

        $this->assertSame(['rejection', 'rejection', 'approval'], $types);
    }

    public function testAssigneeIsShownOnlyWhileTheWorkflowRuns(): void
    {
        $instance = $this->startWorkflow($this->page, $this->definition);
        $instance->Users()->add(Security::getCurrentUser());

        $this->assertNotNull($this->panelStatus()['assignedTo']);
    }

    public function testAuthorWhoStartedTheWorkflowCanReadWhyItWasRejected(): void
    {
        $this->logInWithPermission(WorkflowStatusServiceTest::AUTHOR_PERMISSIONS);
        $instance = $this->startWorkflow($this->page, $this->definition);

        $this->logInWithPermission('ADMIN');
        $this->decide($instance, 'Reject', 'Needs a better introduction');

        $this->logInWithPermission(WorkflowStatusServiceTest::AUTHOR_PERMISSIONS);
        $status = $this->panelStatus();

        $this->assertTrue($status['canViewDetails']);
        $this->assertSame('Needs a better introduction', $status['latestComment']['comment']);
    }

    public function testOtherAuthorsCannotReadTheWorkflowDetails(): void
    {
        $this->logInWithPermission(WorkflowStatusServiceTest::AUTHOR_PERMISSIONS);
        $instance = $this->startWorkflow($this->page, $this->definition);

        $this->logInWithPermission('ADMIN');
        $this->decide($instance, 'Reject', 'Needs a better introduction');

        $this->logInWithPermission(WorkflowStatusServiceTest::OTHER_AUTHOR_PERMISSIONS);
        $status = $this->panelStatus();

        $this->assertFalse($status['canViewDetails']);
        $this->assertNull($status['latestComment']);
        $this->assertSame([], $status['history']);
    }

    public function testArchivedPagesOfferNoWorkflowToStart(): void
    {
        $this->page->doArchive();
        $archived = Versioned::get_including_deleted(ApprovalTestPage::class)->byID($this->page->ID);

        $this->assertSame([], $this->service->getPanelData($archived)['availableWorkflows']);
    }

    private function approveBothStages(): void
    {
        $instance = $this->decide($this->startWorkflow($this->page, $this->definition), 'Approve');
        $this->decide($instance, 'Approve');
    }

    /**
     * A third way out of the last review, added on the Main tab, that leads
     * to a notify step and so neither approves nor rejects.
     */
    private function addEscalationToLastReview(): void
    {
        $review = $this->definition->Actions()->sort('Sort')->offsetGet(1);
        $notify = NotifyUsersWorkflowAction::create([
            'Title' => 'Notify the editor',
            'WorkflowDefID' => $this->definition->ID,
            'Sort' => 50,
        ]);
        $notify->write();
        WorkflowTransition::create([
            'Title' => 'Escalate',
            'ActionID' => $review->ID,
            'NextActionID' => $notify->ID,
        ])->write();
    }

    /**
     * Every transition the panel offers, forward or back.
     *
     * @param array<string, mixed> $status
     * @return array<string, bool> Title => whether it is styled as a rejection.
     */
    private function offeredTransitions(array $status): array
    {
        return array_column(
            array_merge($status['nextTransitions'], $status['backTransitions']),
            'isRejection',
            'title'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function panelStatus(): array
    {
        return $this->service->getStatusForTarget((int)$this->page->ID, ApprovalTestPage::class);
    }
}
