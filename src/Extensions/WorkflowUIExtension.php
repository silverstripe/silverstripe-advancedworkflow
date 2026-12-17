<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Extensions;

use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\LiteralField;
use SilverStripe\ORM\DataObject;
use Symbiote\AdvancedWorkflow\Admin\WorkflowUIRequirements;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;

/**
 * Extension on CMSMain that injects the workflow status panel container into
 * the page edit form when WorkflowService.enable_workflow_panel is on.
 */
class WorkflowUIExtension extends Extension
{
    public function updateEditForm(Form $form): void
    {
        $record = $form->getRecord();

        if (!$record instanceof DataObject || !$record->exists()) {
            return;
        }

        if (!Injector::inst()->get(WorkflowService::class)->rendersWorkflowPanelFor($record)) {
            return;
        }

        // raw2att (not addslashes) — namespaced class names contain backslashes,
        // and slash-escaping them produces a class name the API cannot resolve.
        $html = sprintf(
            '<div id="workflow-panel-root"
                data-record-id="%d"
                data-class-name="%s"></div>',
            (int)$record->ID,
            Convert::raw2att((string)$record->ClassName)
        );

        WorkflowUIRequirements::load();
        $form->Fields()->insertBefore(
            'Root',
            LiteralField::create('WorkflowPanel', $html)
        );
        $this->refreshFormWhenPublishIsRefused($form, (int)$record->ID);
    }

    /**
     * Publishing saves the page before it finds the content is no longer the
     * approved content. The CMS would then show the form as it was built
     * before that save, still offering to publish, so the form is built
     * again from the saved page and shown with the refusal.
     */
    private function refreshFormWhenPublishIsRefused(Form $form, int $recordId): void
    {
        $fallback = $form->getValidationResponseCallback();
        // The extension only knows its owner while a hook runs, so it is kept for the callback.
        $owner = $this->getOwner();

        $form->setValidationResponseCallback(
            function (ValidationResult $result) use ($fallback, $recordId, $owner): ?HTTPResponse {
                $request = $owner->getRequest();
                $refused = array_key_exists(WorkflowApplicable::CHANGED_SINCE_APPROVAL, $result->getMessages());

                if (!$refused || !$request->isAjax()) {
                    return $fallback ? $fallback($result) : null;
                }

                $fresh = $owner->getEditForm($recordId);
                $fresh->loadMessagesFrom($result);

                return $owner->getResponseNegotiator()->respond($request, [
                    'CurrentForm' => fn () => $fresh->forTemplate(),
                ]);
            }
        );
    }
}
