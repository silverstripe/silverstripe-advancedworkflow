---
title: Workflow Status Panel and Visual Builder
summary: Show workflow progress and actions in a panel on the page edit form, and edit workflow definitions visually
icon: stream
---

# Workflow status panel and visual builder

## Visual workflow builder

Every workflow definition has a "Visual builder" tab. It shows the definition as a series of review
stages, and lets you add and remove stages, choose who is assigned to them, and edit each step's
settings. It updates the same actions and transitions that the "Main" tab lists, so both views can
be used side by side.

The builder is on by default. To edit definitions on their "Main" tab only, turn it off:

```yml
Symbiote\AdvancedWorkflow\Services\WorkflowService:
  enable_visual_builder: false
```

The builder's and the panel's scripts and styles load only with the forms that show them.

The builder has no save of its own. It writes its steps, with a revision of the steps it loaded, into
the `VisualBuilderState` field of the definition's edit form, so the form's Save button saves them
(`WorkflowDefinitionBuilderExtension`). If the stored steps no longer match that revision, the save
fails validation rather than overwrite steps changed elsewhere.

An approval step waits only while it has more than one transition: the engine follows a lone
transition automatically. So when nothing follows a stage, the builder points its approval at an end
step, a plain `WorkflowAction` with no transitions, which completes the workflow as approved.

The builder only edits definitions it can show as stages (`WorkflowStageInspector`): each approval
step has exactly one approving and one rejecting transition, other steps lead to at most one step
besides a rejection, there is at least one review stage, the first step does not end the workflow,
the approval path does not loop, and the rejection path neither rejoins the approval path nor
contains a review step. Any other definition opens read-only, with a list of what doesn't fit, and is
edited on the "Main" tab.

Saves are checked on the server as well (`WorkflowBuilderService::validateSteps()`): the shape of
every step and transition, the rules above, the current user's `canCreate()`, `canEdit()` and
`canDelete()` on the actions and transitions involved, and a From address on every notify step the
save adds or changes when `Email.admin_email` is not set. A failed check fails validation of the
whole edit form, so nothing in that save is stored, including changes on the "Main" tab; the form
comes back with the builder's changes still in it. Removing a step that running workflows are
waiting at deletes those workflows (`WorkflowAction::onAfterDelete()`), so the builder asks first.

Saving keeps each action's class unless its step type was changed in the builder, so plain
`WorkflowAction` records and project-specific action subclasses keep their own logic and data.

The builder needs the "Create workflow" permission (`CREATE_WORKFLOW`). Removing existing steps also
needs the "Delete workflow" permission (`DELETE_WORKFLOW`); without it the builder offers no remove
buttons for saved steps.

## Workflow status panel

The status panel sits at the top of the page edit form. It shows which stage a workflow is at,
who it is assigned to and its recent activity, and holds the buttons to start, approve or reject it.

The panel is disabled by default. Enable it in your project's configuration:

```yml
Symbiote\AdvancedWorkflow\Services\WorkflowService:
  enable_workflow_panel: true
```

When the panel is enabled:

- The workflow buttons in the action bar of the page edit form are replaced by the panel's buttons.
  Other records, such as those edited in a GridField or a `ModelAdmin`, keep the action bar buttons.
- A page's own publish permissions apply once its most recent completed workflow has approved its
  current content. This applies to pages wherever they are published from, not only in the page edit
  form. A workflow cannot grant publishing to a user who could not otherwise publish the page. Other
  records keep the module's existing publish rules.
- The approval only covers the content it approved. Editing the page, or anything it owns such as
  elemental blocks or files, requires a new approval. The check runs again when the page is published
  (`WorkflowApplicable::onBeforePublishRecursive()` and `onBeforePublish()`), so content edited and
  published in the same request is refused, including edits that only touch owned records.
- Records a page owns, such as elemental blocks, can only be published on their own by users who
  may publish the page (`WorkflowOwnedRecordExtension`), so an edited block needs the page's
  approval too.
- Approving or rejecting accepts only the transitions the current step offers the current user
  (`WorkflowInstance::validTransitions()`), whatever the submitted form contains.

The panel's buttons submit the edit form. Starting a workflow saves the page first, and so do
approving and rejecting when the current user can edit the page, so their unsaved changes are kept.

Workflow history, comments and assignees are only included for users who can view the workflow
instance (`WorkflowInstance::canView()`), and for the member who started it. Other users who can view
the record only see its status.

## Decisions and outcomes

Each transition has a "Decision" field (`WorkflowTransitionDecision`): it approves the content,
rejects it, does neither, or is worked out automatically. Transitions the visual builder creates
store their decision. For "Automatic", `WorkflowGraph` decides from where the transition leads:

- a transition that leads to a `CancelWorkflowAction`, directly or through steps with a single
  transition, rejects;
- the only other transition of a step that also has a rejecting one approves;
- anything else does neither.

Only transitions a person chose from a step with more than one transition count as decisions. When
a site hides transitions (`updateValidTransitions`) and leaves a step with a single one, the engine
follows it by itself (`WorkflowActionInstance.FollowedAutomatically`), and that is not a decision.

Set the "Decision" field on the "Main" tab when a workflow built there doesn't follow this pattern,
for example when rejecting assigns the author before it ends.

When a workflow completes, `WorkflowApprovalService` records on the `WorkflowInstance`:

- `Outcome`: a `WorkflowOutcome` value. `Approved` when the last decision approved and no cancel
  or unpublish step ran after it, `Rejected` when the last decision rejected or a cancel step ran
  after it, and `Undecided` otherwise. Approving a request to unpublish content is not an approval to
  publish it.
- `ContentSignature`: for approved workflows only, a hash of the draft versions of the record and
  everything it owns, recursively (`findOwned()`). Publishing does not change it. It is taken when
  the workflow completes, so changes the workflow's own steps make after the approval, such as a
  "Set property" step, are part of the approved content.

The panel and the publish check compare the stored signature with the record's current one. The
tracker shows "Submitted", one step for each decision point, then the outcome; assign, notify and
publish steps run straight away and are not shown.

Workflows that completed before these fields existed get their outcome when `dev/build` runs, from
the steps they took, but no signature. Editors see an approved one as "Needs a new approval" and
must submit the page again; rejected ones show as rejected. They never count as approval to
publish.

## Endpoints

`WorkflowBuilderController` is an `AdminController` at `admin/workflow-ui`. Its endpoint URLs reach
the client through the admin client config (`getClientConfig()`), so they follow the site's base
URL and admin route. All of its endpoints are read-only.
