import { ensureWorkflowEnds } from './workflowStages';

/**
 * Builder edits are kept apart from the steps as loaded, and tied to the
 * definition they were made on: { definition, steps }. Anything else, such as
 * a definition that has just loaded, means "unchanged", so the edit form is
 * written to only once the editor changes something.
 */
export const NO_EDIT = Object.freeze({ definition: null, steps: null });

/**
 * Whether `edit` holds changes to `definition`.
 *
 * @param {{definition: Object|null, steps: Array|null}} edit
 * @param {Object} definition as loaded
 * @returns {boolean}
 */
export const isEditOf = (edit, definition) => edit.definition === definition && edit.steps !== null;

/**
 * The steps in the shape the edit form posts.
 *
 * @param {Array} steps
 * @returns {Array}
 */
const toPostedShape = (steps) => steps.map((s) => ({
  id: s.id,
  title: s.title,
  type: s.type,
  config: s.config || {},
  transitions: s.transitions || [],
}));

/**
 * The steps as the edit form posts them, with every approval leading
 * somewhere.
 *
 * @param {Array} steps
 * @returns {Array}
 */
export const toPostedSteps = (steps) => toPostedShape(ensureWorkflowEnds(steps));

/**
 * What the builder writes into the edit form's state field.
 *
 * @param {{definition: Object|null, steps: Array|null}} edit
 * @param {Object} definition as loaded
 * @returns {string|null} JSON, or null when there is nothing to save
 */
export const postedState = (edit, definition) => {
  if (!definition.editable || !isEditOf(edit, definition)) {
    return null;
  }

  return JSON.stringify({ revision: definition.revision, steps: toPostedSteps(edit.steps) });
};

/**
 * Whether the save would create `step` or change its title or settings. The
 * server asks only those notify steps for a From address, so steps nobody
 * touched keep saving as they are.
 *
 * @param {Object} step
 * @param {Array} loadedSteps the steps as loaded
 * @returns {boolean}
 */
export const isNewOrChanged = (step, loadedSteps) => {
  const loaded = loadedSteps.find((s) => s.id === step.id);

  return !loaded
    || loaded.title !== step.title
    || JSON.stringify(loaded.config || {}) !== JSON.stringify(step.config || {});
};

/**
 * Steps a failed save left in the edit form, when they were made on the
 * definition as it was just loaded and differ from it. The CMS shows the
 * form again with what was posted, so these are the editor's unsaved
 * changes.
 *
 * @param {string} raw the state field's value
 * @param {Object} definition as loaded
 * @returns {Array|null} null when there is nothing to restore
 */
export const restorableSteps = (raw, definition) => {
  let state;
  try {
    state = JSON.parse(raw);
  } catch (e) {
    return null;
  }

  if (!state || !Array.isArray(state.steps) || state.revision !== definition.revision) {
    return null;
  }

  if (JSON.stringify(state.steps) === JSON.stringify(toPostedShape(definition.steps))) {
    return null;
  }

  // The posted shape leaves out what the server reports per step, such as
  // how many workflows are waiting at it.
  const loadedById = new Map(definition.steps.map((step) => [step.id, step]));
  return state.steps.map((step) => ({ ...(loadedById.get(step.id) || {}), ...step }));
};
