import React from 'react';
import { renderToString } from 'react-dom/server';
import StageCard from '../src/components/StageCard';
import WorkflowBuilder from '../src/components/WorkflowBuilder';
import WorkflowStatusBar from '../src/components/WorkflowStatusBar';
import StepTracker, { connectorStatus, STEP_STATUS } from '../src/components/StepTracker';
import MultiSelect from '../src/components/MultiSelect';
import StepEditor from '../src/components/StepEditor';
import BuilderStepSection from '../src/components/BuilderStepSection';
import { buildStages, STEP_TYPES } from '../src/lib/workflowStages';
import useDomId from '../src/lib/domId';

// A smoke render catches JSX / prop / import errors that a webpack
// build does not (the build type-checks nothing at runtime). Effects
// (fetch) do not run during server rendering, so no network is needed.

const reviewStage = () => buildStages([
  { id: '1', title: 'Assign reviewers', type: STEP_TYPES.ASSIGN, config: {}, transitions: [{ id: 't1', title: 'Next', nextStepId: '2' }] },
  { id: '2', title: 'Notify reviewers', type: STEP_TYPES.NOTIFICATION, config: {}, transitions: [{ id: 't2', title: 'Next', nextStepId: '3' }] },
  { id: '3', title: 'Review & approve', type: STEP_TYPES.APPROVAL, config: {}, transitions: [{ id: 't3', title: 'Approve', nextStepId: '' }, { id: 't4', title: 'Reject', nextStepId: '4' }] },
  { id: '4', title: 'Reject changes', type: STEP_TYPES.CANCEL, config: {}, transitions: [] },
]).stages[0];

describe('component smoke rendering', () => {
  it('renders a StageCard without throwing', () => {
    const html = renderToString(
      <StageCard
        stage={reviewStage()}
        number={1}
        selectedId={null}
        stepTitle={() => 'Reject changes'}
        onSelectStep={() => {}}
        onAddSupport={() => {}}
        onRemoveSupport={() => {}}
        onRemoveStage={() => {}}
      />
    );
    expect(html).toContain('Stage 1');
    expect(html).toContain('Waits for a decision');
  });

  it('renders WorkflowBuilder empty state without throwing', () => {
    const html = renderToString(<WorkflowBuilder definitionId={null} />);
    expect(html).toContain('Visual Workflow Builder');
    expect(html).toContain('Add your first review stage');
  });

  it('shows a loading state, not the empty state, while a definition loads', () => {
    const html = renderToString(<WorkflowBuilder definitionId="5" />);
    expect(html).toContain('Loading workflow');
    expect(html).not.toContain('No stages yet');
  });

  it('labels a waiting workflow as awaiting approval', () => {
    const html = renderToString(<WorkflowStatusBar data={{ instanceId: 1, workflowStatus: 'Paused', steps: [] }} />);
    expect(html).toContain('Awaiting approval');
    expect(html).not.toContain('Paused');
  });

  it('reads the published state from the flag, not the translated label', () => {
    const html = renderToString(
      <WorkflowStatusBar data={{ instanceId: 1, workflowStatus: 'Complete', isPublished: true, current: 'Publié', steps: [] }} />
    );
    expect(html).toContain('workflow-bar--published');
  });

  it('hides View Details from users who cannot view the workflow', () => {
    const data = { instanceId: 1, workflowStatus: 'Paused', steps: [] };
    expect(renderToString(<WorkflowStatusBar data={data} />)).not.toContain('View Details');
    expect(renderToString(<WorkflowStatusBar data={{ ...data, canViewDetails: true }} />)).toContain('View Details');
  });
});

describe('useDomId', () => {
  it('gives ids that are safe in CSS and jQuery selectors', () => {
    const Probe = () => <span id={useDomId('wf-test')} />;
    const html = renderToString(<Probe />);

    expect(html).toMatch(/id="wf-test-[A-Za-z0-9_-]+"/);
  });
});

