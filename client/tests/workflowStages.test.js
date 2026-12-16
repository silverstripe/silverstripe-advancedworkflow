import {
  STEP_TYPES,
  STAGE_KIND,
  buildStages,
  entryStepId,
  isRejectTransition,
  makeTransition,
  setDefaultTitles,
  TRANSITION_DECISION,
  TRANSITION_ROLE,
  insertReviewStage,
  insertPublishStage,
  removeStage,
  isRemovableStage,
  stageEntries,
  setSupportEnabled,
  appendApprovedSteps,
  appendAuthorNotification,
  ensureWorkflowEnds,
} from '../src/lib/workflowStages';

// A transition as the builder payload carries it.
const tx = (id, title, nextStepId, decision = TRANSITION_DECISION.NONE) => ({
  id,
  title,
  nextStepId,
  decision,
  transitionType: 'Active',
  userIds: [],
  groupIds: [],
});

const step = (id, title, type, transitions = []) => ({
  id,
  title,
  type,
  config: {},
  transitions,
});

// A two-stage review workflow, as the builder loads it:
// two review stages sharing one rejection path.
const exampleSteps = () => [
  step('1', 'Assign to Content Reviewers', STEP_TYPES.ASSIGN, [tx('t1', 'Notify', '2')]),
  step('2', 'Notify Content Reviewers', STEP_TYPES.NOTIFICATION, [tx('t2', 'Review', '3')]),
  step('3', 'Content Review', STEP_TYPES.APPROVAL, [tx('t3', 'Approve', '4', TRANSITION_DECISION.APPROVE), tx('t4', 'Reject', '9', TRANSITION_DECISION.REJECT)]),
  step('4', 'Assign to Senior Editors', STEP_TYPES.ASSIGN, [tx('t5', 'Notify', '5')]),
  step('5', 'Notify Senior Editors', STEP_TYPES.NOTIFICATION, [tx('t6', 'Sign-off', '6')]),
  step('6', 'Editorial Sign-off', STEP_TYPES.APPROVAL, [tx('t7', 'Approve', '7', TRANSITION_DECISION.APPROVE), tx('t8', 'Reject', '9', TRANSITION_DECISION.REJECT)]),
  step('7', 'Assign Initiator (Approved)', STEP_TYPES.ASSIGN, [tx('t9', 'Notify', '8')]),
  step('8', 'Notify Initiator (Approved)', STEP_TYPES.NOTIFICATION, []),
  step('9', 'Reject Changes', STEP_TYPES.CANCEL, [tx('t10', 'Assign', '10')]),
  step('10', 'Assign Initiator (Rejected)', STEP_TYPES.ASSIGN, [tx('t11', 'Notify', '11')]),
  step('11', 'Notify Initiator (Rejected)', STEP_TYPES.NOTIFICATION, []),
];

const allSteps = (m) => [
  ...m.stages.flatMap((s) => [...s.support, s.anchor]),
  ...m.rejection,
  ...m.approvedOutcome,
  ...m.otherSteps,
];

