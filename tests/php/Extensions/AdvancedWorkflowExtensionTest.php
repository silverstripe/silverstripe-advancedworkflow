<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Extensions;

use SilverStripe\CMS\Controllers\CMSPageEditController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;
use Symbiote\AdvancedWorkflow\Tests\BuildsWorkflows;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowStatusServiceTest\HideTransitionExtension;

/**
 * Approving or rejecting from the page edit form.
 *
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class AdvancedWorkflowExtensionTest extends SapphireTest
{
    use BuildsWorkflows;

    protected $usesDatabase = true;

    protected static $required_extensions = [
        WorkflowActionInstance::class => [HideTransitionExtension::class],
    ];

    private CMSPageEditController $controller;

    private WorkflowDefinition $definition;

    private SiteTree $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInWithPermission('ADMIN');

        $this->controller = CMSPageEditController::create();
        $request = new HTTPRequest('POST', '/');
        $request->setSession(new Session([]));
        $this->controller->setRequest($request);
        $this->controller->pushCurrent();

        $this->definition = $this->createStagedDefinition(['Review']);
        $this->page = SiteTree::create(['Title' => 'Original', 'WorkflowDefinitionID' => $this->definition->ID]);
        $this->page->write();
    }

    protected function tearDown(): void
    {
        $this->controller->popCurrent();
        parent::tearDown();
    }

    public function testApprovingFromThePanelSavesUnsavedEdits(): void
    {
        Config::modify()->set(WorkflowService::class, 'enable_workflow_panel', true);
        $instance = $this->startWorkflow($this->page, $this->definition);

        $this->approveWithEditedTitle('Edited while approving');

        $this->assertSame('Edited while approving', SiteTree::get()->byID($this->page->ID)->Title);
        $instance = WorkflowInstance::get()->byID($instance->ID);
        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $instance->WorkflowStatus);
    }

    public function testApprovingFromTheActionBarLeavesTheRecordAsItWas(): void
    {
        $this->startWorkflow($this->page, $this->definition);

        $this->approveWithEditedTitle('Edited while approving');

        $this->assertSame('Original', SiteTree::get()->byID($this->page->ID)->Title);
    }

    public function testATransitionTheStepDoesNotOfferIsRefused(): void
    {
        $approve = WorkflowTransition::get()->find('Title', 'Approve');
        $hidden = WorkflowTransition::create([
            'Title' => HideTransitionExtension::HIDDEN_TITLE,
            'ActionID' => $approve->ActionID,
            'NextActionID' => $approve->NextActionID,
            'Decision' => WorkflowTransitionDecision::Approve->value,
        ]);
        $hidden->write();
        $instance = $this->startWorkflow($this->page, $this->definition);
        $form = $this->controller->getEditForm($this->page->ID);

        try {
            $this->controller->updateworkflow(['TransitionID' => $hidden->ID], $form, $this->controller->getRequest());
            $this->fail('A transition the step does not offer must not be taken');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not available', $exception->getMessage());
        }

        $instance = WorkflowInstance::get()->byID($instance->ID);
        $this->assertNotSame(WorkflowInstance::STATUS_COMPLETE, $instance->WorkflowStatus);
    }

    private function approveWithEditedTitle(string $title): void
    {
        $approve = WorkflowTransition::get()->find('Title', 'Approve');
        $form = $this->controller->getEditForm($this->page->ID);
        $form->loadDataFrom(['Title' => $title, 'TransitionID' => $approve->ID]);

        $this->controller->updateworkflow(['TransitionID' => $approve->ID], $form, $this->controller->getRequest());
    }
}