describe('finished workflow status', () => {
  const finished = (extra) => ({ instanceId: 1, workflowStatus: 'Complete', steps: [], ...extra });

  it('says "Rejected" once', () => {
    const html = renderToString(<WorkflowStatusBar data={finished({ isRejected: true, current: 'Rejected' })} />);

    expect(html.match(/Rejected/g)).toHaveLength(1);
  });

  it('only mentions edited content when the content changed since approval', () => {
    const offer = { availableWorkflows: [{ id: 3, title: 'Submit for review' }] };
    const approved = renderToString(<WorkflowStatusBar data={finished(offer)} />);
    const changed = renderToString(<WorkflowStatusBar data={finished({ ...offer, isChangedSinceApproval: true })} />);

    expect(approved).not.toContain('changed');
    expect(changed).toContain('changed since it was approved');
    expect(changed).not.toContain('workflow-bar--complete');
  });

  it('asks a rejected author to submit again', () => {
    const data = finished({ isRejected: true, availableWorkflows: [{ id: 3, title: 'Submit for review' }] });

    expect(renderToString(<WorkflowStatusBar data={data} />)).toContain('Submit the content again');
  });
});

describe('step problems', () => {
  it('shows what a step still needs on its card and its row', () => {
    const steps = [{ id: 'n', title: 'Email the author', type: STEP_TYPES.NOTIFICATION, config: {}, transitions: [] }];
    const problemFor = () => 'Needs a From address';

    const row = renderToString(
      <BuilderStepSection modifier="approved" label="When approved" help="" steps={steps} selectedId={null} onSelect={() => {}} problemFor={problemFor} />
    );

    expect(row).toContain('Needs a From address');
    expect(row).toContain('Send an email');
  });
});

describe('accessible markup', () => {
  const trackerSteps = [
    { id: 'submitted', title: 'Submitted', status: 'completed' },
    { id: 'review', title: 'Review', status: 'active' },
    { id: 'outcome', title: 'Approved', status: 'pending' },
  ];

  it.each([false, true])('renders the tracker as a named ordered list (compact: %p)', (compact) => {
    const html = renderToString(<StepTracker steps={trackerSteps} currentIndex={1} compact={compact} />);

    expect(html).toContain('<ol');
    expect(html).toContain('aria-label="Workflow progress"');
    expect(html.match(/<li/g)).toHaveLength(3);
    expect(html.match(/aria-current="step"/g)).toHaveLength(1);
    expect(html).toContain(', Current step');
    expect(html).toContain(', Completed');
    expect(html).not.toContain('progressbar');
  });

  it('draws only the lines the workflow travelled, in the rejection colour into a rejection', () => {
    const rejected = [
      { id: 'submitted', title: 'Submitted', status: 'completed' },
      { id: 'review', title: 'Review', status: 'completed' },
      { id: 'sign-off', title: 'Sign-off', status: 'pending' },
      { id: 'outcome', title: 'Rejected', status: 'rejected' },
    ];
    const html = renderToString(<StepTracker steps={rejected} currentIndex={3} />);

    expect(html.match(/workflow-tracker__connector--[a-z]+/g)).toEqual([
      'workflow-tracker__connector--completed',
      'workflow-tracker__connector--pending',
      'workflow-tracker__connector--pending',
    ]);
    expect(connectorStatus(STEP_STATUS.COMPLETED, STEP_STATUS.REJECTED)).toBe(STEP_STATUS.REJECTED);
    expect(connectorStatus(STEP_STATUS.COMPLETED, STEP_STATUS.ACTIVE)).toBe(STEP_STATUS.COMPLETED);
    expect(connectorStatus(STEP_STATUS.REJECTED, STEP_STATUS.SKIPPED)).toBe(STEP_STATUS.PENDING);
  });

  it('names steps a finished workflow never reached', () => {
    const html = renderToString(<StepTracker steps={[
      { id: 'review', title: 'Review', status: 'rejected' },
      { id: 'sign-off', title: 'Sign-off', status: 'skipped' },
    ]} currentIndex={0}
    />);

    expect(html).toContain('workflow-tracker__step--skipped');
    expect(html).toContain(', Not reached');
  });

  it('gives View Details an accessible name that matches its text', () => {
    const html = renderToString(
      <WorkflowStatusBar data={{ instanceId: 1, workflowStatus: 'Paused', steps: [], canViewDetails: true }} detailsOpen={false} />
    );

    expect(html).toMatch(/<button[^>]*aria-haspopup="dialog"[^>]*>View Details<\/button>/);
    expect(html).not.toContain('View workflow details');
  });

  it('selects stage steps with native buttons, not a button role', () => {
    const html = renderToString(
      <StageCard
        stage={reviewStage()}
        number={1}
        selectedId="2"
        stepTitle={() => 'Reject changes'}
        onSelectStep={() => {}}
        onAddSupport={() => {}}
        onRemoveSupport={() => {}}
        onRemoveStage={() => {}}
      />
    );

    expect(html).not.toContain('role="button"');
    expect(html).not.toContain('aria-pressed');
    expect(html.match(/aria-current="true"/g)).toHaveLength(1);
    expect(html).toContain('Remove &quot;Assign reviewers&quot; from the stage');
  });

  it('offers no remove buttons for steps the editor cannot delete', () => {
    const html = renderToString(
      <StageCard
        stage={reviewStage()}
        number={1}
        selectedId={null}
        stepTitle={() => ''}
        canRemove={() => false}
        onSelectStep={() => {}}
        onAddSupport={() => {}}
        onRemoveSupport={() => {}}
        onRemoveStage={() => {}}
      />
    );

    expect(html).not.toContain('wf-builder__substep-remove');
    expect(html).not.toContain('wf-builder__stage-remove');
  });

  it('renders the step sections as buttons with the selected one current', () => {
    const steps = [{ id: '9', title: 'Reject changes', type: STEP_TYPES.CANCEL }];
    const html = renderToString(
      <BuilderStepSection modifier="reject" label="Rejection path" help="" steps={steps} selectedId="9" onSelect={() => {}} />
    );

    expect(html).toMatch(/<button[^>]*aria-current="true"/);
  });

  it('renders the multi-select as a closed combobox', () => {
    const html = renderToString(
      <MultiSelect inputId="groups" options={{ 1: 'Editors' }} value={[]} onChange={() => {}} />
    );

    expect(html).toContain('role="combobox"');
    expect(html).toContain('aria-expanded="false"');
    expect(html).toContain('role="listbox"');
    expect(html).toContain('role="status"');
  });
});

