import React, { useEffect, useRef, useState } from 'react';
import i18n from 'i18n';
import StepTracker from './StepTracker';
import Icon from './Icon';
import { WORKFLOW_FORM_ACTION } from '../lib/cmsForm';
import { transitionVariant, TRANSITION_VARIANT } from '../lib/transitionVariant';
import {
  FINISHED_STATE,
  WORKFLOW_STATUS,
  isTurnedDown,
  resolveFinishedState,
} from '../lib/workflowState';

// Tones map to `workflow-bar__indicator--<tone>` colour modifiers.
const TONE = Object.freeze({
  WARNING: 'warning',
  MODIFIED: 'modified',
  SUCCESS: 'success',
  DANGER: 'danger',
});

const runningIndicator = (workflowStatus) => (workflowStatus === WORKFLOW_STATUS.PAUSED
  ? { tone: TONE.MODIFIED, icon: 'approval', label: i18n._t('WorkflowPanel.STATUS_PAUSED', 'Awaiting approval') }
  : { tone: TONE.WARNING, icon: 'dot', label: i18n._t('WorkflowPanel.STATUS_ACTIVE', 'In Progress') });

/**
 * How each finished state is shown: its indicator, the bar's colour modifier
 * and what starting a new workflow would mean.
 */
const finishedPresentation = (state) => ({
  [FINISHED_STATE.CANCELLED]: {
    tone: TONE.DANGER,
    icon: 'cross',
    label: i18n._t('WorkflowPanel.STATUS_CANCELLED', 'Cancelled'),
    modifier: 'rejected',
    hint: i18n._t('WorkflowPanel.RESTART_HINT_CANCELLED', 'The workflow was cancelled. Start a new approval:'),
  },
  [FINISHED_STATE.REJECTED]: {
    tone: TONE.DANGER,
    icon: 'cross',
    label: i18n._t('WorkflowPanel.REJECTED', 'Rejected'),
    modifier: 'rejected',
    hint: i18n._t('WorkflowPanel.RESTART_HINT_REJECTED', 'Made the requested changes? Submit the content again:'),
  },
  [FINISHED_STATE.UNDECIDED]: {
    tone: TONE.MODIFIED,
    icon: 'dot',
    label: i18n._t('WorkflowPanel.FINISHED_WITHOUT_APPROVAL', 'Finished without approval'),
    modifier: '',
    hint: i18n._t(
      'WorkflowPanel.RESTART_HINT_UNDECIDED',
      'The workflow finished without approving the content. Start a new approval:'
    ),
  },
  [FINISHED_STATE.CHANGED]: {
    tone: TONE.MODIFIED,
    icon: 'dot',
    label: i18n._t('WorkflowPanel.NEEDS_APPROVAL', 'Needs a new approval'),
    modifier: '',
    hint: i18n._t(
      'WorkflowPanel.RESTART_HINT_CHANGED',
      'The content has changed since it was approved, so it needs a new approval:'
    ),
  },
  [FINISHED_STATE.PUBLISHED]: {
    tone: TONE.SUCCESS,
    icon: 'check',
    label: i18n._t('WorkflowPanel.PUBLISHED', 'Published'),
    modifier: 'published',
    hint: i18n._t('WorkflowPanel.RESTART_HINT', 'Start a new approval:'),
  },
  [FINISHED_STATE.APPROVED]: {
    tone: TONE.SUCCESS,
    icon: 'check',
    label: i18n._t('WorkflowPanel.STATUS_COMPLETE', 'Complete'),
    modifier: 'complete',
    hint: i18n._t('WorkflowPanel.RESTART_HINT', 'Start a new approval:'),
  },
}[state]);

const TransitionButtons = ({ transitions, onAction }) => transitions.map(([t, isForward]) => (
  <button
    key={t.id}
    name={WORKFLOW_FORM_ACTION.UPDATE}
    className={`workflow-bar__action-btn workflow-bar__action-btn--${transitionVariant(t, isForward)}`}
    onClick={(e) => onAction(e.currentTarget, t.id)}
    type="button"
  >
    {t.title}
  </button>
));

const RestartRow = ({ hint, workflows, onStartWorkflow }) => (
  <div className="workflow-bar__actions">
    <div className="workflow-bar__actions-left">
      <span className="workflow-bar__restart-hint">{hint}</span>
    </div>
    <div className="workflow-bar__actions-right">
      {workflows.map((wf) => (
        <button
          key={wf.id}
          name={WORKFLOW_FORM_ACTION.START}
          className={`workflow-bar__action-btn workflow-bar__action-btn--${TRANSITION_VARIANT.PRIMARY}`}
          onClick={(e) => onStartWorkflow && onStartWorkflow(e.currentTarget, wf.id)}
          type="button"
        >
          {wf.title}
        </button>
      ))}
    </div>
  </div>
);

