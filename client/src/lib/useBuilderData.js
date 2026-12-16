import { useCallback, useEffect, useRef, useState } from 'react';
import { ENDPOINT, getJson } from './api';
import { classifyLoadFailure } from './workflowResponse';

// Whether a request the builder depends on has been answered. The builder
// must not render its empty state, or allow saving, until the steps have
// loaded: saving an unloaded builder would delete the definition's steps.
export const LOAD_STATE = Object.freeze({
  LOADING: 'loading',
  READY: 'ready',
  FAILED: 'failed',
});

const EMPTY_META = Object.freeze({ groups: {}, requiresSender: false });

const EMPTY_DEFINITION = Object.freeze({
  steps: [],
  revision: '',
  userLabels: {},
  editable: true,
  problems: [],
  canDeleteSteps: true,
});

/**
 * Loads what the builder edits: the definition's steps (with whether the
 * builder can model them) and the site's options (groups, whether notify
 * steps need a sender). Each request reports its own failure so the builder
 * can offer a retry instead of showing an empty list.
 *
 * @param {string|number|null} definitionId
 * @returns {Object}
 */
export default function useBuilderData(definitionId) {
  const [definition, setDefinition] = useState(EMPTY_DEFINITION);
  const [loadState, setLoadState] = useState(definitionId ? LOAD_STATE.LOADING : LOAD_STATE.READY);
  const [loadFailure, setLoadFailure] = useState(null);
  const [meta, setMeta] = useState(EMPTY_META);
  const [metaState, setMetaState] = useState(LOAD_STATE.LOADING);
  // The steps as loaded; anything else is an unsaved change.
  const loadedStepsRef = useRef(EMPTY_DEFINITION.steps);

  const loadMeta = useCallback(() => {
    setMetaState(LOAD_STATE.LOADING);
    getJson(ENDPOINT.WORKFLOW_META)
      .then(({ ok, data }) => {
        if (!ok || !data) throw new Error('workflowMeta');
        setMeta({ ...EMPTY_META, ...data });
        setMetaState(LOAD_STATE.READY);
      })
      .catch(() => setMetaState(LOAD_STATE.FAILED));
  }, []);

  const loadDefinition = useCallback(() => {
    if (!definitionId) return;

    setLoadState(LOAD_STATE.LOADING);
    setLoadFailure(null);
    getJson(ENDPOINT.LOAD_DEFINITION, { ID: definitionId })
      .then(({ ok, status, data }) => {
        if (!ok || !data || data.error) {
          setLoadFailure(classifyLoadFailure(status));
          setLoadState(LOAD_STATE.FAILED);
          return;
        }
        const loaded = {
          ...EMPTY_DEFINITION,
          ...data,
          steps: Array.isArray(data.steps) ? data.steps : [],
          problems: Array.isArray(data.problems) ? data.problems : [],
        };
        loadedStepsRef.current = loaded.steps;
        setDefinition(loaded);
        setLoadState(LOAD_STATE.READY);
      })
      .catch(() => {
        setLoadFailure(classifyLoadFailure(null));
        setLoadState(LOAD_STATE.FAILED);
      });
  }, [definitionId]);

  // Rejects on failure so the user search can say so rather than show
  // "No matches".
  const searchUsers = useCallback(
    (term) => getJson(ENDPOINT.SEARCH_USERS, { term }).then(({ ok, data }) => {
      if (!ok || !Array.isArray(data)) throw new Error('searchUsers');
      return data;
    }),
    []
  );

  useEffect(() => {
    loadMeta();
    loadDefinition();
  }, [loadMeta, loadDefinition]);

  return {
    definition,
    loadState,
    loadFailure,
    loadDefinition,
    loadedStepsRef,
    meta,
    metaState,
    loadMeta,
    searchUsers,
  };
}
