import {
  FINISHED_STATE,
  WORKFLOW_STATUS,
  isTurnedDown,
  isWorkflowFinished,
  resolveFinishedState,
} from '../src/lib/workflowState';

const complete = (flags = {}) => ({ workflowStatus: WORKFLOW_STATUS.COMPLETE, ...flags });

describe('resolveFinishedState', () => {
  it.each([null, { workflowStatus: WORKFLOW_STATUS.ACTIVE }, { workflowStatus: WORKFLOW_STATUS.PAUSED }])(
    'has no finished state while the workflow runs (%p)',
    (data) => {
      expect(resolveFinishedState(data)).toBeNull();
      expect(isWorkflowFinished(data)).toBe(false);
    }
  );

  it('reports a cancelled workflow as cancelled', () => {
    expect(resolveFinishedState({ workflowStatus: WORKFLOW_STATUS.CANCELLED })).toBe(FINISHED_STATE.CANCELLED);
    expect(resolveFinishedState(complete({ isCancelled: true }))).toBe(FINISHED_STATE.CANCELLED);
  });

  it('reports rejected and undecided outcomes', () => {
    expect(resolveFinishedState(complete({ isRejected: true }))).toBe(FINISHED_STATE.REJECTED);
    expect(resolveFinishedState(complete({ isUndecided: true }))).toBe(FINISHED_STATE.UNDECIDED);
  });

  it('reports changed content before published content', () => {
    expect(resolveFinishedState(complete({ isChangedSinceApproval: true, isPublished: true })))
      .toBe(FINISHED_STATE.CHANGED);
    expect(resolveFinishedState(complete({ isPublished: true }))).toBe(FINISHED_STATE.PUBLISHED);
  });

  it('reports approved content that is not yet published', () => {
    expect(resolveFinishedState(complete())).toBe(FINISHED_STATE.APPROVED);
  });
});

describe('isTurnedDown', () => {
  it('covers rejected and cancelled only', () => {
    expect(isTurnedDown(FINISHED_STATE.REJECTED)).toBe(true);
    expect(isTurnedDown(FINISHED_STATE.CANCELLED)).toBe(true);
    expect(isTurnedDown(FINISHED_STATE.UNDECIDED)).toBe(false);
    expect(isTurnedDown(null)).toBe(false);
  });
});
