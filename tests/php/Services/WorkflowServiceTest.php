<?php

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\Queries\SQLDelete;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;

class WorkflowServiceTest extends SapphireTest
{
    protected static $fixture_file = 'WorkflowServiceTest.yml';

    public function testPrepopulatedWorkflowsMatchLookups(): void
    {
        $service = Injector::inst()->get(WorkflowService::class);
        $expected = $this->workflowsByPage($service);

        $service->prepopulateWorkflowsFor(SiteTree::class);
        $this->assertSame($expected, $this->workflowsByPage($service));

        $this->assertSame(
            $this->idFromFixture(WorkflowInstance::class, 'active'),
            $expected['active']
        );
        $this->assertNull($expected['complete']);
        $this->assertNull($expected['none']);

        // Completed workflows aren't prepopulated, so they are still looked up
        $complete = $this->objFromFixture(SiteTree::class, 'complete');
        $this->assertSame(
            $this->idFromFixture(WorkflowInstance::class, 'complete'),
            $service->getWorkflowFor($complete, true)->ID
        );
    }

    public function testWritingAWorkflowClearsPrepopulatedWorkflows(): void
    {
        $service = Injector::inst()->get(WorkflowService::class);
        $page = $this->objFromFixture(SiteTree::class, 'none');

        $service->prepopulateWorkflowsFor(SiteTree::class);
        $this->assertNull($service->getWorkflowFor($page));

        $instance = WorkflowInstance::create([
            'Title' => 'Started',
            'WorkflowStatus' => 'Active',
            'TargetClass' => SiteTree::class,
            'TargetID' => $page->ID,
        ]);
        $instance->write();
        $this->assertSame($instance->ID, $service->getWorkflowFor($page)?->ID);

        $service->prepopulateWorkflowsFor(SiteTree::class);
        $instance->delete();
        $this->assertNull($service->getWorkflowFor($page));
    }

    public function testTreeViewPrepopulatesWorkflows(): void
    {
        $service = Injector::inst()->get(WorkflowService::class);
        $page = $this->objFromFixture(SiteTree::class, 'active');

        SiteTree::singleton()->prepopulateTreeDataCache();

        // A workflow removed without the ORM is only seen once prepopulated workflows are cleared
        SQLDelete::create('"WorkflowInstance"')->execute();
        $this->assertSame(
            $this->idFromFixture(WorkflowInstance::class, 'active'),
            $service->getWorkflowFor($page)?->ID
        );
        $service->clearPrepopulatedWorkflows();
        $this->assertNull($service->getWorkflowFor($page));
    }

    /**
     * @return array<string, int|null> Workflow instance ID for each page fixture
     */
    private function workflowsByPage(WorkflowService $service): array
    {
        $result = [];
        foreach (['active', 'paused', 'complete', 'none'] as $fixture) {
            $page = $this->objFromFixture(SiteTree::class, $fixture);
            $result[$fixture] = $service->getWorkflowFor($page)?->ID;
        }
        return $result;
    }
}
