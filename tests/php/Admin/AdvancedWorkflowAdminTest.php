<?php

namespace Symbiote\AdvancedWorkflow\Tests\Admin;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Security;
use Symbiote\AdvancedWorkflow\Admin\AdvancedWorkflowAdmin;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;

class AdvancedWorkflowAdminTest extends SapphireTest
{
    protected static $fixture_file = 'AdvancedWorkflowAdminTest.yml';

    public function testUserObjectsShowEachWorkflowsCurrentAction(): void
    {
        $this->logInWithPermission('ADMIN');
        $rows = AdvancedWorkflowAdmin::create()->userObjects(Security::getCurrentUser(), 'PendingObjects');

        $actions = [];
        foreach ($rows as $row) {
            $actions[$row->Title] = $row->WorkflowCurrentAction;
        }

        $this->assertSame(
            [
                'Not started yet' => 'N/A',
                'Waiting for approval' => 'Approve the page',
            ],
            $this->sorted($actions)
        );
        foreach ($rows as $row) {
            $this->assertSame($row->getCurrentAction(), $row->WorkflowCurrentAction);
        }
    }

    public function testUserObjectsWithoutWorkflows(): void
    {
        WorkflowInstance::get()->removeAll();
        $this->logInWithPermission('ADMIN');

        $rows = AdvancedWorkflowAdmin::create()->userObjects(Security::getCurrentUser(), 'PendingObjects');

        $this->assertCount(0, $rows);
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    private function sorted(array $actions): array
    {
        ksort($actions);
        return $actions;
    }
}