describe('buildStages projection', () => {
  it('returns empty buckets for empty input', () => {
    const empty = { stages: [], rejection: [], approvedOutcome: [], otherSteps: [], endSteps: [] };
    expect(buildStages([])).toEqual(empty);
    expect(buildStages(undefined)).toEqual(empty);
  });

  it('reconstructs the example workflow into two review stages + one shared rejection path', () => {
    const m = buildStages(exampleSteps());

    expect(m.stages).toHaveLength(2);
    expect(m.stages.every((s) => s.kind === STAGE_KIND.REVIEW)).toBe(true);
    expect(m.stages[0].anchor.id).toBe('3');
    expect(m.stages[0].support.map((s) => s.id)).toEqual(['1', '2']);
    expect(m.stages[0].approveTargetId).toBe('4');
    expect(m.stages[0].rejectTargetId).toBe('9');
    expect(m.stages[1].anchor.id).toBe('6');

    // Shared reject target appears exactly once across the whole model.
    const rejectIds = m.rejection.map((s) => s.id);
    expect(rejectIds.filter((id) => id === '9')).toHaveLength(1);
    expect(rejectIds.sort()).toEqual(['10', '11', '9']);

    // Trailing steps after the final gate are the "when approved" outcome.
    expect(m.approvedOutcome.map((s) => s.id)).toEqual(['7', '8']);
    expect(m.otherSteps).toEqual([]);
  });

  it('preserves object identity (ids/titles/transitions round-trip untouched)', () => {
    const input = exampleSteps();
    const m = buildStages(input);
    // Same references, so no data can be lost in projection.
    expect(m.stages[0].anchor).toBe(input[2]);
    expect(allSteps(m).sort((a, b) => a.id - b.id)).toEqual(input);
  });

  it('handles an approval with no reject transition', () => {
    const steps = [
      step('a', 'Assign', STEP_TYPES.ASSIGN, [tx('x1', 'Next', 'b')]),
      step('b', 'Approve', STEP_TYPES.APPROVAL, [tx('x2', 'Approve', '', TRANSITION_DECISION.APPROVE)]),
    ];
    const m = buildStages(steps);
    expect(m.stages).toHaveLength(1);
    expect(m.stages[0].rejectTargetId).toBe('');
    expect(m.rejection).toHaveLength(0);
  });

  it('routes setproperty / unpublish / lone orphans into otherSteps', () => {
    const steps = [
      step('p', 'Set a field', STEP_TYPES.SET_PROPERTY, []),
      step('u', 'Unpublish', STEP_TYPES.UNPUBLISH, []),
      step('o', 'Orphan assign', STEP_TYPES.ASSIGN, []),
    ];
    const m = buildStages(steps);
    expect(m.stages).toHaveLength(0);
    expect(m.otherSteps.map((s) => s.id).sort()).toEqual(['o', 'p', 'u']);
    // With no stage, trailing support is not an "approved" outcome.
    expect(m.approvedOutcome).toEqual([]);
  });

  it('routes a support step with multiple outgoing transitions into otherSteps (no data loss)', () => {
    const steps = [
      step('a', 'Fan-out assign', STEP_TYPES.ASSIGN, [tx('f1', 'Next', 'b'), tx('f2', 'Also', 'c')]),
      step('b', 'Approve', STEP_TYPES.APPROVAL, [tx('f3', 'Approve', '', TRANSITION_DECISION.APPROVE)]),
      step('c', 'Approve 2', STEP_TYPES.APPROVAL, [tx('f4', 'Approve', '', TRANSITION_DECISION.APPROVE)]),
    ];
    const m = buildStages(steps);
    const other = m.otherSteps.find((s) => s.id === 'a');
    expect(other).toBeDefined();
    expect(other.transitions).toHaveLength(2);
  });

  it('classifies reject transitions by their decision, never their title', () => {
    expect(isRejectTransition({ title: 'Approve changes', decision: TRANSITION_DECISION.REJECT })).toBe(true);
    expect(isRejectTransition({ title: 'Send back', decision: TRANSITION_DECISION.NONE })).toBe(false);
    expect(isRejectTransition({ title: 'Reject', decision: TRANSITION_DECISION.APPROVE })).toBe(false);
    expect(isRejectTransition({ title: 'Reject' })).toBe(false);
    expect(isRejectTransition(null)).toBe(false);
  });

  it('keeps a step titled "reject" on the approval path when nothing rejects into it', () => {
    const steps = [
      step('1', 'Review', STEP_TYPES.APPROVAL, [
        tx('a', 'Approve changes', '2', TRANSITION_DECISION.APPROVE),
        tx('r', 'Send back', '3', TRANSITION_DECISION.REJECT),
      ]),
      step('2', 'Notify reject team', STEP_TYPES.NOTIFICATION),
      step('3', 'Reject changes', STEP_TYPES.CANCEL),
    ];
    const m = buildStages(steps);

    expect(m.stages[0].approveTargetId).toBe('2');
    expect(m.rejection.map((s) => s.id)).toEqual(['3']);
  });
});

