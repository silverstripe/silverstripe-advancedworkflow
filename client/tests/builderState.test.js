import {
  NO_EDIT, isNewOrChanged, postedState, restorableSteps, toPostedSteps,
} from '../src/lib/builderState';
import { ensureWorkflowEnds, insertReviewStage } from '../src/lib/workflowStages';

// A one-stage workflow as the server returns it: numbered ids, and how many
// workflows wait at each step.
const loadedDefinition = () => {
  const built = ensureWorkflowEnds(insertReviewStage([]));
  const idMap = new Map(built.map((s, i) => [s.id, String(i + 1)]));
  return {
    revision: 'r1',
    editable: true,
    steps: built.map((s) => ({
      ...s,
      id: idMap.get(s.id),
      runningCount: 0,
      transitions: s.transitions.map((t) => ({ ...t, nextStepId: idMap.get(t.nextStepId) || t.nextStepId })),
    })),
  };
};

describe('postedState', () => {
  it('writes nothing for a definition that has just loaded', () => {
    expect(postedState(NO_EDIT, loadedDefinition())).toBeNull();
  });

  it('writes nothing for edits made on a definition loaded before', () => {
    const before = loadedDefinition();
    const edit = { definition: before, steps: [] };

    expect(postedState(edit, loadedDefinition())).toBeNull();
  });

  it('writes nothing for a definition the builder cannot edit', () => {
    const definition = { ...loadedDefinition(), editable: false };

    expect(postedState({ definition, steps: definition.steps }, definition)).toBeNull();
  });

  it('writes edits with the revision they were made on', () => {
    const definition = loadedDefinition();
    const steps = definition.steps.map((s, i) => (i === 0 ? { ...s, title: 'Changed' } : s));

    const state = JSON.parse(postedState({ definition, steps }, definition));

    expect(state.revision).toBe('r1');
    expect(state.steps[0].title).toBe('Changed');
    expect(state.steps[0]).not.toHaveProperty('runningCount');
  });
});

describe('restorableSteps', () => {
  it('restores the changes a failed save left in the form', () => {
    const definition = loadedDefinition();
    const changed = definition.steps.map((s, i) => (i === 0 ? { ...s, title: 'Changed' } : s));
    const raw = JSON.stringify({ revision: 'r1', steps: toPostedSteps(changed) });

    const restored = restorableSteps(raw, definition);

    expect(restored[0].title).toBe('Changed');
    expect(restored[0].runningCount).toBe(0);
  });

  it('ignores changes made on other steps than the ones loaded', () => {
    const definition = loadedDefinition();
    const raw = JSON.stringify({ revision: 'stale', steps: [] });

    expect(restorableSteps(raw, definition)).toBeNull();
  });

  it('ignores a state that matches the loaded steps', () => {
    const definition = loadedDefinition();
    const raw = JSON.stringify({ revision: 'r1', steps: toPostedSteps(definition.steps) });

    expect(restorableSteps(raw, definition)).toBeNull();
  });

  it('ignores an empty or unreadable field', () => {
    expect(restorableSteps('', loadedDefinition())).toBeNull();
    expect(restorableSteps('{', loadedDefinition())).toBeNull();
  });
});

describe('isNewOrChanged', () => {
  const loaded = [{ id: '1', title: 'Notify', config: { emailFrom: '', emailSubject: 'Hi' } }];

  it('is false for a step saved as it was loaded', () => {
    expect(isNewOrChanged({ ...loaded[0], config: { ...loaded[0].config } }, loaded)).toBe(false);
  });

  it('is true for a changed setting or title, and for a new step', () => {
    expect(isNewOrChanged({ ...loaded[0], config: { emailFrom: '', emailSubject: 'Bye' } }, loaded)).toBe(true);
    expect(isNewOrChanged({ ...loaded[0], title: 'Email' }, loaded)).toBe(true);
    expect(isNewOrChanged({ id: 'new-1', title: 'Notify', config: {} }, loaded)).toBe(true);
  });
});
