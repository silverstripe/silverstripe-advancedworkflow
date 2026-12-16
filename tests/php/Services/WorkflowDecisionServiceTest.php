<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use SilverStripe\Dev\SapphireTest;
use Symbiote\AdvancedWorkflow\Actions\CancelWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\SimpleApprovalWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\UnpublishItemWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;
use Symbiote\AdvancedWorkflow\Services\WorkflowDecisionService;
use Symbiote\AdvancedWorkflow\Tests\BuildsWorkflows;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestBlock;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestPage;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowStatusServiceTest\HideTransitionExtension;

/**
 * Runs workflows built on the Main tab (no explicit decisions) through the
 * engine and checks how each one ended.
 *
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowDecisionServiceTest extends SapphireTest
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

    private WorkflowDecisionService $service;

    private WorkflowDefinition $definition;

    /**
     * @var array<string, WorkflowAction>
     */
    private array $actions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInWithPermission('ADMIN');
        $this->service = WorkflowDecisionService::create();

        $this->definition = WorkflowDefinition::create(['Title' => 'Main tab review']);
        $this->definition->write();
    }

    public function testApprovingTheReviewApproves(): void
    {
        $this->buildReview();

        $this->assertSame(WorkflowOutcome::Approved, $this->outcomeAfter('Approve'));
    }

    public function testRejectingTheReviewRejects(): void
    {
        $this->buildReview();

        $this->assertSame(WorkflowOutcome::Rejected, $this->outcomeAfter('Reject'));
    }

    public function testEscalatingFromTheReviewIsUndecided(): void
    {
        $this->buildReview();
        $this->addTransition('Review', $this->addAction(NotifyUsersWorkflowAction::class, 'Notify editor'), 'Escalate');

        $this->assertSame(WorkflowOutcome::Undecided, $this->outcomeAfter('Escalate'));
    }

    public function testExplicitlyApprovingEscalationApproves(): void
    {
        $this->buildReview();
        $this->addTransition(
            'Review',
            $this->addAction(NotifyUsersWorkflowAction::class, 'Notify editor'),
            'Escalate',
            WorkflowTransitionDecision::Approve
        );

        $this->assertSame(WorkflowOutcome::Approved, $this->outcomeAfter('Escalate'));
    }

    public function testApprovingAnUnpublishIsNotAnApprovalToPublish(): void
    {
        $this->addAction(WorkflowAction::class, 'Submit');
        $this->addAction(SimpleApprovalWorkflowAction::class, 'Review');
        $unpublish = $this->addAction(UnpublishItemWorkflowAction::class, 'Unpublish');
        $this->addAction(CancelWorkflowAction::class, 'Kept');
        $this->addTransition('Submit', $this->actions['Review'], 'Request removal');
        $this->addTransition('Review', $unpublish, 'Approve removal');
        $this->addTransition('Review', $this->actions['Kept'], 'Keep');
        $this->addTransition('Unpublish', $this->addAction(WorkflowAction::class, 'Done'), 'Next');

        $this->assertSame(WorkflowOutcome::Undecided, $this->outcomeAfter('Approve removal'));
    }

    public function testATransitionTheEngineFollowedByItselfIsNotADecision(): void
    {
        $this->addAction(WorkflowAction::class, 'Submit');
        $this->addAction(SimpleApprovalWorkflowAction::class, 'Review');
        $this->addAction(WorkflowAction::class, 'Done');
        $this->addAction(CancelWorkflowAction::class, 'Rejected');
        $this->addTransition('Submit', $this->actions['Review'], 'Submit for review');
        $this->addTransition('Review', $this->actions['Done'], 'Approve');
        // Hidden by the site, so the engine follows "Approve" without anyone choosing it.
        $this->addTransition('Review', $this->actions['Rejected'], HideTransitionExtension::HIDDEN_TITLE);

        $instance = $this->startWorkflow($this->createPage(), $this->definition);

        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $instance->WorkflowStatus);
        $this->assertSame(WorkflowOutcome::Undecided, $this->service->getOutcome($instance));
        $this->assertSame([], $this->service->getDecisions($instance));
    }

    public function testWorkflowWithoutADecisionIsUndecided(): void
    {
        $notify = $this->addAction(NotifyUsersWorkflowAction::class, 'Notify');
        $this->addTransition('Notify', $this->addAction(WorkflowAction::class, 'Done'), 'Next');

        $instance = $this->startWorkflow($this->createPage(), $this->definition);

        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $instance->WorkflowStatus);
        $this->assertSame(WorkflowOutcome::Undecided, $this->service->getOutcome($instance));
        $this->assertNotNull($notify);
    }

    public function testRunsRecordedWithoutTheirTransitionAreStillRead(): void
    {
        $this->buildReview();
        $instance = $this->startWorkflow($this->createPage(), $this->definition);
        $instance = $this->decide($instance, 'Reject');

        WorkflowActionInstance::get()->filter('WorkflowID', $instance->ID)->each(
            static fn (WorkflowActionInstance $run) => $run->update(['TransitionID' => 0])->write()
        );

        $this->assertSame(WorkflowOutcome::Rejected, $this->service->getOutcome($instance));
        $this->assertSame(
            [WorkflowTransitionDecision::Reject],
            array_column($this->service->getDecisions($instance), 'decision')
        );
    }

    public function testEachRunRecordsTheTransitionItLeftThrough(): void
    {
        $this->buildReview();
        $instance = $this->decide($this->startWorkflow($this->createPage(), $this->definition), 'Approve');

        $review = WorkflowActionInstance::get()->filter([
            'WorkflowID' => $instance->ID,
            'BaseActionID' => $this->actions['Review']->ID,
        ])->first();

        $this->assertSame('Approve', $review->Transition()->Title);
    }

    /**
     * Submit (automatic) → Review, which approves to Done or rejects to a cancel step.
     */
    private function buildReview(): void
    {
        $this->addAction(WorkflowAction::class, 'Submit');
        $this->addAction(SimpleApprovalWorkflowAction::class, 'Review');
        $this->addAction(WorkflowAction::class, 'Done');
        $this->addAction(CancelWorkflowAction::class, 'Rejected');

        $this->addTransition('Submit', $this->actions['Review'], 'Submit for review');
        $this->addTransition('Review', $this->actions['Done'], 'Approve');
        $this->addTransition('Review', $this->actions['Rejected'], 'Reject');
    }

    /**
     * @param class-string<WorkflowAction> $class
     */
    private function addAction(string $class, string $title): WorkflowAction
    {
        $action = $class::create([
            'Title' => $title,
            'WorkflowDefID' => $this->definition->ID,
            'Sort' => count($this->actions) + 1,
        ]);
        $action->write();
        $this->actions[$title] = $action;

        return $action;
    }

    private function addTransition(
        string $from,
        WorkflowAction $to,
        string $title,
        WorkflowTransitionDecision $decision = WorkflowTransitionDecision::Automatic
    ): void {
        WorkflowTransition::create([
            'Title' => $title,
            'ActionID' => $this->actions[$from]->ID,
            'NextActionID' => $to->ID,
            'Decision' => $decision->value,
        ])->write();
    }

    private function outcomeAfter(string $transitionTitle): WorkflowOutcome
    {
        $instance = $this->decide($this->startWorkflow($this->createPage(), $this->definition), $transitionTitle);

        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $instance->WorkflowStatus);
        $this->assertSame($this->service->getOutcome($instance)->value, (int)$instance->Outcome);

        return $this->service->getOutcome($instance);
    }

    private function createPage(): ApprovalTestPage
    {
        $page = ApprovalTestPage::create(['Title' => 'Page', 'WorkflowDefinitionID' => $this->definition->ID]);
        $page->write();

        return $page;
    }
}
