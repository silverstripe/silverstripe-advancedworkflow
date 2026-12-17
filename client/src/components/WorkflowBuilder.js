import React, { useEffect, useState, useRef } from 'react';
import i18n from 'i18n';
import Icon from './Icon';
import MultiSelect from './MultiSelect';
import StageCard from './StageCard';
import StepEditor from './StepEditor';
import BuilderStepSection from './BuilderStepSection';
import {
  STEP_TYPES,
  STAGE_KIND,
  TRANSITION_ROLE,
  buildStages,
  insertReviewStage,
  insertPublishStage,
  removeStage as removeStageOp,
  isRemovableStage,
  setDefaultTitles,
  setSupportEnabled,
  appendAuthorNotification,
  stageEntries,
} from '../lib/workflowStages';
import { metaFor } from '../lib/stepMeta';
import { getFormValue, setFormValue, setTrackedFormValue } from '../lib/cmsForm';
import useDomId from '../lib/domId';
import useBuilderData, { LOAD_STATE } from '../lib/useBuilderData';
import {
  NO_EDIT, isEditOf, isNewOrChanged, postedState, restorableSteps,
} from '../lib/builderState';
import { LOAD_FAILURE } from '../lib/workflowResponse';

export { LOAD_STATE };

// Advanced standalone steps offered under "Add an advanced step"; they sit
// outside the stage model and are wired by hand.
const ADVANCED_STEP_TYPES = Object.freeze([STEP_TYPES.SET_PROPERTY, STEP_TYPES.UNPUBLISH]);

// Steps the builder has added but not yet saved have ids with this prefix.
const NEW_STEP_PREFIX = 'new-';

const loadFailureMessage = (failure) => ({
  [LOAD_FAILURE.FORBIDDEN]: i18n._t('WorkflowBuilder.LOAD_FORBIDDEN', 'You do not have permission to edit this workflow.'),
  [LOAD_FAILURE.UNAVAILABLE]: i18n._t('WorkflowBuilder.LOAD_UNAVAILABLE', 'The workflow could not be loaded.'),
  [LOAD_FAILURE.NETWORK]: i18n._t(
    'WorkflowBuilder.LOAD_NETWORK',
    'The workflow could not be loaded. Check your connection and try again.'
  ),
}[failure]);

const applyTranslatedTitles = () => setDefaultTitles({
  [STEP_TYPES.ASSIGN]: i18n._t('WorkflowBuilder.ASSIGN_LABEL', 'Assign reviewers'),
  [STEP_TYPES.NOTIFICATION]: i18n._t('WorkflowBuilder.NOTIFICATION_LABEL', 'Notify reviewers'),
  [STEP_TYPES.APPROVAL]: i18n._t('WorkflowBuilder.APPROVAL_LABEL', 'Review & approve'),
  [STEP_TYPES.CANCEL]: i18n._t('WorkflowBuilder.CANCEL_LABEL', 'Reject changes'),
  [STEP_TYPES.PUBLISH]: i18n._t('WorkflowBuilder.PUBLISH_LABEL', 'Publish'),
  [STEP_TYPES.END]: i18n._t('WorkflowBuilder.END_LABEL', 'Approved'),
}, {
  [TRANSITION_ROLE.NEXT]: i18n._t('WorkflowBuilder.TRANSITION_NEXT', 'Next'),
  [TRANSITION_ROLE.APPROVE]: i18n._t('WorkflowBuilder.TRANSITION_APPROVE', 'Approve'),
  [TRANSITION_ROLE.REJECT]: i18n._t('WorkflowBuilder.TRANSITION_REJECT', 'Reject'),
});

const reviewerEmail = () => ({
  emailSubject: i18n._t('WorkflowBuilder.REVIEWER_EMAIL_SUBJECT', 'Review requested: $Context.Title'),
  emailTemplate: i18n._t(
    'WorkflowBuilder.REVIEWER_EMAIL_BODY',
    'Hi $Assignee.Name, "$Context.Title" is waiting for your review. '
      + 'You can review it in the CMS: $Context.CMSLink'
  ),
});

const authorNotificationCopy = () => ({
  assignTitle: i18n._t('WorkflowBuilder.AUTHOR_ASSIGN_TITLE', 'Assign the author'),
  notifyTitle: i18n._t('WorkflowBuilder.AUTHOR_NOTIFY_TITLE', 'Notify the author'),
  emailSubject: i18n._t('WorkflowBuilder.AUTHOR_EMAIL_SUBJECT', 'Approved: $Context.Title'),
  emailTemplate: i18n._t(
    'WorkflowBuilder.AUTHOR_EMAIL_BODY',
    'Hi $Assignee.Name, your changes to "$Context.Title" have been approved. '
      + 'You can find the page in the CMS: $Context.CMSLink'
  ),
});

