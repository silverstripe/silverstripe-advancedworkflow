/**
 * The state a finished workflow left the record in, as reported by the
 * `workflowData` payload's flags. The order matters: a cancelled workflow is
 * never also approved, and changed content no longer counts as published.
 */
export const FINISHED_STATE = Object.freeze({
  CANCELLED: 'cancelled',
  REJECTED: 'rejected',
  UNDECIDED: 'undecided',
  CHANGED: 'changed',
  PUBLISHED: 'published',
  APPROVED: 'approved',
});

export const WORKFLOW_STATUS = Object.freeze({
  ACTIVE: 'Active',
  PAUSED: 'Paused',
  COMPLETE: 'Complete',
  CANCELLED: 'Cancelled',
});

/**
 * @param {Object|null} data The workflowData payload.
 * @returns {boolean}
 */
export const isWorkflowFinished = (data) => Boolean(data) && (
  data.workflowStatus === WORKFLOW_STATUS.COMPLETE || data.workflowStatus === WORKFLOW_STATUS.CANCELLED
);

/**
 * @param {Object|null} data The workflowData payload.
 * @returns {string|null} One of FINISHED_STATE, or null while the workflow runs.
 */
export const resolveFinishedState = (data) => {
  if (!isWorkflowFinished(data)) {
    return null;
  }

  if (data.isCancelled === true || data.workflowStatus === WORKFLOW_STATUS.CANCELLED) {
    return FINISHED_STATE.CANCELLED;
  }
  if (data.isRejected === true) {
    return FINISHED_STATE.REJECTED;
  }
  if (data.isUndecided === true) {
    return FINISHED_STATE.UNDECIDED;
  }
  if (data.isChangedSinceApproval === true) {
    return FINISHED_STATE.CHANGED;
  }
  if (data.isPublished === true) {
    return FINISHED_STATE.PUBLISHED;
  }

  return FINISHED_STATE.APPROVED;
};

/** States in which the content was turned down, shown in the rejection style. */
export const isTurnedDown = (state) => state === FINISHED_STATE.REJECTED || state === FINISHED_STATE.CANCELLED;
