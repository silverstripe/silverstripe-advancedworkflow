<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Extensions;

use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\HiddenField;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\Extensions\WorkflowDefinitionBuilderExtension;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;
use Symbiote\AdvancedWorkflow\Tests\BuildsWorkflows;

class WorkflowDefinitionBuilderExtensionTest extends SapphireTest
{
    use BuildsWorkflows;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInWithPermission('ADMIN');
    }

    public function testBuilderIsOfferedForUnsavedDefinitions(): void
    {
        $fields = WorkflowDefinition::create()->getCMSFields();

        $this->assertNotNull($fields->fieldByName('Root.VisualBuilder.WorkflowBuilderPanel'));
        $this->assertInstanceOf(
            HiddenField::class,
            $fields->dataFieldByName(WorkflowDefinitionBuilderExtension::STATE_FIELD)
        );
    }

    public function testTurningTheBuilderOffRemovesItAndIgnoresItsState(): void
    {
        Config::modify()->set(WorkflowService::class, 'enable_visual_builder', false);
        $fields = WorkflowDefinition::create()->getCMSFields();

        $this->assertNull($fields->fieldByName('Root.VisualBuilder'));
        $this->assertNull($fields->dataFieldByName(WorkflowDefinitionBuilderExtension::STATE_FIELD));

        $definition = $this->createDefinitionWithStep('Hand built');
        $definition->setField(WorkflowDefinitionBuilderExtension::STATE_FIELD, $this->state('', []));
        $definition->write();

        $this->assertSame(['Hand built', 'Approved', 'Reject changes'], $definition->Actions()->column('Title'));
    }

    public function testWritingWithoutBuilderStateLeavesStepsAlone(): void
    {
        $definition = $this->createDefinitionWithStep('Hand built');

        $definition->Title = 'Renamed';
        $definition->write();

        $this->assertSame(['Hand built', 'Approved', 'Reject changes'], $definition->Actions()->column('Title'));
    }

    public function testBuilderStateIsSavedWithTheDefinition(): void
    {
        $definition = WorkflowDefinition::create(['Title' => 'New']);
        $definition->setField(
            WorkflowDefinitionBuilderExtension::STATE_FIELD,
            $this->state('', $this->stagedSteps(['Review']))
        );
        $definition->write();

        $this->assertSame(['Review', 'Approved', 'Reject changes'], $definition->Actions()->column('Title'));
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

        $this->assertSame(['New', 'Approved', 'Reject changes'], $definition->Actions()->column('Title'));
    }

    public function testBuilderStateTheServiceRefusesFailsTheWholeSave(): void
    {
        $definition = $this->createDefinitionWithStep('Review');
        $loaded = WorkflowBuilderService::singleton()->loadDefinition((int)$definition->ID);
        $steps = $loaded['steps'];
        $steps[0]['transitions'][0]['transitionType'] = 'Sideways';

        $definition->Title = 'Renamed with the steps';
        $definition->setField(
            WorkflowDefinitionBuilderExtension::STATE_FIELD,
            $this->state($loaded['revision'], $steps)
        );

        try {
            $definition->write();
            $this->fail('Builder state the service refuses must not be saved');
        } catch (ValidationException) {
            $this->assertSame('Workflow', WorkflowDefinition::get()->byID($definition->ID)->Title);
        }
    }

    public function testStaleRevisionIsRefusedAndKeepsStepsAddedElsewhere(): void
    {
        $definition = $this->createDefinitionWithStep('Review');
        $loaded = WorkflowBuilderService::singleton()->loadDefinition((int)$definition->ID);

        $notify = NotifyUsersWorkflowAction::create(['Title' => 'Notify author', 'Sort' => 9]);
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

        $this->assertSame(
            ['Review', 'Approved', 'Reject changes', 'Notify author'],
            $definition->Actions()->sort('Sort')->column('Title')
        );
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
        WorkflowBuilderService::singleton()->saveSteps($definition, $this->stagedSteps([$title]));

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