/**
 * Removing a step deletes the workflows waiting on it when the form is
 * saved, so the editor confirms first.
 *
 * @param {Array} removedSteps
 * @returns {boolean} Whether to go ahead.
 */
const confirmRemoval = (removedSteps) => {
  const running = removedSteps.reduce((total, step) => total + (step.runningCount || 0), 0);
  if (running === 0) {
    return true;
  }

  // eslint-disable-next-line no-alert
  return window.confirm(i18n.inject(
    i18n._t(
      'WorkflowBuilder.CONFIRM_REMOVE_RUNNING',
      '{count} workflow(s) in progress are waiting at this step. Saving will delete them, '
        + 'and their pages will no longer be under review. Remove it anyway?'
    ),
    { count: running }
  ));
};

const BuilderStatus = ({ loadState, loadFailure, onRetry }) => {
  if (loadState === LOAD_STATE.LOADING) {
    return (
      <div className="wf-builder__status" role="status" aria-live="polite">
        {i18n._t('WorkflowBuilder.LOADING', 'Loading workflow…')}
      </div>
    );
  }

  return (
    <div className="wf-builder__status wf-builder__status--error" role="alert">
      <span>{loadFailureMessage(loadFailure)}</span>
      <button type="button" className="wf-builder__btn" onClick={onRetry}>
        {i18n._t('WorkflowBuilder.TRY_AGAIN', 'Try again')}
      </button>
    </div>
  );
};

const ReadOnlyNotice = ({ problems }) => (
  <div className="wf-builder__status wf-builder__status--notice" role="status">
    <p className="wf-builder__notice-title">
      {i18n._t(
        'WorkflowBuilder.READ_ONLY',
        'This workflow has steps the visual builder can\'t show, so it can only be changed on the Main tab.'
      )}
    </p>
    {problems.length > 0 && (
      <ul className="wf-builder__problems">
        {problems.map((problem) => <li key={problem}>{problem}</li>)}
      </ul>
    )}
  </div>
);

/**
 * Edits a workflow definition's steps. Workflow metadata (title, description,
 * assigned groups/users, …) belongs to the CMS Main tab. The builder never
 * saves by itself: it writes its steps, with the revision it loaded, into the
 * edit form's `stateField`, and the form's Save button saves them. A
 * definition the builder cannot model is shown as a notice instead, and
 * nothing is written.
 */
