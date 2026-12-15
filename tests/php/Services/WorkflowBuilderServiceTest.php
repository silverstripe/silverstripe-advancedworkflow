<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use Symbiote\AdvancedWorkflow\Actions\AssignUsersToWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\CancelWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\PublishItemWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\SimpleApprovalWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowBuilderServiceTest\CustomNotifyAction;

/**
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowBuilderServiceTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        CustomNotifyAction::class,
    ];

    private WorkflowBuilderService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new WorkflowBuilderService();
    }

    public function testSaveDefinitionCreatesNewDefinition(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Test Workflow',
            'steps' => [
                ['id' => 'step-1', 'title' => 'Review', 'type' => 'approval', 'branches' => []],
                ['id' => 'step-2', 'title' => 'Publish', 'type' => 'publish', 'branches' => []],
            ],
        ]);

        $this->assertGreaterThan(0, $result['id']);

        $definition = WorkflowDefinition::get()->byID($result['id']);
        $this->assertSame('Test Workflow', $definition->Title);
        $this->assertCount(2, $definition->Actions());
    }

    /**
     * Each step must persist as its real, executable WorkflowAction subclass —
     * not a bare base WorkflowAction (which would be a no-op at runtime).
     */
    public function testStepsPersistAsRealSubclasses(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Typed',
            'steps' => [
                ['id' => 'a', 'title' => 'Assign', 'type' => 'assign', 'branches' => []],
                ['id' => 'n', 'title' => 'Notify', 'type' => 'notification', 'branches' => []],
                ['id' => 'r', 'title' => 'Review', 'type' => 'approval', 'branches' => []],
                ['id' => 'p', 'title' => 'Publish', 'type' => 'publish', 'branches' => []],
                ['id' => 'c', 'title' => 'Cancel', 'type' => 'cancel', 'branches' => []],
            ],
        ]);

        // column() returns values in Sort order, indexed by position (not by
        // the Sort value itself), so it's robust to the 1-based Sort numbering.
        $classes = WorkflowDefinition::get()->byID($result['id'])->Actions()->sort('Sort')->column('ClassName');

        $this->assertSame(AssignUsersToWorkflowAction::class, $classes[0]);
        $this->assertSame(NotifyUsersWorkflowAction::class, $classes[1]);
        $this->assertSame(SimpleApprovalWorkflowAction::class, $classes[2]);
        $this->assertSame(PublishItemWorkflowAction::class, $classes[3]);
        $this->assertSame(CancelWorkflowAction::class, $classes[4]);
    }

    /**
     * Regression: WorkflowAction::onBeforeWrite auto-assigns MAX(Sort)+1 when
     * Sort is falsy (0). Saving must use 1-based Sort so step order is stable
     * across repeated saves and never collapses to a table-wide max.
     */
    public function testSavePreservesStepOrderAcrossRepeatedSaves(): void
    {
        // Seed unrelated actions so a table-wide MAX(Sort) is large.
        $other = WorkflowDefinition::create(['Title' => 'Other']);
        $other->write();
        $noise = SimpleApprovalWorkflowAction::create(['Title' => 'Noise', 'Sort' => 50]);
        $noise->WorkflowDefID = $other->ID;
        $noise->write();

        $data = [
            'title' => 'Ordered',
            'steps' => [
                ['id' => 'a', 'title' => 'First', 'type' => 'assign', 'branches' => []],
                ['id' => 'b', 'title' => 'Second', 'type' => 'notification', 'branches' => []],
                ['id' => 'c', 'title' => 'Third', 'type' => 'approval', 'branches' => []],
            ],
        ];

        $first = $this->saveDefinition($data);
        $definitionId = $first['id'];

        // Re-save what the builder would send back after a reload, twice.
        for ($i = 0; $i < 2; $i++) {
            $this->saveDefinition($this->service->loadDefinition($definitionId));
        }

        $actions = WorkflowDefinition::get()->byID($definitionId)->Actions()->sort('Sort');
        $this->assertSame(['First', 'Second', 'Third'], $actions->column('Title'));
        $this->assertGreaterThanOrEqual(1, (int)$actions->min('Sort'), 'Sort must never be 0');
    }

    public function testSaveDefinitionCreatesBranchTransitions(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Transition Test',
            'steps' => [
                ['id' => 'a', 'title' => 'Start', 'type' => 'notification', 'branches' => []],
                [
                    'id' => 'b',
                    'title' => 'Review',
                    'type' => 'approval',
                    'branches' => [
                        'approve' => ['nextStepId' => 'c'],
                        'reject' => ['nextStepId' => 'a'],
                    ],
                ],
                ['id' => 'c', 'title' => 'Done', 'type' => 'publish', 'branches' => []],
            ],
        ]);

        $review = WorkflowDefinition::get()->byID($result['id'])->Actions()->sort('Sort')->offsetGet(1);
        $titles = $review->Transitions()->column('Title');

        $this->assertCount(2, $review->Transitions());
        $this->assertContains('Approve', $titles);
        $this->assertContains('Reject', $titles);
    }

    /**
     * Saving must update actions in place, never delete-and-recreate — so
     * action identity (ID) is stable across saves.
     */
    public function testSaveIsNonDestructiveOfActionIdentity(): void
    {
        $create = $this->saveDefinition([
            'title' => 'Identity',
            'steps' => [['id' => 'a', 'title' => 'Review', 'type' => 'approval', 'branches' => []]],
        ]);

        $definitionId = $create['id'];
        $originalId = (int)WorkflowDefinition::get()->byID($definitionId)->Actions()->first()->ID;

        // Reload as the builder would, then save again unchanged.
        $loaded = $this->service->loadDefinition($definitionId);
        $this->saveDefinition($loaded);

        $actions = WorkflowDefinition::get()->byID($definitionId)->Actions();
        $this->assertCount(1, $actions);
        $this->assertSame($originalId, (int)$actions->first()->ID, 'Action should be updated in place, not recreated');
    }

    /**
     * Config the builder does not itself edit (e.g. an email template authored
     * in the legacy editor) must survive a builder save.
     */
    public function testSavePreservesUntouchedActionConfig(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Preserve']);
        $definition->write();

        $notify = NotifyUsersWorkflowAction::create();
        $notify->Title = 'Notify';
        $notify->EmailSubject = 'Original subject';
        $notify->EmailTemplate = 'Original body';
        $notify->Sort = 0;
        $notify->WorkflowDefID = $definition->ID;
        $notify->write();

        // Builder saves the step back WITHOUT any email config in its payload.
        $this->saveDefinition([
            'id' => $definition->ID,
            'title' => 'Preserve',
            'steps' => [['id' => (string)$notify->ID, 'title' => 'Notify', 'type' => 'notification', 'branches' => []]],
        ]);

        $reloaded = NotifyUsersWorkflowAction::get()->byID($notify->ID);
        $this->assertSame('Original subject', $reloaded->EmailSubject);
        $this->assertSame('Original body', $reloaded->EmailTemplate);
    }

    public function testUnchangedSaveKeepsPlainWorkflowActionClass(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Plain']);
        $definition->write();
        $action = WorkflowAction::create(['Title' => 'Plain step', 'WorkflowDefID' => $definition->ID, 'Sort' => 1]);
        $action->write();

        $this->saveDefinition($this->service->loadDefinition((int)$definition->ID));

        $this->assertSame(WorkflowAction::class, WorkflowAction::get()->byID($action->ID)->ClassName);
    }

    public function testUnchangedSaveKeepsCustomActionClassAndData(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Custom']);
        $definition->write();
        $action = CustomNotifyAction::create([
            'Title' => 'Notify team',
            'Channel' => 'editorial',
            'WorkflowDefID' => $definition->ID,
            'Sort' => 1,
        ]);
        $action->write();

        $this->saveDefinition($this->service->loadDefinition((int)$definition->ID));

        $reloaded = WorkflowAction::get()->byID($action->ID);
        $this->assertInstanceOf(CustomNotifyAction::class, $reloaded);
        $this->assertSame('editorial', $reloaded->Channel);
    }

    public function testChangingTypeOfCustomActionConvertsIt(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Custom']);
        $definition->write();
        $action = CustomNotifyAction::create(['Title' => 'Notify', 'WorkflowDefID' => $definition->ID, 'Sort' => 1]);
        $action->write();

        $this->saveDefinition([
            'id' => $definition->ID,
            'title' => 'Custom',
            'steps' => [['id' => (string)$action->ID, 'title' => 'Notify', 'type' => 'publish', 'branches' => []]],
        ]);

        $this->assertInstanceOf(PublishItemWorkflowAction::class, WorkflowAction::get()->byID($action->ID));
    }

    /**
     * Changing a step's type converts the underlying record's class in place,
     * keeping the same ID.
     */
    public function testChangingStepTypeConvertsActionClass(): void
    {
        $create = $this->saveDefinition([
            'title' => 'Convert',
            'steps' => [['id' => 'a', 'title' => 'Step', 'type' => 'approval', 'branches' => []]],
        ]);

        $definitionId = $create['id'];
        $actionId = (int)WorkflowDefinition::get()->byID($definitionId)->Actions()->first()->ID;

        $this->saveDefinition([
            'id' => $definitionId,
            'title' => 'Convert',
            'steps' => [['id' => (string)$actionId, 'title' => 'Step', 'type' => 'publish', 'branches' => []]],
        ]);

        $action = WorkflowAction::get()->byID($actionId);
        $this->assertInstanceOf(PublishItemWorkflowAction::class, $action);
        $this->assertSame($actionId, (int)$action->ID);
    }

    public function testAssignStepPersistsGroupsAndUsers(): void
    {
        $group = Group::create(['Title' => 'Reviewers']);
        $group->write();
        $member = Member::create(['Email' => 'reviewer@example.com']);
        $member->write();

        $create = $this->saveDefinition([
            'title' => 'Assign',
            'steps' => [[
                'id' => 'a',
                'title' => 'Assign',
                'type' => 'assign',
                'branches' => [],
                'config' => [
                    'groupIds' => [$group->ID],
                    'userIds' => [$member->ID],
                    'assignInitiator' => true,
                ],
            ]],
        ]);

        /** @var AssignUsersToWorkflowAction $action */
        $action = WorkflowDefinition::get()->byID($create['id'])->Actions()->first();
        $this->assertTrue($action->Groups()->filter('ID', $group->ID)->exists(), 'group assigned');
        $this->assertTrue($action->Users()->filter('ID', $member->ID)->exists(), 'user assigned');
        $this->assertTrue((bool)$action->AssignInitiator);

        // And it round-trips through load (IDs are ints in the contract).
        $loaded = $this->service->loadDefinition($create['id']);
        $this->assertContains((int)$group->ID, $loaded['steps'][0]['config']['groupIds']);
    }

    public function testNotificationConfigPersistsAndRoundTrips(): void
    {
        $create = $this->saveDefinition([
            'title' => 'Notify config',
            'steps' => [[
                'id' => 'n',
                'title' => 'Notify',
                'type' => 'notification',
                'branches' => [],
                'config' => [
                    'emailSubject' => 'Please review $Title',
                    'emailFrom' => 'cms@example.com',
                    'emailTemplate' => 'Hello',
                ],
            ]],
        ]);

        /** @var NotifyUsersWorkflowAction $action */
        $action = WorkflowDefinition::get()->byID($create['id'])->Actions()->first();
        $this->assertSame('Please review $Title', $action->EmailSubject);
        $this->assertSame('cms@example.com', $action->EmailFrom);

        $loaded = $this->service->loadDefinition($create['id']);
        $this->assertSame('Please review $Title', $loaded['steps'][0]['config']['emailSubject']);
    }

    /**
     * An existing transition's config (Type, restrictions) is preserved across a
     * branches-based save because transitions are matched by title, not recreated.
     */
    public function testExistingTransitionConfigPreservedByTitleMatch(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Trans preserve']);
        $definition->write();

        $review = SimpleApprovalWorkflowAction::create(['Title' => 'Review', 'Sort' => 0]);
        $review->WorkflowDefID = $definition->ID;
        $review->write();

        $publish = PublishItemWorkflowAction::create(['Title' => 'Publish', 'Sort' => 1]);
        $publish->WorkflowDefID = $definition->ID;
        $publish->write();

        $transition = WorkflowTransition::create(['Title' => 'Approve', 'Type' => 'Passive']);
        $transition->ActionID = $review->ID;
        $transition->NextActionID = $publish->ID;
        $transition->write();
        $transitionId = (int)$transition->ID;

        $this->saveDefinition([
            'id' => $definition->ID,
            'title' => 'Trans preserve',
            'steps' => [
                [
                    'id' => (string)$review->ID,
                    'title' => 'Review',
                    'type' => 'approval',
                    'branches' => ['approve' => ['nextStepId' => (string)$publish->ID]],
                ],
                ['id' => (string)$publish->ID, 'title' => 'Publish', 'type' => 'publish', 'branches' => []],
            ],
        ]);

        $reloaded = WorkflowTransition::get()->byID($transitionId);
        $this->assertNotNull($reloaded, 'Transition should be reused, not deleted and recreated');
        $this->assertSame('Passive', $reloaded->Type, 'Transition Type must be preserved');
    }

    public function testRemovedStepAndItsTransitionsAreDeleted(): void
    {
        $create = $this->saveDefinition([
            'title' => 'Removal',
            'steps' => [
                [
                    'id' => 'a',
                    'title' => 'Review',
                    'type' => 'approval',
                    'branches' => ['approve' => ['nextStepId' => 'b']],
                ],
                ['id' => 'b', 'title' => 'Publish', 'type' => 'publish', 'branches' => []],
            ],
        ]);

        $definitionId = $create['id'];
        $transitionCountBefore = WorkflowTransition::get()->count();
        $this->assertGreaterThan(0, $transitionCountBefore);

        $loaded = $this->service->loadDefinition($definitionId);
        // Keep only the first step.
        $loaded['steps'] = [array_merge($loaded['steps'][0], ['branches' => [], 'transitions' => []])];
        $this->saveDefinition($loaded);

        $this->assertCount(1, WorkflowDefinition::get()->byID($definitionId)->Actions());
        $this->assertSame(0, WorkflowTransition::get()->count(), 'Orphaned transitions must be deleted');
    }

    public function testSaveDefinitionWithNoSteps(): void
    {
        $result = $this->saveDefinition(['title' => 'Empty', 'steps' => []]);

        $this->assertCount(0, WorkflowDefinition::get()->byID($result['id'])->Actions());
    }

    public function testSaveDefinitionIgnoresInvalidBranchTarget(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Bad Branch',
            'steps' => [[
                'id' => 'a',
                'title' => 'Step',
                'type' => 'approval',
                'branches' => ['approve' => ['nextStepId' => 'nonexistent']],
            ]],
        ]);

        $action = WorkflowDefinition::get()->byID($result['id'])->Actions()->first();
        $this->assertCount(0, $action->Transitions());
    }

    public function testLoadDefinitionReturnsNull(): void
    {
        $this->assertNull($this->service->loadDefinition(99999));
    }

    public function testLoadDefinitionReturnsTypedSteps(): void
    {
        $create = $this->saveDefinition([
            'title' => 'Loadable',
            'steps' => [
                [
                    'id' => 'a',
                    'title' => 'Review',
                    'type' => 'approval',
                    'branches' => ['approve' => ['nextStepId' => 'b']],
                ],
                ['id' => 'b', 'title' => 'Publish', 'type' => 'publish', 'branches' => []],
            ],
        ]);

        $loaded = $this->service->loadDefinition($create['id']);

        $this->assertSame('Loadable', $loaded['title']);
        $this->assertCount(2, $loaded['steps']);
        $this->assertSame('approval', $loaded['steps'][0]['type']);
        $this->assertSame('publish', $loaded['steps'][1]['type']);
        $this->assertArrayHasKey('approve', $loaded['steps'][0]['branches']);
    }

    public function testEndStepPersistsAsPlainWorkflowActionAndRoundTrips(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Ends',
            'steps' => [
                [
                    'id' => 'r',
                    'title' => 'Review',
                    'type' => 'approval',
                    'transitions' => [
                        ['title' => 'Approve', 'nextStepId' => 'e'],
                        ['title' => 'Reject', 'nextStepId' => 'c'],
                    ],
                ],
                ['id' => 'e', 'title' => 'Approved', 'type' => 'end', 'transitions' => []],
                ['id' => 'c', 'title' => 'Reject changes', 'type' => 'cancel', 'transitions' => []],
            ],
        ]);

        $actions = WorkflowDefinition::get()->byID($result['id'])->Actions()->sort('Sort');
        $this->assertSame(WorkflowAction::class, $actions->find('Title', 'Approved')->ClassName);
        $this->assertCount(2, $actions->find('Title', 'Review')->Transitions());

        $loaded = $this->service->loadDefinition($result['id']);
        $this->assertSame('end', $loaded['steps'][1]['type']);
    }

    public function testRevisionIsEmptyForDefinitionWithoutSteps(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Empty']);
        $definition->write();

        $this->assertSame('', $this->service->getRevision($definition));
        $this->assertTrue($this->service->isCurrentRevision($definition, ''));
    }

    public function testRevisionIsStableUntilStepsChangeElsewhere(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Revisioned',
            'steps' => [['id' => 'r', 'title' => 'Review', 'type' => 'approval', 'transitions' => []]],
        ]);
        $definition = WorkflowDefinition::get()->byID($result['id']);
        $revision = $this->service->loadDefinition($result['id'])['revision'];

        $this->assertNotSame('', $revision);
        $this->assertTrue($this->service->isCurrentRevision($definition, $revision));

        $notify = NotifyUsersWorkflowAction::create(['Title' => 'Notify author', 'Sort' => 2]);
        $notify->WorkflowDefID = $definition->ID;
        $notify->write();

        $this->assertFalse($this->service->isCurrentRevision($definition, $revision));
    }

    public function testRevisionChangesWhenTransitionIsAddedElsewhere(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Revisioned',
            'steps' => [
                ['id' => 'r', 'title' => 'Review', 'type' => 'approval', 'transitions' => []],
                ['id' => 'n', 'title' => 'Notify', 'type' => 'notification', 'transitions' => []],
            ],
        ]);
        $definition = WorkflowDefinition::get()->byID($result['id']);
        $revision = $this->service->getRevision($definition);
        $actions = $definition->Actions()->sort('Sort');

        WorkflowTransition::create([
            'Title' => 'Approve',
            'ActionID' => $actions->first()->ID,
            'NextActionID' => $actions->last()->ID,
        ])->write();

        $this->assertFalse($this->service->isCurrentRevision($definition, $revision));
    }

    public function testRevisionChangesWhenAssigneesChangeElsewhere(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Assigned',
            'steps' => [['id' => 'a', 'title' => 'Assign', 'type' => 'assign', 'transitions' => []]],
        ]);
        $definition = WorkflowDefinition::get()->byID($result['id']);
        $revision = $this->service->getRevision($definition);
        $group = Group::create(['Title' => 'Reviewers']);
        $group->write();

        $definition->Actions()->first()->Groups()->add($group);

        $this->assertFalse($this->service->isCurrentRevision($definition, $revision));
    }

    public function testRevisionMismatchesTamperedValue(): void
    {
        $result = $this->saveDefinition([
            'title' => 'Revisioned',
            'steps' => [['id' => 'r', 'title' => 'Review', 'type' => 'approval', 'transitions' => []]],
        ]);

        $this->assertFalse($this->service->isCurrentRevision(WorkflowDefinition::get()->byID($result['id']), 'nope'));
    }

    /**
     * Save builder steps the way the definition's edit form does, creating
     * the definition first when the payload names none.
     *
     * @param array<string, mixed> $data
     * @return array{id: int}
     */
    private function saveDefinition(array $data): array
    {
        $definition = WorkflowDefinition::get()->byID((int)($data['id'] ?? 0));

        if (!$definition instanceof WorkflowDefinition) {
            $definition = WorkflowDefinition::create(['Title' => $data['title'] ?? 'Untitled']);
            $definition->write();
        }

        $this->service->saveSteps($definition, $data['steps'] ?? []);

        return ['id' => (int)$definition->ID];
    }
}
