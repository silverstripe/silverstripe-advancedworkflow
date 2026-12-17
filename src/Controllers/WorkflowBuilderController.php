<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Controllers;

use SilverStripe\Admin\AdminController;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\Extensions\WorkflowApplicable;
use Symbiote\AdvancedWorkflow\Services\WorkflowAssigneeService;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;
use Symbiote\AdvancedWorkflow\Services\WorkflowStatusService;

/**
 * JSON API for the workflow status panel and the visual workflow builder.
 * Parses requests and checks permissions; WorkflowStatusService and
 * WorkflowBuilderService hold the logic.
 *
 * Endpoint URLs reach the client through the admin client config, so they
 * follow the site's base URL and admin route.
 */
class WorkflowBuilderController extends AdminController
{
    private static ?string $url_segment = 'workflow-ui';

    /**
     * The status panel renders in CMS edit forms, so access to any one CMS
     * section is enough; each endpoint then checks the record or definition.
     */
    private static string|array $required_permission_codes = 'CMS_ACCESS';

    private static array $allowed_actions = WorkflowBuilderController::ENDPOINTS;

    private const ENDPOINTS = [
        'workflowMeta',
        'searchUsers',
        'workflowData',
        'loadDefinition',
    ];

    public function getClientConfig(): array
    {
        $endpoints = [];

        foreach (WorkflowBuilderController::ENDPOINTS as $action) {
            $endpoints[$action] = Director::absoluteURL($this->Link($action));
        }

        return array_merge(parent::getClientConfig(), ['endpoints' => $endpoints]);
    }

    public function workflowMeta(): HTTPResponse
    {
        if (!$this->getWorkflowService()->isVisualBuilderEnabled()) {
            return $this->builderDisabled();
        }

        if (!$this->canManageWorkflows()) {
            return $this->forbidden();
        }

        return $this->jsonResponse(
            Injector::inst()->get(WorkflowBuilderService::class)->getBuilderMeta()
        );
    }

    public function searchUsers(HTTPRequest $request): HTTPResponse
    {
        if (!$this->getWorkflowService()->isVisualBuilderEnabled()) {
            return $this->builderDisabled();
        }

        if (!$this->canManageWorkflows()) {
            return $this->forbidden();
        }

        $term = (string)$request->getVar('term');

        return $this->jsonResponse(Injector::inst()->get(WorkflowAssigneeService::class)->searchMembers($term));
    }

    public function workflowData(HTTPRequest $request): HTTPResponse
    {
        $recordId = (int)$request->getVar('ID');
        $className = (string)$request->getVar('ClassName');

        if ($recordId <= 0 || $className === '') {
            return $this->error(_t(__CLASS__ . '.MISSING_RECORD', 'Missing ID or ClassName'), 400);
        }

        // Not found rather than a bad request: the panel reads a 404 as
        // "workflow does not apply to this record" and stays hidden.
        if (!$this->isTargetClass($className)) {
            return $this->error(_t(__CLASS__ . '.UNKNOWN_CLASS', 'Unknown ClassName'), 404);
        }

        $record = $this->findTargetRecord($className, $recordId);

        if (!$record instanceof DataObject) {
            return $this->error(_t(__CLASS__ . '.RECORD_NOT_FOUND', 'Record not found'), 404);
        }

        // Records that don't show the panel, including every record while the
        // panel is turned off, have no panel data to give.
        if (!$this->getWorkflowService()->rendersWorkflowPanelFor($record)) {
            return $this->error(_t(__CLASS__ . '.NO_PANEL', 'The workflow panel is not shown for this record'), 404);
        }

        if (!$record->canView()) {
            return $this->forbidden();
        }

        $service = Injector::inst()->get(WorkflowStatusService::class);

        return $this->jsonResponse($service->getPanelData($record));
    }

    public function loadDefinition(HTTPRequest $request): HTTPResponse
    {
        if (!$this->getWorkflowService()->isVisualBuilderEnabled()) {
            return $this->builderDisabled();
        }

        if (!$this->canManageWorkflows()) {
            return $this->forbidden();
        }

        $definitionId = (int)$request->getVar('ID');

        if ($definitionId <= 0) {
            return $this->error(_t(__CLASS__ . '.MISSING_DEFINITION', 'Missing definition ID'), 400);
        }

        $service = Injector::inst()->get(WorkflowBuilderService::class);
        $data = $service->loadDefinition($definitionId);

        if ($data === null) {
            return $this->error(_t(__CLASS__ . '.DEFINITION_NOT_FOUND', 'Definition not found'), 404);
        }

        return $this->jsonResponse($data);
    }

    /**
     * Builder endpoints manage workflow definitions (CREATE_WORKFLOW).
     */
    private function canManageWorkflows(): bool
    {
        return WorkflowDefinition::singleton()->canCreate();
    }

    private function builderDisabled(): HTTPResponse
    {
        return $this->error(_t(__CLASS__ . '.BUILDER_DISABLED', 'The visual builder is turned off'), 404);
    }

    private function getWorkflowService(): WorkflowService
    {
        return Injector::inst()->get(WorkflowService::class);
    }

    private function forbidden(): HTTPResponse
    {
        return $this->error(
            _t(__CLASS__ . '.FORBIDDEN', 'You do not have permission to perform this action.'),
            403
        );
    }

    private function error(string $message, int $status): HTTPResponse
    {
        return $this->jsonResponse(['error' => $message], $status);
    }

    /**
     * A ClassName supplied by the client is untrusted, so only classes that
     * can have a workflow are accepted. Checking the manifest (rather than
     * calling is_subclass_of()) never runs the autoloader for an arbitrary name.
     */
    private function isTargetClass(string $className): bool
    {
        return isset(ClassInfo::classesWithExtension(WorkflowApplicable::class)[strtolower($className)]);
    }

    /**
     * Resolve a target record, reading from the draft stage for versioned
     * classes. Returns null when the record does not exist.
     */
    private function findTargetRecord(string $className, int $recordId): ?DataObject
    {
        $record = DataObject::has_extension($className, Versioned::class)
            ? Versioned::get_by_stage($className, Versioned::DRAFT)->byID($recordId)
            : DataObject::get($className)->byID($recordId);

        return $record instanceof DataObject && $record->exists() ? $record : null;
    }

    private function jsonResponse(mixed $data, int $status = 200): HTTPResponse
    {
        return HTTPResponse::create(json_encode($data, JSON_THROW_ON_ERROR), $status)
            ->addHeader('Content-Type', 'application/json');
    }
}