export default function WorkflowBuilder({ definitionId, stateField }) {
  useState(applyTranslatedTitles);
  const data = useBuilderData(definitionId);
  const { definition } = data;
  const [edit, setEdit] = useState(NO_EDIT);
  const isEdited = isEditOf(edit, definition);
  const steps = isEdited ? edit.steps : definition.steps;
  const setSteps = (next) => setEdit((current) => {
    const base = isEditOf(current, definition) ? current.steps : definition.steps;
    return { definition, steps: typeof next === 'function' ? next(base) : next };
  });
  const [selectedId, setSelectedId] = useState(null);
  // Counters that ask for focus to move once the change has rendered: to the
  // editor after a step is picked, and to the add button after a removal
  // takes the focused button away.
  const [editorFocusRequest, setEditorFocusRequest] = useState(0);
  const [removalFocusRequest, setRemovalFocusRequest] = useState(0);
  const selectStep = (id) => {
    setSelectedId(id);
    setEditorFocusRequest((n) => n + 1);
  };
  const idBase = useDomId('wf-builder');
  const fieldId = (...parts) => [idBase, ...parts].join('-');
  const rootRef = useRef(null);

  useEffect(() => {
    setSelectedId(null);
    if (!stateField || !rootRef.current || data.loadState !== LOAD_STATE.READY) {
      return;
    }

    const restored = definition.editable
      ? restorableSteps(getFormValue(rootRef.current, stateField), definition)
      : null;

    if (restored) {
      setEdit({ definition, steps: restored });
    } else {
      setFormValue(rootRef.current, stateField, '');
    }
  }, [definition]);

  // Hand changed steps to the edit form, which saves them and warns before
  // they are lost.
  useEffect(() => {
    const state = postedState(edit, definition);
    if (!stateField || !rootRef.current || state === null) {
      return;
    }

    setTrackedFormValue(rootRef.current, stateField, state);
  }, [edit, definition, stateField]);

  const model = buildStages(steps);
  const stageStepsOf = (stage) => [...stage.support, stage.anchor];
  const managedIds = new Set(model.stages.flatMap((stage) => stageStepsOf(stage).map((s) => s.id)));
  useEffect(() => {
    if (removalFocusRequest === 0 || !rootRef.current) return;
    const target = rootRef.current.querySelector('.wf-builder__flow .wf-builder__btn--primary');
    if (target) target.focus();
  }, [removalFocusRequest]);

  const afterRemoval = () => setRemovalFocusRequest((n) => n + 1);

  const isRemovable = (step) => definition.canDeleteSteps || String(step.id).startsWith(NEW_STEP_PREFIX);

  // What a step still needs before the server will save it, shown on its
  // card so the editor can find it.
  const problemFor = (step) => (
    Boolean(data.meta.requiresSender)
    && step.type === STEP_TYPES.NOTIFICATION
    && isNewOrChanged(step, definition.steps)
    && String((step.config || {}).emailFrom || '').trim() === ''
      ? i18n._t('WorkflowBuilder.NEEDS_SENDER', 'Needs a From address')
      : null
  );

  const replaceStep = (changed) => setSteps((current) => current.map((s) => (s.id === changed.id ? changed : s)));

  const removeRawStep = (step) => {
    if (!confirmRemoval([step])) return;
    setSteps((current) => current
      .filter((s) => s.id !== step.id)
      .map((s) => ({ ...s, transitions: (s.transitions || []).filter((t) => t.nextStepId !== step.id) })));
    setSelectedId(null);
    afterRemoval();
  };

  const addReviewStageAtEnd = () => {
    const last = model.stages[model.stages.length - 1];
    setSteps(insertReviewStage(steps, { afterStageId: last ? last.id : undefined }, reviewerEmail()));
  };

  const insertReviewBetween = (afterStageId, beforeStageId) => (
    setSteps(insertReviewStage(steps, { afterStageId, beforeStageId }, reviewerEmail()))
  );

  const removeStage = (stageId) => {
    const stage = model.stages.find((s) => s.id === stageId);
    if (!stage || !confirmRemoval(stageStepsOf(stage))) return;
    setSteps(removeStageOp(steps, stageId));
    if (stageStepsOf(stage).some((s) => s.id === selectedId)) setSelectedId(null);
    afterRemoval();
  };

  const removeSupport = (stageId, type) => {
    const stage = model.stages.find((s) => s.id === stageId);
    const step = stage && stage.support.find((s) => s.type === type);
    if (!step || !confirmRemoval([step])) return;
    setSteps(setSupportEnabled(steps, stageId, type, false));
    if (step.id === selectedId) setSelectedId(null);
    afterRemoval();
  };

  const addAdvancedStep = (type) => {
    const id = `${NEW_STEP_PREFIX}${type}-${Date.now()}`;
    setSteps((current) => [...current, {
      id, title: metaFor(type).label, type, config: {}, transitions: [],
    }]);
    selectStep(id);
  };

  // A step that opens a stage is named by its stage: the stage's number and
  // the title of the step it waits at, rather than of its first step.
  const stageByEntryId = stageEntries(model);
  const stepTitle = (id) => {
    const found = steps.find((s) => s.id === id);
    if (!found) return '—';
    const entry = stageByEntryId.get(id);
    return entry
      ? i18n.inject(
        i18n._t('WorkflowBuilder.STAGE_STEP_TITLE', 'Stage {number}: {title}'),
        entry
      )
      : found.title;
  };

  const renderPicker = (source, selectedIds, onChange, inputId) => {
    if (source === 'users') {
      return (
        <MultiSelect
          inputId={inputId}
          value={selectedIds}
          onChange={onChange}
          onSearch={data.searchUsers}
          labels={definition.userLabels}
          placeholder={i18n._t('WorkflowBuilder.SEARCH_USERS', 'Search users…')}
        />
      );
    }

    if (data.metaState === LOAD_STATE.FAILED) {
      return (
        <div className="wf-builder__field-error" role="alert">
          {i18n._t('WorkflowBuilder.GROUPS_FAILED', 'The groups could not be loaded.')}{' '}
          <button type="button" className="wf-builder__btn" onClick={data.loadMeta}>
            {i18n._t('WorkflowBuilder.TRY_AGAIN', 'Try again')}
          </button>
        </div>
      );
    }

    if (data.metaState === LOAD_STATE.LOADING) {
      return <p className="wf-builder__field-help" role="status">{i18n._t('WorkflowBuilder.GROUPS_LOADING', 'Loading groups…')}</p>;
    }

    return (
      <MultiSelect
        inputId={inputId}
        options={data.meta.groups || {}}
        value={selectedIds}
        onChange={onChange}
        placeholder={i18n._t('WorkflowBuilder.SEARCH_GROUPS', 'Search groups…')}
      />
    );
  };

  const hasAnything = steps.length > 0;
  const hasPublishStage = model.stages.some((s) => s.kind === STAGE_KIND.PUBLISH);
  const selectedStep = steps.find((s) => s.id === selectedId);

  const renderInsertPoint = (afterStageId, beforeStageId, key) => (
    <div className="wf-builder__insert" key={key}>
      <button type="button" className="wf-builder__insert-btn" onClick={() => insertReviewBetween(afterStageId, beforeStageId)}>
        <Icon name="plus" /> {i18n._t('WorkflowBuilder.INSERT_STAGE', 'Insert a review stage here')}
      </button>
    </div>
  );

  const renderStages = () => (
    <>
      {renderInsertPoint(undefined, model.stages[0] && model.stages[0].id, 'insert-top')}
      {model.stages.map((stage, index) => (
        <React.Fragment key={stage.id}>
          <StageCard
            stage={stage}
            number={index + 1}
            selectedId={selectedId}
            stepTitle={stepTitle}
            canRemove={isRemovable}
            canRemoveStage={isRemovableStage(model, stage)}
            problemFor={problemFor}
            onSelectStep={selectStep}
            onAddSupport={(stageId, type) => setSteps(setSupportEnabled(steps, stageId, type, true, reviewerEmail()))}
            onRemoveSupport={removeSupport}
            onRemoveStage={removeStage}
          />
          {index < model.stages.length - 1
            && model.stages[index + 1].kind === STAGE_KIND.REVIEW
            && renderInsertPoint(stage.id, model.stages[index + 1].id, `insert-${stage.id}`)}
        </React.Fragment>
      ))}
    </>
  );

  const renderFlowActions = () => (
    <div className="wf-builder__flow-actions">
      <button type="button" className="wf-builder__btn wf-builder__btn--primary" onClick={addReviewStageAtEnd}>
        <Icon name="plus" /> {i18n._t('WorkflowBuilder.ADD_STAGE', 'Add a review stage')}
      </button>
      {!hasPublishStage && (
        <button type="button" className="wf-builder__btn" onClick={() => setSteps(insertPublishStage(steps, {}))}>
          <Icon name="publish" /> {i18n._t('WorkflowBuilder.ADD_PUBLISH_STAGE', 'Add “publish when approved”')}
        </button>
      )}
      {model.stages.length > 0 && (
        <button
          type="button"
          className="wf-builder__btn"
          onClick={() => setSteps(appendAuthorNotification(steps, authorNotificationCopy()))}
        >
          <Icon name="notification" /> {i18n._t('WorkflowBuilder.ADD_AUTHOR_NOTIFICATION', 'Add “email the author when approved”')}
        </button>
      )}
    </div>
  );

  const renderFlow = () => (
    <div className="wf-builder__flow">
      {!hasAnything && (
        <div className="wf-builder__flow-empty">
          <p className="wf-builder__empty-title">{i18n._t('WorkflowBuilder.NO_STAGES', 'No stages yet')}</p>
          <p className="wf-builder__empty-desc">
            {i18n._t(
              'WorkflowBuilder.NO_STAGES_HELP',
              'Start by adding a review stage. We\'ll create the standard steps — assign reviewers, '
                + 'notify them, and wait for approval — and a rejection path, all wired together. '
                + 'You can fine-tune each step afterwards.'
            )}
          </p>
          <button type="button" className="wf-builder__btn wf-builder__btn--primary" onClick={addReviewStageAtEnd}>
            <Icon name="plus" /> {i18n._t('WorkflowBuilder.ADD_FIRST_STAGE', 'Add your first review stage')}
          </button>
        </div>
      )}

      {model.stages.length > 0 && renderStages()}
      {hasAnything && renderFlowActions()}

      <BuilderStepSection
        modifier="approved"
        label={i18n._t('WorkflowBuilder.WHEN_APPROVED', 'When approved')}
        help={i18n._t(
          'WorkflowBuilder.WHEN_APPROVED_HELP',
          'These steps run after the final approval — for example, letting the author know '
            + 'their content passed. Click one to edit it.'
        )}
        steps={model.approvedOutcome}
        selectedId={selectedId}
        onSelect={selectStep}
        problemFor={problemFor}
      />
      <BuilderStepSection
        modifier="reject"
        label={i18n._t('WorkflowBuilder.REJECTION_PATH', 'Rejection path')}
        help={i18n._t(
          'WorkflowBuilder.REJECTION_PATH_HELP',
          'These steps run only when a reviewer rejects the content. Every stage\'s '
            + '“reject” outcome leads here.'
        )}
        steps={model.rejection}
        selectedId={selectedId}
        onSelect={selectStep}
        problemFor={problemFor}
      />
      <BuilderStepSection
        modifier="other"
        label={i18n._t('WorkflowBuilder.OTHER_STEPS', 'Other steps')}
        help={i18n._t(
          'WorkflowBuilder.OTHER_STEPS_HELP',
          'Steps that aren\'t part of a standard review stage. Click one to edit it and set where it leads.'
        )}
        steps={model.otherSteps}
        selectedId={selectedId}
        onSelect={selectStep}
        problemFor={problemFor}
      />

      {hasAnything && (
        <details className="wf-builder__advanced-add">
          <summary>{i18n._t('WorkflowBuilder.ADD_ADVANCED_STEP', 'Add an advanced step')}</summary>
          {ADVANCED_STEP_TYPES.map((type) => {
            const stepMeta = metaFor(type);
            return (
              <button
                key={type}
                type="button"
                className="wf-builder__addon-chip wf-builder__addon-chip--advanced"
                title={stepMeta.description}
                onClick={() => addAdvancedStep(type)}
              >
                <Icon name="plus" /> {stepMeta.label}
              </button>
            );
          })}
        </details>
      )}
    </div>
  );

  const renderEmptyEditor = () => (
    <div className="wf-builder__content-empty">
      <p className="wf-builder__empty-title">
        {hasAnything
          ? i18n._t('WorkflowBuilder.SELECT_STEP', 'Select a step')
          : i18n._t('WorkflowBuilder.NO_STEPS', 'No steps yet')}
      </p>
      <p className="wf-builder__empty-desc">
        {hasAnything
          ? i18n._t(
            'WorkflowBuilder.SELECT_STEP_HELP',
            'Click a step in a stage on the left to configure who reviews, what the email says, and more.'
          )
          : i18n._t('WorkflowBuilder.NO_STEPS_HELP', 'Add your first review stage on the left to get started.')}
      </p>
    </div>
  );

  const renderBody = () => {
    if (data.loadState !== LOAD_STATE.READY) {
      return <BuilderStatus loadState={data.loadState} loadFailure={data.loadFailure} onRetry={data.loadDefinition} />;
    }

    if (!definition.editable) {
      return <ReadOnlyNotice problems={definition.problems} />;
    }

    return (
      <div className="wf-builder__columns">
        {renderFlow()}
        <div className="wf-builder__content">
          {selectedStep ? (
            <StepEditor
              step={selectedStep}
              steps={steps}
              isManaged={managedIds.has(selectedStep.id)}
              requiresSender={Boolean(data.meta.requiresSender) && isNewOrChanged(selectedStep, definition.steps)}
              canRemove={isRemovable(selectedStep)}
              fieldId={fieldId}
              focusRequest={editorFocusRequest}
              renderPicker={renderPicker}
              onChange={replaceStep}
              onRemove={() => removeRawStep(selectedStep)}
            />
          ) : renderEmptyEditor()}
        </div>
      </div>
    );
  };

  return (
    <div className="wf-builder" ref={rootRef}>
      <div className="wf-builder__header">
        <div>
          <span className="wf-builder__heading">{i18n._t('WorkflowBuilder.HEADING', 'Visual Workflow Builder')}</span>
          <p className="wf-builder__intro">
            {i18n._t(
              'WorkflowBuilder.INTRO',
              'A workflow is a series of review stages. Each stage assigns reviewers, notifies them, '
                + 'then waits for them to approve or reject. Approved content moves to the next stage; '
                + 'rejected content follows the rejection path. Add a stage to begin — the standard steps '
                + 'are created for you. Changes are saved with the workflow\'s Save button.'
            )}
          </p>
        </div>
      </div>
      {renderBody()}
    </div>
  );
}