describe('pure stage operations', () => {
  it('insertReviewStage on empty steps creates a wired assign→notify→approval + cancel cluster', () => {
    const result = insertReviewStage([], {});
    expect(result).toHaveLength(4);
    expect(result.every((s) => s.id.startsWith('new-'))).toBe(true);

    const m = buildStages(result);
    expect(m.stages).toHaveLength(1);
    expect(m.stages[0].support.map((s) => s.type)).toEqual([STEP_TYPES.ASSIGN, STEP_TYPES.NOTIFICATION]);
    expect(m.rejection).toHaveLength(1);
    expect(m.rejection[0].type).toBe(STEP_TYPES.CANCEL);
    expect(m.stages[0].rejectTargetId).toBe(m.rejection[0].id);
  });

  it('insertReviewStage between two stages rewires the previous gate and reuses the shared reject path', () => {
    const before = exampleSteps();
    const result = insertReviewStage(before, { afterStageId: 'stage-3', beforeStageId: 'stage-6' });

    const m = buildStages(result);
    expect(m.stages).toHaveLength(3);

    // No new cancel step — the existing rejection path is reused.
    expect(result.filter((s) => s.type === STEP_TYPES.CANCEL)).toHaveLength(1);

    const newStage = m.stages[1];
    const entry = newStage.support[0];
    // Previous gate (step 3) now flows into the new stage's entry.
    const step3 = result.find((s) => s.id === '3');
    expect(step3.transitions.find((t) => t.title === 'Approve').nextStepId).toBe(entry.id);
    // New gate flows into the old successor (step 4) and rejects to the shared cancel (9).
    expect(newStage.approveTargetId).toBe('4');
    expect(newStage.rejectTargetId).toBe('9');
  });

  it('removeStage drops the whole stage, rewires the previous gate, and keeps the shared reject path', () => {
    const result = removeStage(exampleSteps(), 'stage-6');

    // Steps 4,5,6 gone; shared reject cluster 9,10,11 survives.
    expect(result.find((s) => s.id === '4')).toBeUndefined();
    expect(result.find((s) => s.id === '6')).toBeUndefined();
    expect(result.find((s) => s.id === '9')).toBeDefined();
    expect(result.find((s) => s.id === '10')).toBeDefined();

    // Previous gate (3) rewired to the removed stage's successor (7).
    const step3 = result.find((s) => s.id === '3');
    expect(step3.transitions.find((t) => t.title === 'Approve').nextStepId).toBe('7');

    // No dangling transition points at a removed step.
    const removed = new Set(['4', '5', '6']);
    const dangling = result.flatMap((s) => s.transitions).filter((t) => removed.has(t.nextStepId));
    expect(dangling).toHaveLength(0);
  });

  it('does not mutate the input array or its steps', () => {
    const input = exampleSteps();
    const snapshot = JSON.parse(JSON.stringify(input));
    removeStage(input, 'stage-6');
    insertReviewStage(input, { afterStageId: 'stage-3' });
    expect(input).toEqual(snapshot);
  });

  it('toggling notify off then on round-trips the stage to assign→notify→approval order', () => {
    const off = setSupportEnabled(exampleSteps(), 'stage-3', STEP_TYPES.NOTIFICATION, false);
    let m = buildStages(off);
    expect(m.stages[0].support.map((s) => s.type)).toEqual([STEP_TYPES.ASSIGN]);
    // Assign now flows straight into the gate.
    const assign = off.find((s) => s.id === '1');
    expect(assign.transitions[0].nextStepId).toBe('3');

    const on = setSupportEnabled(off, 'stage-3', STEP_TYPES.NOTIFICATION, true);
    m = buildStages(on);
    expect(m.stages[0].support.map((s) => s.type)).toEqual([STEP_TYPES.ASSIGN, STEP_TYPES.NOTIFICATION]);
  });

  it('insertReviewStage writes the given email into the new notify step', () => {
    const email = { emailSubject: 'Review: $Context.Title', emailTemplate: 'Please review $Context.Title' };
    const result = insertReviewStage([], {}, email);
    const notify = result.find((s) => s.type === STEP_TYPES.NOTIFICATION);

    expect(notify.config).toEqual(email);
  });

  it('insertReviewStage leaves the notify step unconfigured without an email', () => {
    const notify = insertReviewStage([], {}).find((s) => s.type === STEP_TYPES.NOTIFICATION);

    expect(notify.config).toEqual({});
  });

  it('turning notify on writes the given email into the new notify step only', () => {
    const email = { emailSubject: 'Review: $Context.Title', emailTemplate: 'Please review $Context.Title' };
    const off = setSupportEnabled(exampleSteps(), 'stage-3', STEP_TYPES.NOTIFICATION, false);
    const on = setSupportEnabled(off, 'stage-3', STEP_TYPES.NOTIFICATION, true, email);
    const added = on.find((s) => !off.some((o) => o.id === s.id));

    expect(added.type).toBe(STEP_TYPES.NOTIFICATION);
    expect(added.config).toEqual(email);

    const assignOff = setSupportEnabled(exampleSteps(), 'stage-3', STEP_TYPES.ASSIGN, false);
    const assignOn = setSupportEnabled(assignOff, 'stage-3', STEP_TYPES.ASSIGN, true, email);
    const assign = assignOn.find((s) => !assignOff.some((o) => o.id === s.id));

    expect(assign.config).toEqual({});
  });

  it('insertPublishStage appends a publish step wired from the last gate', () => {
    // Drop the trailing approved-path steps so the last stage is the gate.
    const steps = exampleSteps().filter((s) => !['7', '8'].includes(s.id));
    const result = insertPublishStage(steps, {});
    const m = buildStages(result);

    const publishStage = m.stages.find((s) => s.kind === STAGE_KIND.PUBLISH);
    expect(publishStage).toBeDefined();

    const lastGate = result.find((s) => s.id === '6');
    expect(lastGate.transitions.find((t) => t.title === 'Approve').nextStepId).toBe(publishStage.anchor.id);
  });
});

