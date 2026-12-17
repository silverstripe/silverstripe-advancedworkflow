<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Extensions;

use SilverStripe\CMS\Controllers\CMSPageEditController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Versioned\Versioned;
use SilverStripe\Forms\FieldList;
use SilverStripe\Security\Group;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\Security\Member;
use SilverStripe\Security\SecurityToken;
use Symbiote\AdvancedWorkflow\Actions\SimpleApprovalWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;
use Symbiote\AdvancedWorkflow\Services\WorkflowApprovalService;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestBlock;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowApprovalServiceTest\ApprovalTestPage;

/**
 * WorkflowService.enable_workflow_panel switches pages between the classic
 * action bar workflow buttons and the workflow status panel, and lets an
 * approval open publishing on pages that show the panel.
 *
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowApplicableTest extends FunctionalTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ApprovalTestPage::class,
        ApprovalTestBlock::class,
    ];

    private CMSPageEditController $controller;

    private WorkflowDefinition $definition;

    private SiteTree $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = CMSPageEditController::create();
        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([]));
        $this->controller->setRequest($request);
        $this->controller->pushCurrent();

        $this->logInWithPermission('ADMIN');

        $this->definition = WorkflowDefinition::create(['Title' => 'Review']);
        $this->definition->write();
        SimpleApprovalWorkflowAction::create([
            'Title' => 'Approve content',
            'WorkflowDefID' => $this->definition->ID,
        ])->write();

        $this->page = SiteTree::create([
            'Title' => 'Flagged page',
            'WorkflowDefinitionID' => $this->definition->ID,
        ]);
        $this->page->write();
    }

    protected function tearDown(): void
    {
        $this->controller->popCurrent();
        parent::tearDown();
    }

    public function testPanelIsDisabledByDefault(): void
    {
        $this->assertFalse(Injector::inst()->get(WorkflowService::class)->isWorkflowPanelEnabled());
    }

    public function testActionBarHasStartButtonWhenPanelDisabled(): void
    {
        $this->assertContains($this->startActionName(), $this->actionNames($this->page->getCMSActions()));
    }

    public function testActionBarOmitsStartButtonWhenPanelEnabled(): void
    {
        $this->enablePanel();

        $this->assertNotContains($this->startActionName(), $this->actionNames($this->page->getCMSActions()));
    }

    public function testPanelOnlyRendersForPages(): void
    {
        $this->enablePanel();
        $service = Injector::inst()->get(WorkflowService::class);

        $this->assertTrue($service->rendersWorkflowPanelFor($this->page));
        $this->assertFalse($service->rendersWorkflowPanelFor(Member::create()));
    }

    public function testPanelNeverRendersForArchivedPages(): void
    {
        $this->enablePanel();
        $this->page->doArchive();
        $archived = Versioned::get_including_deleted(SiteTree::class)->byID($this->page->ID);

        $this->assertFalse(Injector::inst()->get(WorkflowService::class)->rendersWorkflowPanelFor($archived));
    }

    public function testPanelNeverRendersWhenDisabled(): void
    {
        $this->assertFalse(Injector::inst()->get(WorkflowService::class)->rendersWorkflowPanelFor($this->page));
    }

    public function testApprovedWorkflowDoesNotLiftRestrictionWhenPanelDisabled(): void
    {
        $this->approvePage();

        $this->assertFalse($this->page->canPublish($this->createAuthor()));
    }

    public function testApprovedWorkflowLetsAnAuthorPublishWhenPanelEnabled(): void
    {
        $this->enablePanel();
        $this->approvePage();

        $this->assertTrue($this->page->canPublish($this->createAuthor()));
    }

    public function testUnapprovedPageCannotBePublishedByAnAuthor(): void
    {
        $this->enablePanel();

        $this->assertFalse($this->page->canPublish($this->createAuthor()));
    }

    public function testApprovalDoesNotLetVisitorsPublish(): void
    {
        $this->enablePanel();
        $this->approvePage();
        $this->logOut();

        $this->assertFalse($this->page->canPublish());
    }

    public function testApprovalDoesNotLetUsersWithoutPageAccessPublish(): void
    {
        $this->enablePanel();
        $this->approvePage();

        $reportsOnly = $this->createMemberWithPermission('CMS_ACCESS_ReportAdmin');
        $this->logInAs($reportsOnly);

        $this->assertFalse($this->page->canPublish($reportsOnly));
    }

    public function testApprovalDoesNotLetUsersWhoCannotEditThePagePublish(): void
    {
        $this->enablePanel();
        $this->approvePage();

        $editors = Group::create(['Title' => 'Page editors']);
        $editors->write();
        $this->page->CanEditType = InheritedPermissions::ONLY_THESE_USERS;
        $this->page->write();
        $this->page->EditorGroups()->add($editors);
        $this->approvePage();

        $this->assertFalse($this->page->canPublish($this->createAuthor()));
    }

    public function testWorkflowThatCompletesWithoutAnApprovalNeverOpensPublishing(): void
    {
        $this->enablePanel();
        // The definition's only step has no transitions, so it completes at once.
        Injector::inst()->get(WorkflowService::class)->startWorkflow($this->page, $this->definition->ID);
        $instance = WorkflowInstance::get()->filter('TargetID', $this->page->ID)->first();

        $this->assertSame(WorkflowInstance::STATUS_COMPLETE, $instance->WorkflowStatus);
        $this->assertSame(WorkflowOutcome::Undecided->value, (int)$instance->Outcome);
        $this->assertFalse($this->page->canPublish($this->createAuthor()));
    }

    public function testEditAfterApprovalRevokesPublishWhenPanelEnabled(): void
    {
        $this->enablePanel();
        $this->approvePage();

        $this->page->Title = 'Changed after approval';
        $this->page->write();

        $this->assertFalse($this->page->canPublish($this->createAuthor()));
    }

    public function testApprovedContentCanBePublishedByAnAuthor(): void
    {
        $this->enablePanel();
        $this->approvePage();
        $this->createAuthor();

        SiteTree::get()->byID($this->page->ID)->publishRecursive();

        $this->assertSame('Flagged page', $this->liveTitle());
    }

    public function testAuthorCannotPublishContentChangedSinceTheApproval(): void
    {
        $this->enablePanel();
        $this->approvePage();
        $this->createAuthor();

        $page = SiteTree::get()->byID($this->page->ID);
        $page->Title = 'Changed after approval';
        $page->write();

        try {
            $page->publishRecursive();
            $this->fail('Unapproved content must not be published');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('changed since it was approved', $exception->getMessage());
        }

        $this->assertNull($this->liveTitle());
    }

    public function testAuthorCannotPublishAnOwnedRecordChangedSinceTheApproval(): void
    {
        $this->enablePanel();
        $page = ApprovalTestPage::create([
            'Title' => 'Page with blocks',
            'WorkflowDefinitionID' => $this->definition->ID,
        ]);
        $page->write();
        $block = ApprovalTestBlock::create(['Content' => 'Approved', 'PageID' => $page->ID]);
        $block->write();
        $page->publishRecursive();
        $this->approve($page);
        $this->createAuthor();

        $block->Content = 'Not approved';
        $block->write();

        try {
            ApprovalTestPage::get()->byID($page->ID)->publishRecursive();
            $this->fail('An unapproved block must not be published');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('changed since it was approved', $exception->getMessage());
        }

        $liveBlock = Versioned::get_by_stage(ApprovalTestBlock::class, Versioned::LIVE)->byID($block->ID);
        $this->assertSame('Approved', $liveBlock->Content);
    }

    public function testAnOwnedRecordChangedSinceTheApprovalCannotBePublishedOnItsOwn(): void
    {
        $this->enablePanel();
        $page = ApprovalTestPage::create([
            'Title' => 'Page with blocks',
            'WorkflowDefinitionID' => $this->definition->ID,
        ]);
        $page->write();
        $block = ApprovalTestBlock::create(['Content' => 'Approved', 'PageID' => $page->ID]);
        $block->write();
        $page->publishRecursive();
        $this->approve($page);
        $author = $this->createAuthor();

        $this->assertTrue($block->canPublish($author));

        $block->Content = 'Not approved';
        $block->write();

        $this->assertFalse($block->canPublish($author));
    }

    public function testOwnedRecordsPublishAsBeforeWithoutTheFlag(): void
    {
        $page = ApprovalTestPage::create([
            'Title' => 'Page with blocks',
            'WorkflowDefinitionID' => $this->definition->ID,
        ]);
        $page->write();
        $block = ApprovalTestBlock::create(['Content' => 'Draft', 'PageID' => $page->ID]);
        $block->write();

        $this->assertSame($block->canEdit($this->createAuthor()), $block->canPublish());
    }

    public function testEditingAndPublishingInOneClickDoesNotPublishTheEdit(): void
    {
        $this->controller->popCurrent();
        $this->enablePanel();
        $this->approvePage();
        $this->createAuthor();

        $this->get('admin/pages/edit/show/' . $this->page->ID);
        $response = $this->submitForm('Form_EditForm', 'action_publish', ['Title' => 'Changed in the same click']);

        $this->assertStringContainsString('changed since it was approved', $response->getBody());
        $this->assertNull($this->liveTitle());
        $this->controller->pushCurrent();
    }

    public function testARefusedPublishShowsTheFormAsSavedWithoutThePublishButton(): void
    {
        $this->controller->popCurrent();
        $this->enablePanel();
        $this->approvePage();
        $this->createAuthor();
        SecurityToken::disable();

        $response = $this->post(
            'admin/pages/edit/EditForm/' . $this->page->ID,
            ['ID' => $this->page->ID, 'Title' => 'Changed in the same click', 'action_publish' => 1],
            ['X-Requested-With' => 'XMLHttpRequest', 'X-Pjax' => 'CurrentForm']
        );
        $body = (string)json_decode((string)$response->getBody(), true)['CurrentForm'];

        $this->assertStringContainsString('changed since it was approved', $body);
        $this->assertStringContainsString('Changed in the same click', $body);
        $this->assertStringNotContainsString('name="action_publish"', $body);
        $this->assertNull($this->liveTitle());
        $this->controller->pushCurrent();
    }

    public function testPublishingWithoutTheFlagIsUnchanged(): void
    {
        $this->approvePage();

        $page = SiteTree::get()->byID($this->page->ID);
        $page->Title = 'Changed after approval';
        $page->write();
        $page->publishRecursive();

        $this->assertSame('Changed after approval', $this->liveTitle());
    }

    private function liveTitle(): ?string
    {
        return Versioned::get_by_stage(SiteTree::class, Versioned::LIVE)->byID($this->page->ID)?->Title;
    }

    private function enablePanel(): void
    {
        Config::modify()->set(WorkflowService::class, 'enable_workflow_panel', true);
    }

    private function startActionName(): string
    {
        return 'action_startworkflow-' . $this->definition->ID;
    }

    /**
     * @return array<int, string>
     */
    private function actionNames(FieldList $actions): array
    {
        $names = [];
        foreach ($actions->flattenFields() as $field) {
            $names[] = $field->getName();
        }

        return $names;
    }

    /**
     * Record a completed, approved workflow covering the page's current content.
     */
    private function approvePage(): void
    {
        $this->approve($this->page);
    }

    /**
     * Record a completed, approved workflow covering a page's current content.
     */
    private function approve(SiteTree $page): void
    {
        $instance = WorkflowInstance::create([
            'Title' => 'Completed review',
            'WorkflowStatus' => WorkflowInstance::STATUS_COMPLETE,
            'TargetClass' => $page->ClassName,
            'TargetID' => $page->ID,
            'DefinitionID' => $this->definition->ID,
            'Outcome' => WorkflowOutcome::Approved->value,
            'ContentSignature' => WorkflowApprovalService::create()->contentSignature($page),
        ]);
        $instance->write();
    }

    /**
     * WorkflowApplicable::canPublish() reads the logged-in member, so the
     * author is logged in as well as passed in.
     */
    private function createAuthor(): Member
    {
        $author = $this->createMemberWithPermission(['CMS_ACCESS_CMSMain', 'VIEW_DRAFT_CONTENT']);
        $this->logInAs($author);

        return $author;
    }
}