const WorkflowStatusBar = ({
  data, detailsOpen, onViewDetails, onTransition, onStartWorkflow,
}) => {
  const [comment, setComment] = useState('');
  const [showComment, setShowComment] = useState(false);
  const commentRef = useRef(null);

  // The Comment button is replaced by the input, so focus moves with it.
  useEffect(() => {
    if (showComment && commentRef.current) {
      commentRef.current.focus();
    }
  }, [showComment]);

  if (!data || !data.instanceId) return null;

  const finishedState = resolveFinishedState(data);
  const isFinished = finishedState !== null;
  const presentation = isFinished ? finishedPresentation(finishedState) : runningIndicator(data.workflowStatus);
  const barModifier = presentation.modifier ? `workflow-bar--${presentation.modifier}` : '';

  // A finished workflow's status label already names its state, except when
  // approved content is waiting to be published.
  const showCurrent = Boolean(data.current) && (!isFinished || finishedState === FINISHED_STATE.APPROVED);

  const transitions = [
    ...(data.nextTransitions || []).map((t) => [t, true]),
    ...(data.backTransitions || []).map((t) => [t, false]),
  ];
  const availableWorkflows = data.availableWorkflows || [];
  const hasActions = !isFinished && transitions.length > 0;
  const allowCommenting = data.allowCommenting === true;

  const handleAction = (button, transitionId) => {
    if (onTransition) {
      onTransition(button, transitionId, comment);
    }
  };

  return (
    <section className={`workflow-bar ${barModifier}`} aria-label={i18n._t('WorkflowPanel.STATUS_LABEL', 'Workflow status')}>
      <div className="workflow-bar__top">
        <div className="workflow-bar__left">
          <span className={`workflow-bar__indicator workflow-bar__indicator--${presentation.tone}`} aria-hidden="true">
            <Icon name={presentation.icon} />
          </span>
          <span className="workflow-bar__status">{presentation.label}</span>
          {showCurrent && (
            <>
              <span className="workflow-bar__separator" aria-hidden="true">•</span>
              <span className="workflow-bar__current">{data.current}</span>
            </>
          )}
        </div>

        <div className="workflow-bar__center">
          <StepTracker
            steps={data.steps || []}
            currentIndex={data.currentIndex || 0}
            isRejected={isTurnedDown(finishedState)}
          />
        </div>

        <div className="workflow-bar__right">
          {data.assignedTo && (
            <span className="workflow-bar__assigned">
              {i18n._t('WorkflowPanel.ASSIGNED', 'Assigned:')} <strong>{data.assignedTo}</strong>
            </span>
          )}
          {data.canViewDetails && (
            <button
              className="workflow-bar__details-btn"
              onClick={onViewDetails}
              type="button"
              aria-haspopup="dialog"
              aria-expanded={Boolean(detailsOpen)}
            >
              {i18n._t('WorkflowPanel.VIEW_DETAILS', 'View Details')}
            </button>
          )}
        </div>
      </div>

      {hasActions && (
        <div className="workflow-bar__actions">
          <div className="workflow-bar__actions-left">
            {allowCommenting && showComment && (
              <input
                ref={commentRef}
                className="workflow-bar__comment-input"
                type="text"
                placeholder={i18n._t('WorkflowPanel.COMMENT_OPTIONAL', 'Add a comment (optional)…')}
                value={comment}
                onChange={(e) => setComment(e.target.value)}
                aria-label={i18n._t('WorkflowPanel.COMMENT_LABEL', 'Workflow comment')}
              />
            )}
            {allowCommenting && !showComment && (
              <button
                className="workflow-bar__comment-toggle"
                onClick={() => setShowComment(true)}
                type="button"
                title={i18n._t('WorkflowPanel.COMMENT_HINT', 'Add comment before action')}
              >
                <Icon name="comment" /> {i18n._t('WorkflowPanel.COMMENT', 'Comment')}
              </button>
            )}
          </div>

          <div className="workflow-bar__actions-right">
            <TransitionButtons transitions={transitions} onAction={handleAction} />
          </div>
        </div>
      )}

      {isFinished && availableWorkflows.length > 0 && (
        <RestartRow hint={presentation.hint} workflows={availableWorkflows} onStartWorkflow={onStartWorkflow} />
      )}
    </section>
  );
};

export default WorkflowStatusBar;