describe('workflow ends', () => {
  const singleStage = () => [
    step('1', 'Assign', STEP_TYPES.ASSIGN, [tx('t1', 'Next', '2')]),
    step('2', 'Notify', STEP_TYPES.NOTIFICATION, [tx('t2', 'Next', '3')]),
    step('3', 'Review', STEP_TYPES.APPROVAL, [tx('t3', 'Reject', '4', TRANSITION_DECISION.REJECT)]),
    step('4', 'Reject changes', STEP_TYPES.CANCEL),
  ];

  it('gives an approval with only a reject transition an approve transition to an end step', () => {
    const next = ensureWorkflowEnds(singleStage());
    const review = next.find((s) => s.id === '3');
    const end = next.find((s) => s.type === STEP_TYPES.END);

    expect(end).toBeDefined();
    expect(end.transitions).toEqual([]);
    expect(review.transitions).toHaveLength(2);
    expect(review.transitions.find((t) => !isRejectTransition(t)).nextStepId).toBe(end.id);
  });

  it('shares one end step between every approval that needs one', () => {
    const steps = insertReviewStage(singleStage(), { afterStageId: 'stage-3' })
      .map((s) => (s.id === '3' ? { ...s, transitions: s.transitions.filter(isRejectTransition) } : s));

    const next = ensureWorkflowEnds(steps);

    expect(next.filter((s) => s.type === STEP_TYPES.END)).toHaveLength(1);
  });

  it('leaves approvals that already lead somewhere alone', () => {
    const steps = exampleSteps();

    expect(ensureWorkflowEnds(steps)).toEqual(steps);
  });

  it('drops end steps nothing leads to any more', () => {
    const steps = ensureWorkflowEnds(singleStage());
    const end = steps.find((s) => s.type === STEP_TYPES.END);
    const rewired = steps.map((s) => (s.id === '3'
      ? { ...s, transitions: s.transitions.filter((t) => t.nextStepId !== end.id) }
      : s));
    rewired.push(step('5', 'Approved', STEP_TYPES.END));

    const next = ensureWorkflowEnds(rewired);

    expect(next.find((s) => s.id === '5')).toBeUndefined();
    expect(next.filter((s) => s.type === STEP_TYPES.END)).toHaveLength(1);
  });

  it('drops an end step left first in the list with nothing leading into it', () => {
    const steps = ensureWorkflowEnds(singleStage());
    const end = steps.find((s) => s.type === STEP_TYPES.END);
    const withEndFirst = [end, ...steps.filter((s) => s.type === STEP_TYPES.CANCEL)];

    const next = ensureWorkflowEnds(withEndFirst);

    expect(next.find((s) => s.type === STEP_TYPES.END)).toBeUndefined();
    expect(next.map((s) => s.type)).toEqual([STEP_TYPES.CANCEL]);
  });

  it('shows a transition into an end step as the end of the workflow, not as a step', () => {
    const m = buildStages(ensureWorkflowEnds(singleStage()));

    expect(m.stages).toHaveLength(1);
    expect(m.stages[0].approveTargetId).toBe('');
    expect(m.endSteps).toHaveLength(1);
    expect(m.otherSteps).toEqual([]);
    expect(m.approvedOutcome).toEqual([]);
  });

  it('shows an end step with no way in as an ordinary step', () => {
    const m = buildStages([...singleStage(), step('9', 'Hand built', STEP_TYPES.END)]);

    expect(m.endSteps).toEqual([]);
    expect(m.approvedOutcome.map((s) => s.id).concat(m.otherSteps.map((s) => s.id))).toContain('9');
  });
});

