import React from 'react';
import i18n from 'i18n';
import Icon from './Icon';

export const STEP_STATUS = Object.freeze({
  COMPLETED: 'completed',
  ACTIVE: 'active',
  PENDING: 'pending',
  REJECTED: 'rejected',
  SKIPPED: 'skipped',
});

const statusLabel = (status) => ({
  [STEP_STATUS.COMPLETED]: i18n._t('WorkflowPanel.STEP_COMPLETED', 'Completed'),
  [STEP_STATUS.ACTIVE]: i18n._t('WorkflowPanel.STEP_CURRENT', 'Current step'),
  [STEP_STATUS.PENDING]: i18n._t('WorkflowPanel.STEP_PENDING', 'Pending'),
  [STEP_STATUS.REJECTED]: i18n._t('WorkflowPanel.STEP_REJECTED', 'Rejected'),
  [STEP_STATUS.SKIPPED]: i18n._t('WorkflowPanel.STEP_SKIPPED', 'Not reached'),
}[status] || status);

const dotMark = (status, number, compact) => {
  if (status === STEP_STATUS.COMPLETED) return <Icon name="check" />;
  if (status === STEP_STATUS.REJECTED) return <Icon name="cross" />;
  return compact ? null : number;
};

/**
 * The server sends each step's status; the position-based fallback covers
 * steps without one.
 */
const stepStatus = (step, index, currentIndex, isRejected) => {
  if (step.status) {
    return step.status;
  }
  if (index < currentIndex) return STEP_STATUS.COMPLETED;
  if (index === currentIndex) return isRejected ? STEP_STATUS.REJECTED : STEP_STATUS.ACTIVE;
  return STEP_STATUS.PENDING;
};

/**
 * The line between two steps shows whether the workflow travelled it: not
 * when either end is still to come or was never reached, in the rejection colour when it led to
 * or from a rejection, and as completed otherwise.
 */
const NOT_TRAVELLED = Object.freeze([STEP_STATUS.PENDING, STEP_STATUS.SKIPPED]);

export const connectorStatus = (fromStatus, toStatus) => {
  if (NOT_TRAVELLED.includes(fromStatus) || NOT_TRAVELLED.includes(toStatus)) return STEP_STATUS.PENDING;
  if (fromStatus === STEP_STATUS.REJECTED || toStatus === STEP_STATUS.REJECTED) return STEP_STATUS.REJECTED;
  return STEP_STATUS.COMPLETED;
};

/**
 * The workflow's steps as an ordered list. Each step's state is given in
 * text as well as by its icon and colour, and the current step carries
 * aria-current. The compact variant hides the labels on screen only.
 */
const StepTracker = ({
  steps, currentIndex, compact = false, isRejected = false,
}) => {
  if (!steps || steps.length === 0) return null;

  const statuses = steps.map((step, i) => stepStatus(step, i, currentIndex, isRejected));

  const list = (
    <ol
      className={`workflow-tracker workflow-tracker--${compact ? 'compact' : 'full'}`}
      aria-label={i18n._t('WorkflowPanel.PROGRESS_LABEL', 'Workflow progress')}
    >
      {steps.map((step, i) => {
        const status = statuses[i];
        const stateText = statusLabel(status);

        return (
          <li
            key={step.id}
            className={`workflow-tracker__step workflow-tracker__step--${status}`}
            aria-current={i === currentIndex ? 'step' : undefined}
            title={`${step.title} — ${stateText}`}
          >
            <span className="workflow-tracker__dot" aria-hidden="true">{dotMark(status, i + 1, compact)}</span>
            <span className="workflow-tracker__label">{step.title}</span>
            <span className="workflow-tracker__state">{`, ${stateText}`}</span>
            {i < steps.length - 1 && (
              <span
                className={`workflow-tracker__connector workflow-tracker__connector--${
                  connectorStatus(status, statuses[i + 1])
                }`}
                aria-hidden="true"
              />
            )}
          </li>
        );
      })}
    </ol>
  );

  if (!compact) {
    return list;
  }

  return (
    <div className="workflow-tracker__group">
      {list}
      <span className="workflow-tracker__count" aria-hidden="true">
        {i18n.inject(
          i18n._t('WorkflowPanel.STEP_COUNT', 'Step {current} of {total}'),
          { current: currentIndex + 1, total: steps.length }
        )}
      </span>
    </div>
  );
};

export default StepTracker;
