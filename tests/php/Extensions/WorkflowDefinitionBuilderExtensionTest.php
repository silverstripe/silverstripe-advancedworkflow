<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Extensions;

use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\HiddenField;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\Extensions\WorkflowDefinitionBuilderExtension;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;

class WorkflowDefinitionBuilderExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testBuilderIsOfferedForUnsavedDefinitions(): void
    {
        $fields = WorkflowDefinition::create()->getCMSFields();

        $this->assertNotNull($fields->fieldByName('Root.VisualBuilder.WorkflowBuilderPanel'));
        $this->assertInstanceOf(
            HiddenField::class,
            $fields->dataFieldByName(WorkflowDefinitionBuilderExtension::STATE_FIELD)
        );
    }

    public function testWritingWithoutBuilderStateLeavesStepsAlone(): void
    {
        $definition = $this->createDefinitionWithStep('Hand built');

        $definition->Title = 'Renamed';
        $definition->write();

        $this->assertSame(['Hand built'], $definition->Actions()->column('Title'));
    }

    public function testBuilderStateIsSavedWithTheDefinition(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'New']);
        $definition->setField(WorkflowDefinitionBuilderExtension::STATE_FIELD, $this->state('', [
            ['id' => 'new-a', 'title' => 'Review', 'type' => 'approval', 'transitions' => []],
        ]));
        $definition->write();

        $this->assertSame(['Review'], $definition->Actions()->column('Title'));
    }

    public function testCurrentRevisionReplacesSteps(): void
    {
        $definition = $this->createDefinitionWithStep('Old');
        $loaded = WorkflowBuilderService::singleton()->loadDefinition((int)$definition->ID);
        // Freshly loaded, so the builder state is its only change.
        $definition = WorkflowDefinition::get()->byID($definition->ID);
        $steps = $loaded['steps'];
        $steps[0]['title'] = 'New';

        $definition->setField(
            WorkflowDefinitionBuilderExtension::STATE_FIELD,
            $this->state($loaded['revision'], $steps)
        );
        $definition->write();

        $this->assertSame(['New'], $definition->Actions()->column('Title'));
    }

    public function testStaleRevisionIsRefusedAndKeepsStepsAddedElsewhere(): void
    {
        $definition = $this->createDefinitionWithStep('Review');
        $loaded = WorkflowBuilderService::singleton()->loadDefinition((int)$definition->ID);

        $notify = NotifyUsersWorkflowAction::create(['Title' => 'Notify author', 'Sort' => 2]);
        $notify->WorkflowDefID = $definition->ID;
        $notify->write();

        $definition->setField(
            WorkflowDefinitionBuilderExtension::STATE_FIELD,
            $this->state($loaded['revision'], $loaded['steps'])
        );

        try {
            $definition->write();
            $this->fail('A stale builder state must not be saved');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('changed elsewhere', $exception->getMessage());
        }

        $this->assertSame(['Review', 'Notify author'], $definition->Actions()->sort('Sort')->column('Title'));
    }

    public function testUnreadableBuilderStateIsRefused(): void
    {
        $definition = $this->createDefinitionWithStep('Review');
        $definition->setField(WorkflowDefinitionBuilderExtension::STATE_FIELD, '{not json');

        $this->expectException(ValidationException::class);
        $definition->write();
    }

    public function testBuilderStateWithoutStepsIsRefused(): void
    {
        $definition = $this->createDefinitionWithStep('Review');
        $definition->setField(WorkflowDefinitionBuilderExtension::STATE_FIELD, '{"revision":""}');

        $this->expectException(ValidationException::class);
        $definition->write();
    }

    private function createDefinitionWithStep(string $title): WorkflowDefinition
    {
        // A set Sort keeps onBeforeWrite() from changing it, so a write with
        // nothing else to save is skipped as it is in the CMS.
        $definition = WorkflowDefinition::create(['Title' => 'Workflow', 'Sort' => 1]);
        $definition->write();
        WorkflowBuilderService::singleton()->saveSteps($definition, [
            ['id' => 'new-a', 'title' => $title, 'type' => 'approval', 'transitions' => []],
        ]);

        return $definition;
    }

    /**
     * @param array<int, array<string, mixed>> $steps
     */
    private function state(string $revision, array $steps): string
    {
        return (string)json_encode(['revision' => $revision, 'steps' => $steps]);
    }
}
