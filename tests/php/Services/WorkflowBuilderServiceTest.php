<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use LogicException;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use Symbiote\AdvancedWorkflow\Actions\AssignUsersToWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\CancelWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\PublishItemWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\SimpleApprovalWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;
use Symbiote\AdvancedWorkflow\Tests\BuildsWorkflows;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestBlock;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestPage;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowBuilderServiceTest\CustomNotifyAction;

/**
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowBuilderServiceTest extends SapphireTest
{
    use BuildsWorkflows;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        CustomNotifyAction::class,
        ApprovalTestPage::class,
        ApprovalTestBlock::class,
    ];

    private WorkflowBuilderService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInWithPermission('ADMIN');
        Config::modify()->set(Email::class, 'admin_email', 'site@example.com');
        $this->service = WorkflowBuilderService::create();
    }

    public function testStepsPersistAsRealSubclassesInOrder(): void
    {
        $definition = $this->saveNew([
            $this->builderStep('a', 'Assign', 'assign', [$this->builderTransition('n')]),
            $this->builderStep('n', 'Notify', 'notification', [$this->builderTransition('r')]),
            $this->reviewStep('r', 'Review', 'p', 'c'),
            $this->builderStep('p', 'Publish', 'publish'),
            $this->builderStep('c', 'Cancel', 'cancel'),
        ]);

        $this->assertSame([
            AssignUsersToWorkflowAction::class,
            NotifyUsersWorkflowAction::class,
            SimpleApprovalWorkflowAction::class,
            PublishItemWorkflowAction::class,
            CancelWorkflowAction::class,
        ], $definition->Actions()->sort('Sort')->column('ClassName'));
    }

    public function testRepeatedSavesKeepStepOrder(): void
    {
        $definition = $this->createStagedDefinition(['First', 'Second']);

        $this->service->saveSteps($definition, $this->service->loadDefinition((int)$definition->ID)['steps']);
        $this->service->saveSteps($definition, $this->service->loadDefinition((int)$definition->ID)['steps']);

        $this->assertSame(
            ['First', 'Second', 'Approved', 'Reject changes'],
            $definition->Actions()->sort('Sort')->column('Title')
        );
    }

    public function testTransitionsAreSavedWithTheirDecision(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $review = $definition->Actions()->find('Title', 'Review');

        $this->assertSame([
            'Approve' => WorkflowTransitionDecision::Approve->value,
            'Reject' => WorkflowTransitionDecision::Reject->value,
        ], array_map('intval', $review->Transitions()->map('Title', 'Decision')->toArray()));
    }

    public function testSavingKeepsStepsAndTransitionsInPlace(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $actionIds = $definition->Actions()->sort('ID')->column('ID');
        $transitionIds = WorkflowTransition::get()->sort('ID')->column('ID');

        $this->service->saveSteps($definition, $this->service->loadDefinition((int)$definition->ID)['steps']);

        $this->assertSame($actionIds, $definition->Actions()->sort('ID')->column('ID'));
        $this->assertSame($transitionIds, WorkflowTransition::get()->sort('ID')->column('ID'));
    }

    public function testConfigTheBuilderDoesNotSendIsKept(): void
    {
        $definition = $this->createStoredDefinition([NotifyUsersWorkflowAction::class => 'Notify']);
        $notify = NotifyUsersWorkflowAction::get()->filter('WorkflowDefID', $definition->ID)->first();
        $notify->update(['EmailSubject' => 'Original subject', 'EmailTemplate' => 'Original body'])->write();

        $steps = $this->service->loadDefinition((int)$definition->ID)['steps'];
        unset($steps[0]['config']['emailSubject'], $steps[0]['config']['emailTemplate']);
        $this->service->saveSteps($definition, $steps);

        $reloaded = NotifyUsersWorkflowAction::get()->byID($notify->ID);
        $this->assertSame('Original subject', $reloaded->EmailSubject);
        $this->assertSame('Original body', $reloaded->EmailTemplate);
    }

    public function testUnchangedSaveKeepsPlainAndCustomActionClasses(): void
    {
        $definition = $this->createStoredDefinition([
            WorkflowAction::class => 'Plain step',
            CustomNotifyAction::class => 'Notify team',
        ]);
        CustomNotifyAction::get()->first()->update(['Channel' => 'editorial'])->write();

        $this->service->saveSteps($definition, $this->service->loadDefinition((int)$definition->ID)['steps']);

        $this->assertSame(WorkflowAction::class, WorkflowAction::get()->find('Title', 'Plain step')->ClassName);
        $custom = WorkflowAction::get()->find('Title', 'Notify team');
        $this->assertInstanceOf(CustomNotifyAction::class, $custom);
        $this->assertSame('editorial', $custom->Channel);
    }

    public function testChangingAStepTypeConvertsItsClassInPlace(): void
    {
        $definition = $this->createStoredDefinition([CustomNotifyAction::class => 'Notify']);
        $custom = CustomNotifyAction::get()->first();

        $steps = $this->service->loadDefinition((int)$definition->ID)['steps'];
        $steps[0]['type'] = 'publish';
        $this->service->saveSteps($definition, $steps);

        $this->assertInstanceOf(PublishItemWorkflowAction::class, WorkflowAction::get()->byID($custom->ID));
    }

    public function testAssignStepKeepsCmsAssigneesAndDropsOthers(): void
    {
        $editors = $this->createGroupWithPermission('Editors', 'CMS_ACCESS_CMSMain');
        $editor = $this->createMemberInGroup('editor@example.com', $editors);
        $visitors = Group::create(['Title' => 'Visitors']);
        $visitors->write();
        $visitor = $this->createMemberInGroup('visitor@example.com', $visitors);

        $definition = $this->saveNew([
            $this->builderStep('a', 'Assign', 'assign', [$this->builderTransition('new-review-0')], [
                'userIds' => [$editor->ID, $visitor->ID],
                'groupIds' => [$editors->ID, $visitors->ID],
            ]),
            ...$this->stagedSteps(['Review']),
        ]);

        $assign = AssignUsersToWorkflowAction::get()->filter('WorkflowDefID', $definition->ID)->first();
        $this->assertSame([(int)$editor->ID], array_map('intval', $assign->Users()->column('ID')));
        $this->assertSame([(int)$editors->ID], array_map('intval', $assign->Groups()->column('ID')));
    }

    public function testExistingNonCmsAssigneesSurviveASave(): void
    {
        $visitors = Group::create(['Title' => 'Visitors']);
        $visitors->write();
        $definition = $this->createStoredDefinition([AssignUsersToWorkflowAction::class => 'Assign']);
        $assign = AssignUsersToWorkflowAction::get()->first();
        $assign->Groups()->add($visitors);

        $this->service->saveSteps($definition, $this->service->loadDefinition((int)$definition->ID)['steps']);

        $this->assertSame([(int)$visitors->ID], array_map('intval', $assign->Groups()->column('ID')));
    }

    public function testNotificationConfigRoundTrips(): void
    {
        $definition = $this->saveNew([
            $this->builderStep('n', 'Notify', 'notification', [$this->builderTransition('new-review-0')], [
                'emailSubject' => 'Please review',
                'emailFrom' => 'editor@example.com',
                'emailTemplate' => 'Hello',
            ]),
            ...$this->stagedSteps(['Review']),
        ]);

        $config = $this->service->loadDefinition((int)$definition->ID)['steps'][0]['config'];

        $this->assertSame('Please review', $config['emailSubject']);
        $this->assertSame('editor@example.com', $config['emailFrom']);
        $this->assertSame('Hello', $config['emailTemplate']);
    }

    public function testTransitionRestrictionsAreKeptWhenMatchedById(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $approve = WorkflowTransition::get()->find('Title', 'Approve');
        $member = Member::create(['Email' => 'restricted@example.com']);
        $member->write();
        $approve->Users()->add($member);

        $steps = $this->service->loadDefinition((int)$definition->ID)['steps'];
        unset($steps[0]['transitions'][0]['userIds']);
        $this->service->saveSteps($definition, $steps);

        $this->assertSame([(int)$member->ID], array_map('intval', $approve->Users()->column('ID')));
    }

    public function testTransitionsSharingATitleAreSavedSeparately(): void
    {
        $steps = $this->stagedSteps(['Review']);
        $steps[0]['transitions'][0]['title'] = 'Decide';
        $steps[0]['transitions'][1]['title'] = 'Decide';

        $definition = $this->saveNew($steps);
        $review = $definition->Actions()->find('Title', 'Review');

        $this->assertSame(2, $review->Transitions()->filter('Title', 'Decide')->count());
        $this->assertCount(2, array_unique($review->Transitions()->column('NextActionID')));
    }

    public function testRemovedStepAndItsTransitionsAreDeleted(): void
    {
        $definition = $this->createStagedDefinition(['First', 'Second']);
        $loaded = $this->service->loadDefinition((int)$definition->ID)['steps'];
        $first = $loaded[0];
        $first['transitions'][0]['nextStepId'] = $loaded[2]['id'];

        $this->service->saveSteps($definition, [$first, $loaded[2], $loaded[3]]);

        $this->assertSame(
            ['First', 'Approved', 'Reject changes'],
            $definition->Actions()->sort('Sort')->column('Title')
        );
        $this->assertSame(2, WorkflowTransition::get()->count());
    }

    public function testInvalidStepsAreRefusedWithoutChangingAnything(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $before = $definition->Actions()->column('ID');
        $invalid = [
            'unknown target' => fn (array $steps): array => $this->withTransition($steps, 'nextStepId', 'missing'),
            'unknown decision' => fn (array $steps): array => $this->withTransition($steps, 'decision', 'maybe'),
            'unknown transition type' => fn (array $steps): array => $this->withTransition(
                $steps,
                'transitionType',
                'Sideways'
            ),
            'unknown step type' => fn (array $steps): array => array_replace(
                $steps,
                [0 => ['type' => 'teleport'] + $steps[0]]
            ),
            'duplicate step id' => fn (array $steps): array => [...$steps, $steps[0]],
        ];

        foreach ($invalid as $case => $break) {
            $steps = $break($this->service->loadDefinition((int)$definition->ID)['steps']);

            $this->assertNotEmpty($this->service->validateSteps($definition, $steps), $case);

            try {
                $this->service->saveSteps($definition, $steps);
                $this->fail('Saving should have been refused: ' . $case);
            } catch (LogicException) {
                $this->assertSame($before, $definition->Actions()->column('ID'), $case);
            }
        }
    }

    public function testWorkflowThatEndsAtItsFirstStepIsRefused(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Ends at once']);
        $definition->write();
        $steps = $this->stagedSteps(['Review']);

        $errors = $this->service->validateSteps($definition, [$steps[1], $steps[0], $steps[2]]);

        $this->assertContains('The workflow\'s first step ends it, so nobody would review the content.', $errors);
    }

    public function testWorkflowWithoutAReviewIsRefused(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'No review']);
        $definition->write();

        $errors = $this->service->validateSteps($definition, [
            $this->builderStep('n', 'Notify', 'notification', [$this->builderTransition('e')]),
            $this->builderStep('e', 'Approved', 'end'),
        ]);

        $this->assertContains('The workflow needs at least one review stage.', $errors);
    }

    public function testRejectionThatLeadsBackIntoTheApprovalPathIsRefused(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Send back']);
        $definition->write();

        $errors = $this->service->validateSteps($definition, [
            $this->builderStep('a', 'Assign editors', 'assign', [$this->builderTransition('r')]),
            $this->reviewStep('r', 'Editor review', 'e', 'a'),
            $this->builderStep('e', 'Approved', 'end'),
        ]);

        $this->assertContains('Rejecting leads back into the approval path at "Assign editors".', $errors);
    }

    public function testDefinitionTheBuilderCannotModelIsReadOnly(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $review = $definition->Actions()->find('Title', 'Review');
        $notify = $this->createAction(NotifyUsersWorkflowAction::class, 'Escalate', $definition, 9);
        $this->createTransition('Escalate', $review, $notify);

        $loaded = $this->service->loadDefinition((int)$definition->ID);

        $this->assertFalse($loaded['editable']);
        $this->assertContains('"Review" needs exactly one Approve and one Reject transition.', $loaded['problems']);
        $this->assertSame(
            ['This workflow has steps the visual builder can\'t show, so it can only be changed on the Main tab.'],
            $this->service->validateSteps($definition, $loaded['steps'])
        );
    }

    public function testStockTemplateShapeIsEditable(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Template shape']);
        $definition->write();
        $actions = [];
        $classes = [
            'Apply' => AssignUsersToWorkflowAction::class,
            'Notify' => NotifyUsersWorkflowAction::class,
            'Approval' => SimpleApprovalWorkflowAction::class,
            'Publish' => PublishItemWorkflowAction::class,
            'Reject changes' => CancelWorkflowAction::class,
            'Notify author' => NotifyUsersWorkflowAction::class,
        ];

        foreach ($classes as $title => $class) {
            $actions[$title] = $this->createAction($class, $title, $definition, count($actions) + 1);
        }

        foreach ([['Apply', 'Notify'], ['Notify', 'Approval'], ['Approval', 'Publish'], ['Approval', 'Reject changes'],
            ['Reject changes', 'Notify author']] as [$from, $to]
        ) {
            WorkflowTransition::create([
                'Title' => $to === 'Reject changes' ? 'Reject' : 'Next',
                'ActionID' => $actions[$from]->ID,
                'NextActionID' => $actions[$to]->ID,
            ])->write();
        }

        $loaded = $this->service->loadDefinition((int)$definition->ID);

        $this->assertTrue($loaded['editable'], implode(' ', $loaded['problems']));
        $this->assertSame(['approve', 'reject'], array_column($loaded['steps'][2]['transitions'], 'decision'));
    }

    public function testUsersWithoutDeletePermissionCannotRemoveSteps(): void
    {
        $definition = $this->createStagedDefinition(['First', 'Second']);
        $loaded = $this->service->loadDefinition((int)$definition->ID)['steps'];
        $first = $loaded[0];
        $first['transitions'][0]['nextStepId'] = $loaded[2]['id'];

        $this->logInWithPermission('CREATE_WORKFLOW');

        $this->assertContains(
            'You don\'t have permission to remove "Second".',
            $this->service->validateSteps($definition, [$first, $loaded[2], $loaded[3]])
        );
    }

    public function testUsersWithoutCreatePermissionCannotAddSteps(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $steps = $this->service->loadDefinition((int)$definition->ID)['steps'];
        $assign = $this->builderStep('new-assign', 'Assign', 'assign', [$this->builderTransition($steps[0]['id'])]);
        array_unshift($steps, $assign);

        $this->logInWithPermission('CMS_ACCESS_AdvancedWorkflowAdmin');

        $this->assertContains(
            'You don\'t have permission to add steps to this workflow.',
            $this->service->validateSteps($definition, $steps)
        );
    }

    public function testNotifyStepNeedsASenderWhenTheSiteHasNone(): void
    {
        Config::modify()->set(Email::class, 'admin_email', '');
        $definition = WorkflowDefinition::create(['Title' => 'No sender']);
        $definition->write();
        $steps = [
            $this->builderStep('n', 'Notify reviewers', 'notification', [$this->builderTransition('new-review-0')]),
            ...$this->stagedSteps(['Review']),
        ];

        $this->assertContains(
            'Enter a From address for "Notify reviewers". The site has no default address to send its emails from.',
            $this->service->validateSteps($definition, $steps)
        );

        $steps[0]['config']['emailFrom'] = 'reviews@example.com';
        $this->assertSame([], $this->service->validateSteps($definition, $steps));
        $this->assertTrue($this->service->getBuilderMeta()['requiresSender']);
    }

    public function testStoredNotifyStepWithoutSenderSavesUntilItIsChanged(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Stored without sender']);
        $definition->write();
        $this->service->saveSteps($definition, [
            $this->builderStep('n', 'Notify reviewers', 'notification', [$this->builderTransition('new-review-0')]),
            ...$this->stagedSteps(['Review']),
        ]);
        Config::modify()->set(Email::class, 'admin_email', '');

        $steps = $this->postedSteps((int)$definition->ID);
        $this->assertSame([], $this->service->validateSteps($definition, $steps));

        $steps[0]['config']['emailSubject'] = 'Please review';
        $this->assertContains(
            'Enter a From address for "Notify reviewers". The site has no default address to send its emails from.',
            $this->service->validateSteps($definition, $steps)
        );
    }

    public function testLoadDefinitionCountsWorkflowsWaitingAtEachStep(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $page = ApprovalTestPage::create(['Title' => 'Waiting', 'WorkflowDefinitionID' => $definition->ID]);
        $page->write();
        $this->startWorkflow($page, $definition);

        $counts = array_column($this->service->loadDefinition((int)$definition->ID)['steps'], 'runningCount', 'title');

        $this->assertSame(['Review' => 1, 'Approved' => 0, 'Reject changes' => 0], $counts);
    }

    public function testLoadDefinitionReturnsNullForAMissingDefinition(): void
    {
        $this->assertNull($this->service->loadDefinition(999999));
    }

    public function testNewDefinitionWithoutStepsIsEditable(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'Empty']);
        $definition->write();

        $loaded = $this->service->loadDefinition((int)$definition->ID);

        $this->assertTrue($loaded['editable']);
        $this->assertSame([], $loaded['steps']);
        $this->assertSame('', $loaded['revision']);
    }

    public function testRevisionIsStableUntilStepsChangeElsewhere(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $revision = $this->service->getRevision($definition);

        $this->assertTrue($this->service->isCurrentRevision($definition, $revision));

        $review = $definition->Actions()->find('Title', 'Review');
        $review->Title = 'Renamed on the Main tab';
        $review->write();

        $this->assertFalse($this->service->isCurrentRevision($definition, $revision));
    }

    public function testRevisionChangesWhenADecisionChangesElsewhere(): void
    {
        $definition = $this->createStagedDefinition(['Review']);
        $revision = $this->service->getRevision($definition);

        $approve = WorkflowTransition::get()->find('Title', 'Approve');
        $approve->Decision = WorkflowTransitionDecision::Neither->value;
        $approve->write();

        $this->assertFalse($this->service->isCurrentRevision($definition, $revision));
    }

    public function testRevisionChangesWhenAssigneesChangeElsewhere(): void
    {
        $definition = $this->createStoredDefinition([AssignUsersToWorkflowAction::class => 'Assign']);
        $revision = $this->service->getRevision($definition);
        $group = Group::create(['Title' => 'Reviewers']);
        $group->write();

        AssignUsersToWorkflowAction::get()->first()->Groups()->add($group);

        $this->assertFalse($this->service->isCurrentRevision($definition, $revision));
        $this->assertFalse($this->service->isCurrentRevision($definition, 'tampered'));
    }

    /**
     * @param array<int, array<string, mixed>> $steps
     */
    private function saveNew(array $steps): WorkflowDefinition
    {
        $definition = WorkflowDefinition::create(['Title' => 'Built']);
        $definition->write();
        $this->service->saveSteps($definition, $steps);

        return $definition;
    }

    /**
     * A definition built on the Main tab: the given single-transition steps,
     * then a review that approves to an end step or rejects to a cancel step.
     *
     * @param array<class-string<WorkflowAction>, string> $leadingSteps Class => title.
     */
    private function createStoredDefinition(array $leadingSteps): WorkflowDefinition
    {
        $definition = WorkflowDefinition::create(['Title' => 'Stored']);
        $definition->write();
        $actions = [];

        foreach ($leadingSteps + [SimpleApprovalWorkflowAction::class => 'Review'] as $class => $title) {
            $actions[] = $this->createAction($class, $title, $definition, count($actions) + 1);
        }

        $end = $this->createAction(WorkflowAction::class, 'Approved', $definition, 90);
        $cancel = $this->createAction(CancelWorkflowAction::class, 'Rejected', $definition, 91);

        foreach ($actions as $index => $action) {
            $this->createTransition('Next', $action, $actions[$index + 1] ?? $end);
        }

        $this->createTransition('Reject', end($actions), $cancel);

        return $definition;
    }

    /**
     * @param class-string<WorkflowAction> $class
     */
    private function createAction(
        string $class,
        string $title,
        WorkflowDefinition $definition,
        int $sort
    ): WorkflowAction {
        $action = $class::create(['Title' => $title, 'WorkflowDefID' => $definition->ID, 'Sort' => $sort]);
        $action->write();

        return $action;
    }

    /**
     * A definition's steps as the builder loads them and posts them back unchanged.
     *
     * @return array<int, array<string, mixed>>
     */
    private function postedSteps(int $definitionId): array
    {
        $loaded = json_decode(
            json_encode($this->service->loadDefinition($definitionId)['steps'], JSON_THROW_ON_ERROR),
            true
        );

        return array_map(static fn (array $step): array => [
            'id' => $step['id'],
            'title' => $step['title'],
            'type' => $step['type'],
            'config' => $step['config'],
            'transitions' => $step['transitions'],
        ], $loaded);
    }

    private function createTransition(string $title, WorkflowAction $from, WorkflowAction $to): void
    {
        WorkflowTransition::create(['Title' => $title, 'ActionID' => $from->ID, 'NextActionID' => $to->ID])->write();
    }

    /**
     * @param array<int, array<string, mixed>> $steps
     * @return array<int, array<string, mixed>>
     */
    private function withTransition(array $steps, string $key, string $value): array
    {
        $steps[0]['transitions'][0][$key] = $value;

        return $steps;
    }

    private function createGroupWithPermission(string $title, string $code): Group
    {
        $group = Group::create(['Title' => $title]);
        $group->write();
        Permission::grant($group->ID, $code);

        return $group;
    }

    private function createMemberInGroup(string $email, Group $group): Member
    {
        $member = Member::create(['Email' => $email, 'FirstName' => strtok($email, '@')]);
        $member->write();
        $group->Members()->add($member);

        return $member;
    }
}