describe('notify step sender', () => {
  const notify = { id: '2', title: 'Notify reviewers', type: STEP_TYPES.NOTIFICATION, config: {}, transitions: [] };
  const render = (requiresSender) => renderToString(
    <StepEditor
      step={notify}
      steps={[notify]}
      isManaged
      requiresSender={requiresSender}
      canRemove
      fieldId={(...parts) => parts.join('-')}
      renderPicker={() => null}
      onChange={() => {}}
      onRemove={() => {}}
    />
  );

  it('requires a From address when the site has no default sender', () => {
    const html = render(true);

    expect(html).toContain('aria-required="true"');
    expect(html).toContain('aria-invalid="true"');
    expect(html).toContain('This field is required.');
  });

  it('leaves the From address optional otherwise', () => {
    const html = render(false);

    expect(html).not.toContain('aria-required');
    expect(html).toContain('default address');
  });
});

describe('finished states', () => {
  const finished = (extra) => ({ instanceId: 1, workflowStatus: 'Complete', steps: [], ...extra });
  const offer = { availableWorkflows: [{ id: 3, title: 'Submit for review' }] };

  it('reports a workflow that finished without a decision', () => {
    const html = renderToString(<WorkflowStatusBar data={finished({ ...offer, isUndecided: true })} />);

    expect(html).toContain('Finished without approval');
    expect(html).toContain('without approving the content');
    expect(html).not.toContain('workflow-bar--complete');
  });

  it('reports a cancelled workflow in the rejection style', () => {
    const html = renderToString(<WorkflowStatusBar data={finished({ ...offer, workflowStatus: 'Cancelled', isCancelled: true })} />);

    expect(html).toContain('Cancelled');
    expect(html).toContain('workflow-bar--rejected');
    expect(html).toContain('was cancelled');
  });
});
