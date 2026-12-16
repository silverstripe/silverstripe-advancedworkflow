import React, { useEffect, useState, useCallback } from 'react';
import i18n from 'i18n';
import WorkflowStatusBar from './WorkflowStatusBar';
import WorkflowDetailPanel from './WorkflowDetailPanel';
import Icon from './Icon';
import {
  classifyWorkflowResponse,
  RESPONSE_DENIED,
  RESPONSE_FAILED,
  RESPONSE_NOT_APPLICABLE,
  RESPONSE_OK,
} from '../lib/workflowResponse';
import submitWorkflowAction, { WORKFLOW_FORM_ACTION, WORKFLOW_FORM_FIELD } from '../lib/cmsForm';
import { TRANSITION_VARIANT } from '../lib/transitionVariant';
import { ENDPOINT, getJson } from '../lib/api';

const loadErrorMessage = (outcome) => (outcome === RESPONSE_DENIED
  ? i18n._t(
    'WorkflowPanel.LOAD_DENIED',
    'Your session may have expired, so the workflow status could not be loaded. Reload the page to sign in again.'
  )
  : i18n._t('WorkflowPanel.LOAD_ERROR', 'Unable to load workflow status.'));

const WorkflowPanel = ({ recordID, className }) => {
  const [data, setData] = useState(null);
  const [detailOpen, setDetailOpen] = useState(false);
  const [error, setError] = useState(null);
  const [loading, setLoading] = useState(true);

  // A retry keeps the error on screen until it is answered, so focus stays
  // on its "Try again" button rather than being lost with it.
  const load = useCallback((isRetry = false) => {
    if (!isRetry) setLoading(true);
    getJson(ENDPOINT.WORKFLOW_DATA, { ID: recordID, ClassName: className })
      .then(({ status, data: result }) => {
        const outcome = classifyWorkflowResponse(status);

        setData(outcome === RESPONSE_OK ? result : null);
        setError(outcome === RESPONSE_OK || outcome === RESPONSE_NOT_APPLICABLE ? null : outcome);
      })
      .catch(() => {
        setData(null);
        setError(RESPONSE_FAILED);
      })
      .finally(() => {
        setLoading(false);
      });
  }, [recordID, className]);

  useEffect(() => {
    load();
  }, [load]);

  // Workflow actions go through the edit form so unsaved edits are kept and
  // the form reloads (read-only once the workflow owns the record).
  const handleTransition = (button, transitionId, comment) => {
    submitWorkflowAction(button, {
      [WORKFLOW_FORM_FIELD.TRANSITION_ID]: transitionId,
      [WORKFLOW_FORM_FIELD.COMMENT]: comment || '',
    });
  };

  const handleStartWorkflow = (button, definitionId) => {
    submitWorkflowAction(button, {
      [WORKFLOW_FORM_FIELD.DEFINITION_ID]: definitionId,
    });
  };

  if (loading) {
    return null;
  }

  if (error) {
    return (
      <div className="workflow-panel workflow-panel--error" role="alert">
        <span>{loadErrorMessage(error)}</span>
        {error === RESPONSE_FAILED && (
          <button type="button" className="workflow-panel__retry" onClick={() => load(true)}>
            {i18n._t('WorkflowPanel.TRY_AGAIN', 'Try again')}
          </button>
        )}
      </div>
    );
  }

  // No active workflow — show start button if definitions are available
  if (!data || data.workflow === null || (!data.current && !data.instanceId)) {
    const availableWorkflows = data?.availableWorkflows || [];

    if (availableWorkflows.length === 0) {
      return null;
    }

    return (
      <div className="workflow-panel">
        <div className="workflow-bar workflow-bar--start" role="status">
          <div className="workflow-bar__top">
            <div className="workflow-bar__left">
              <span className="workflow-bar__indicator workflow-bar__indicator--info" aria-hidden="true"><Icon name="circle" /></span>
              <span className="workflow-bar__status">{i18n._t('WorkflowPanel.NO_ACTIVE_WORKFLOW', 'No active workflow')}</span>
            </div>
            <div className="workflow-bar__right">
              {availableWorkflows.map((wf) => (
                <button
                  key={wf.id}
                  name={WORKFLOW_FORM_ACTION.START}
                  className={`workflow-bar__action-btn workflow-bar__action-btn--${TRANSITION_VARIANT.PRIMARY}`}
                  onClick={(e) => handleStartWorkflow(e.currentTarget, wf.id)}
                  type="button"
                >
                  {wf.title}
                </button>
              ))}
            </div>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div className="workflow-panel">
      <WorkflowStatusBar
        data={data}
        detailsOpen={detailOpen}
        onViewDetails={() => setDetailOpen(true)}
        onTransition={handleTransition}
        onStartWorkflow={handleStartWorkflow}
      />

      {detailOpen && (
        <WorkflowDetailPanel
          data={data}
          onClose={() => setDetailOpen(false)}
          onTransition={handleTransition}
        />
      )}
    </div>
  );
};

export default WorkflowPanel;
