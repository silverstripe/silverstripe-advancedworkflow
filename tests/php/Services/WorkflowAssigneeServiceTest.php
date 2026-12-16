<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use Symbiote\AdvancedWorkflow\Services\WorkflowAssigneeService;

/**
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowAssigneeServiceTest extends SapphireTest
{
    protected $usesDatabase = true;

    private WorkflowAssigneeService $service;

    private Group $editors;

    private Group $visitors;

    private Member $editor;

    private Member $visitor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = WorkflowAssigneeService::create();

        $this->editors = Group::create(['Title' => 'Editors']);
        $this->editors->write();
        Permission::grant($this->editors->ID, 'CMS_ACCESS_CMSMain');
        $this->visitors = Group::create(['Title' => 'Visitors']);
        $this->visitors->write();

        $this->editor = $this->createMember('Edna', 'edna@example.com', $this->editors);
        $this->visitor = $this->createMember('Vic', 'vic@example.com', $this->visitors);
    }

    public function testOnlyCmsGroupsAreOffered(): void
    {
        $groups = $this->service->getGroupOptions();

        $this->assertArrayHasKey($this->editors->ID, $groups);
        $this->assertArrayNotHasKey($this->visitors->ID, $groups);
    }

    public function testSearchFindsCmsUsersOnly(): void
    {
        $this->logInWithPermission('ADMIN');

        $this->assertSame([(int)$this->editor->ID], array_column($this->service->searchMembers('edna@'), 'id'));
        $this->assertSame([], $this->service->searchMembers('vic@'));
    }

    public function testEmailIsShownOnlyToUsersWhoCanViewTheMember(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->assertSame('Edna (edna@example.com)', $this->service->searchMembers('Edna')[0]['name']);

        $this->logInWithPermission('CREATE_WORKFLOW');
        $this->assertSame('Edna', $this->service->searchMembers('Edna')[0]['name']);
        $this->assertSame([(int)$this->editor->ID => 'Edna'], $this->service->getMemberLabels([$this->editor->ID]));
    }

    public function testSubmittedIdsAreLimitedToCmsUsersAndExistingAssignees(): void
    {
        $this->assertSame(
            [(int)$this->editor->ID],
            $this->service->filterMemberIds([$this->editor->ID, $this->visitor->ID, 999999])
        );
        $this->assertSame(
            [(int)$this->editor->ID, (int)$this->visitor->ID],
            $this->service->filterMemberIds([$this->editor->ID, $this->visitor->ID], [$this->visitor->ID])
        );
        $this->assertSame(
            [(int)$this->editors->ID],
            $this->service->filterGroupIds([$this->editors->ID, $this->visitors->ID])
        );
    }

    private function createMember(string $firstName, string $email, Group $group): Member
    {
        $member = Member::create(['FirstName' => $firstName, 'Email' => $email]);
        $member->write();
        $group->Members()->add($member);

        return $member;
    }
}