describe('appendApprovedSteps', () => {
  const notify = [{ type: STEP_TYPES.NOTIFICATION }];

  it('runs steps after the final approval instead of ending there', () => {
    const steps = ensureWorkflowEnds([
      step('1', 'Review', STEP_TYPES.APPROVAL, [tx('t1', 'Reject', '2', TRANSITION_DECISION.REJECT)]),
      step('2', 'Reject changes', STEP_TYPES.CANCEL),
    ]);

    const next = ensureWorkflowEnds(appendApprovedSteps(steps, notify));
    const m = buildStages(next);
    const added = next.find((s) => s.type === STEP_TYPES.NOTIFICATION);

    expect(m.stages[0].approveTargetId).toBe(added.id);
    expect(m.approvedOutcome.map((s) => s.id)).toEqual([added.id]);
    expect(added.transitions).toEqual([]);
    expect(next.find((s) => s.type === STEP_TYPES.END)).toBeUndefined();
  });

  it('adds after the steps that already run on approval', () => {
    const next = appendApprovedSteps(exampleSteps(), notify);
    const added = next.find((s) => !exampleSteps().some((e) => e.id === s.id));

    expect(next.find((s) => s.id === '8').transitions[0].nextStepId).toBe(added.id);
    expect(buildStages(next).approvedOutcome.map((s) => s.id)).toEqual(['7', '8', added.id]);
  });

  it('keeps existing transition ids on the step it follows', () => {
    const next = appendApprovedSteps(exampleSteps(), notify);

    expect(next.find((s) => s.id === '6').transitions.map((t) => t.id)).toEqual(['t7', 't8']);
  });

  it('does nothing without a stage', () => {
    const steps = [step('1', 'Notify', STEP_TYPES.NOTIFICATION)];

    expect(appendApprovedSteps(steps, notify)).toEqual(steps);
  });
});

describe('appendAuthorNotification', () => {
  it('assigns the author before emailing them', () => {
    const steps = ensureWorkflowEnds([
      step('1', 'Review', STEP_TYPES.APPROVAL, [tx('t1', 'Reject', '2', TRANSITION_DECISION.REJECT)]),
      step('2', 'Reject changes', STEP_TYPES.CANCEL),
    ]);

    const next = ensureWorkflowEnds(appendAuthorNotification(steps, {
      assignTitle: 'Assign the author',
      notifyTitle: 'Notify the author',
      emailSubject: 'Approved: $Context.Title',
      emailTemplate: 'Your changes were approved.',
    }));
    const [assign, notify] = buildStages(next).approvedOutcome;

    expect(assign.type).toBe(STEP_TYPES.ASSIGN);
    expect(assign.title).toBe('Assign the author');
    expect(assign.config.assignInitiator).toBe(true);
    expect(assign.transitions[0].nextStepId).toBe(notify.id);
    expect(notify.type).toBe(STEP_TYPES.NOTIFICATION);
    // Notify steps without an email body send nothing.
    expect(notify.config.emailTemplate).toBe('Your changes were approved.');
    expect(notify.config.emailSubject).toBe('Approved: $Context.Title');
  });
});

