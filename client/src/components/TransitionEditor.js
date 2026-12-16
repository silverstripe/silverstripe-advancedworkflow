import React from 'react';
import i18n from 'i18n';
import Icon from './Icon';
import FieldLabel from './FieldLabel';
import { transitionTypes } from '../lib/stepMeta';
import {
  STEP_TYPES,
  TRANSITION_ROLE,
  findTransition,
  rolesFor,
  withTransitionPatch,
  withTransitionTarget,
} from '../lib/workflowStages';

const roleCopy = (role) => ({
  [TRANSITION_ROLE.APPROVE]: {
    icon: 'check',
    label: i18n._t('WorkflowBuilder.IF_APPROVED_GO_TO', 'If approved, go to:'),
    empty: i18n._t('WorkflowBuilder.END_WORKFLOW_APPROVE', 'End workflow (approve)'),
  },
  [TRANSITION_ROLE.REJECT]: {
    icon: 'cross',
    label: i18n._t('WorkflowBuilder.IF_REJECTED_GO_TO', 'If rejected, go to:'),
    empty: i18n._t('WorkflowBuilder.END_WORKFLOW_REJECT', 'End workflow (reject)'),
  },
  [TRANSITION_ROLE.NEXT]: {
    icon: 'arrow-down',
    label: i18n._t('WorkflowBuilder.THEN_GO_TO', 'Then go to:'),
    empty: i18n._t('WorkflowBuilder.END_WORKFLOW', 'End workflow'),
  },
}[role]);

/**
 * Where a step outside the stage cards leads, one row per role, with each
 * transition's type and restrictions under "Advanced".
 *
 * @param {Object} props.step The step being edited.
 * @param {Array} props.steps Every step, offered as targets.
 * @param {Function} props.onChange Called with the changed step.
 * @param {Function} props.fieldId Builds a unique id from parts.
 * @param {Function} props.renderPicker Renders a group or user picker.
 */
export default function TransitionEditor({
  step, steps, onChange, fieldId, renderPicker,
}) {
  if (step.type === STEP_TYPES.CANCEL) {
    return (
      <p className="wf-builder__field-help">
        {i18n._t('WorkflowBuilder.CANCEL_ENDS_WORKFLOW', 'This step ends the workflow as rejected.')}
      </p>
    );
  }

  const targets = steps.filter((s) => s.id !== step.id);

  const renderAdvanced = (role, transition) => (
    <details className="wf-builder__transition-advanced">
      <summary>{i18n._t('WorkflowBuilder.TRANSITION_ADVANCED', 'Advanced: type & permissions')}</summary>
      <div className="wf-builder__edit-row">
        <FieldLabel htmlFor={fieldId(role, 'type')}>{i18n._t('WorkflowBuilder.TRANSITION_TYPE', 'Transition type')}</FieldLabel>
        <select
          id={fieldId(role, 'type')}
          value={transition.transitionType || 'Active'}
          onChange={(e) => onChange(withTransitionPatch(step, role, { transitionType: e.target.value }))}
        >
          {transitionTypes().map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
        </select>
      </div>
      <div className="wf-builder__edit-row">
        <FieldLabel htmlFor={fieldId(role, 'groups')}>{i18n._t('WorkflowBuilder.RESTRICT_GROUPS', 'Restrict to groups')}</FieldLabel>
        <p className="wf-builder__field-help">
          {i18n._t('WorkflowBuilder.RESTRICT_GROUPS_HELP', 'Leave empty to allow anyone assigned to the step.')}
        </p>
        {renderPicker(
          'groups',
          transition.groupIds,
          (ids) => onChange(withTransitionPatch(step, role, { groupIds: ids })),
          fieldId(role, 'groups')
        )}
      </div>
      <div className="wf-builder__edit-row">
        <FieldLabel htmlFor={fieldId(role, 'users')}>{i18n._t('WorkflowBuilder.RESTRICT_USERS', 'Restrict to users')}</FieldLabel>
        {renderPicker(
          'users',
          transition.userIds,
          (ids) => onChange(withTransitionPatch(step, role, { userIds: ids })),
          fieldId(role, 'users')
        )}
      </div>
    </details>
  );

  return rolesFor(step).map((role) => {
    const copy = roleCopy(role);
    const transition = findTransition(step, role);

    return (
      <div className="wf-builder__edit-row wf-builder__edit-row--branch" key={role}>
        <FieldLabel htmlFor={fieldId(role, 'target')}>
          <Icon name={copy.icon} /> {copy.label}
        </FieldLabel>
        <select
          id={fieldId(role, 'target')}
          value={transition ? transition.nextStepId : ''}
          onChange={(e) => onChange(withTransitionTarget(step, role, e.target.value))}
        >
          <option value="">{copy.empty}</option>
          {targets.map((s) => <option key={s.id} value={s.id}>{s.title}</option>)}
        </select>
        {transition && renderAdvanced(role, transition)}
      </div>
    );
  });
}