describe('new transitions', () => {
  afterEach(() => setDefaultTitles({}, {
    [TRANSITION_ROLE.NEXT]: 'Next',
    [TRANSITION_ROLE.APPROVE]: 'Approve',
    [TRANSITION_ROLE.REJECT]: 'Reject',
  }));

  it('records what each role decides', () => {
    expect(makeTransition(TRANSITION_ROLE.APPROVE, 'x').decision).toBe(TRANSITION_DECISION.APPROVE);
    expect(makeTransition(TRANSITION_ROLE.REJECT, 'x').decision).toBe(TRANSITION_DECISION.REJECT);
    expect(makeTransition(TRANSITION_ROLE.NEXT, 'x').decision).toBe(TRANSITION_DECISION.NONE);
  });

  it('wires a new stage with an approve and a reject decision', () => {
    const gate = insertReviewStage([], {}).find((s) => s.type === STEP_TYPES.APPROVAL);

    expect(gate.transitions.map((t) => t.decision)).toEqual([TRANSITION_DECISION.REJECT]);
    const withEnd = ensureWorkflowEnds([...insertReviewStage([], {})]).find((s) => s.type === STEP_TYPES.APPROVAL);
    expect(withEnd.transitions.map((t) => t.decision).sort()).toEqual(
      [TRANSITION_DECISION.APPROVE, TRANSITION_DECISION.REJECT]
    );
  });

  it('uses the titles it is given', () => {
    setDefaultTitles({ [STEP_TYPES.APPROVAL]: 'Revue' }, { [TRANSITION_ROLE.REJECT]: 'Refuser' });
    const gate = insertReviewStage([], {}).find((s) => s.type === STEP_TYPES.APPROVAL);

    expect(gate.title).toBe('Revue');
    expect(gate.transitions[0].title).toBe('Refuser');
  });
});

describe('insertReviewStage with a publish stage', () => {
  it('adds the new review before publishing, not after', () => {
    const withPublish = insertPublishStage(exampleSteps(), {});
    const publishStage = buildStages(withPublish).stages.find((s) => s.kind === STAGE_KIND.PUBLISH);

    const next = insertReviewStage(withPublish, { afterStageId: publishStage.id });
    const stages = buildStages(next).stages;

    expect(stages.map((s) => s.kind)).toEqual([
      STAGE_KIND.REVIEW, STAGE_KIND.REVIEW, STAGE_KIND.REVIEW, STAGE_KIND.PUBLISH,
    ]);
    expect(stages[2].approveTargetId).toBe(entryStepId(stages[3]));
    expect(next.find((s) => s.id === '6').transitions.find((t) => t.id === 't7').nextStepId)
      .toBe(entryStepId(stages[2]));
  });
});

describe('insertPublishStage', () => {
  it('keeps the steps that ran on approval, after publishing', () => {
    const next = insertPublishStage(exampleSteps(), {});
    const publish = next.find((s) => s.type === STEP_TYPES.PUBLISH);

    expect(next.find((s) => s.id === '6').transitions.find((t) => t.id === 't7').nextStepId).toBe(publish.id);
    expect(publish.transitions[0].nextStepId).toBe('7');
  });
});

describe('insertReviewStage list order', () => {
  it('adds a stage at the end ahead of the steps that run on approval', () => {
    const single = insertReviewStage([]);
    const withAuthor = appendAuthorNotification(single, {
      assignTitle: 'Assign the author', notifyTitle: 'Notify the author', emailSubject: 's', emailTemplate: 'b',
    });
    const firstStage = buildStages(withAuthor).stages[0];

    const m = buildStages(insertReviewStage(withAuthor, { afterStageId: firstStage.id }));

    expect(m.stages).toHaveLength(2);
    expect(m.stages[1].support.map((s) => s.type)).toEqual([STEP_TYPES.ASSIGN, STEP_TYPES.NOTIFICATION]);
    expect(m.approvedOutcome.map((s) => s.title)).toEqual(['Assign the author', 'Notify the author']);
  });

  it('makes a stage added before the first one reachable from what led into it', () => {
    const steps = [
      step('1', 'Set status', STEP_TYPES.SET_PROPERTY, [tx('t1', 'Next', '3')]),
      step('3', 'Review', STEP_TYPES.APPROVAL, [
        tx('t3', 'Approve', '', TRANSITION_DECISION.APPROVE), tx('t4', 'Reject', '4', TRANSITION_DECISION.REJECT),
      ]),
      step('4', 'Reject changes', STEP_TYPES.CANCEL),
    ];
    const firstStage = buildStages(steps).stages[0];

    const next = insertReviewStage(steps, { beforeStageId: firstStage.id });
    const newEntry = entryStepId(buildStages(next).stages[0]);

    expect(next.find((s) => s.id === '1').transitions[0].nextStepId).toBe(newEntry);
    expect(next.find((s) => s.id === '3').transitions[1].nextStepId).toBe('4');
  });
});

describe('removing stages and steps', () => {
  it('keeps the only review stage', () => {
    const steps = insertReviewStage([]);
    const m = buildStages(steps);

    expect(isRemovableStage(m, m.stages[0])).toBe(false);
    expect(removeStage(steps, m.stages[0].id)).toEqual(steps);
  });

  it('removes a review stage while another remains', () => {
    const m = buildStages(exampleSteps());

    expect(isRemovableStage(m, m.stages[1])).toBe(true);
  });

  it('drops transitions into a removed support step that led nowhere', () => {
    const steps = [
      step('1', 'Assign', STEP_TYPES.ASSIGN, [tx('t1', 'Notify', '2')]),
      step('2', 'Notify', STEP_TYPES.NOTIFICATION),
      step('3', 'Review', STEP_TYPES.APPROVAL, [
        tx('t3', 'Approve', '2', TRANSITION_DECISION.APPROVE), tx('t4', 'Reject', '4', TRANSITION_DECISION.REJECT),
      ]),
      step('4', 'Reject changes', STEP_TYPES.CANCEL),
    ];
    const stage = buildStages(steps).stages.find((s) => s.support.some((x) => x.id === '2'));
    expect(stage).toBeDefined();

    const next = setSupportEnabled(steps, stage.id, STEP_TYPES.NOTIFICATION, false);

    expect(next.flatMap((s) => s.transitions).some((t) => t.nextStepId === '')).toBe(false);
  });
});

describe('removing the publish stage', () => {
  it('hands the steps that ran after publishing back to the last review', () => {
    const copy = {
      assignTitle: 'Assign the author', notifyTitle: 'Notify the author', emailSubject: 's', emailTemplate: 'b',
    };
    const withAuthor = appendAuthorNotification(insertReviewStage([]), copy);
    const withPublish = insertPublishStage(withAuthor, {});
    const publishStage = buildStages(withPublish).stages.find((s) => s.kind === STAGE_KIND.PUBLISH);

    const next = ensureWorkflowEnds(removeStage(withPublish, publishStage.id));
    const m = buildStages(next);
    const authorAssign = next.find((s) => s.title === 'Assign the author');

    expect(m.stages).toHaveLength(1);
    expect(m.stages[0].approveTargetId).toBe(authorAssign.id);
    expect(next.some((s) => s.type === STEP_TYPES.END && !s.transitions.length
      && !next.some((o) => o.transitions.some((t) => t.nextStepId === s.id)))).toBe(false);
  });
});

describe('stageEntries', () => {
  it('names each stage by its number and the step it waits at', () => {
    const entries = stageEntries(buildStages(exampleSteps()));

    expect(entries.get('1')).toEqual({ number: 1, title: 'Content Review' });
    expect(entries.get('4')).toEqual({ number: 2, title: 'Editorial Sign-off' });
  });
});
