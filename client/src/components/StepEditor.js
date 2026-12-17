import React, { useEffect, useRef } from 'react';
import i18n from 'i18n';
import Icon from './Icon';
import FieldLabel from './FieldLabel';
import TransitionEditor from './TransitionEditor';
import { configFieldsFor, metaFor } from '../lib/stepMeta';

const isBlank = (value) => value === undefined || value === null || String(value).trim() === '';

/**
 * The input for one setting, other than a group or user picker. Required
 * fields are marked with aria-required rather than `required`, so the
 * browser's own validation never blocks the CMS form's Save; the server
 * refuses the save with a message instead.
 */
const renderControl = (field, {
  id, value, describedBy, invalid, onValue,
}) => {
  if (field.input === 'select') {
    return (
      <select id={id} value={value ?? ''} aria-describedby={describedBy} onChange={(e) => onValue(e.target.value)}>
        {field.options.map((opt) => <option key={opt.value} value={opt.value}>{opt.label}</option>)}
      </select>
    );
  }

  if (field.input === 'checkbox') {
    return (
      <label className="wf-builder__checkbox" htmlFor={id}>
        <input
          id={id}
          type="checkbox"
          checked={Boolean(value)}
          aria-describedby={describedBy}
          onChange={(e) => onValue(e.target.checked)}
        />
        {field.label}
      </label>
    );
  }

  if (field.input === 'textarea') {
    return (
      <textarea id={id} rows={4} value={value ?? ''} aria-describedby={describedBy} onChange={(e) => onValue(e.target.value)} />
    );
  }

  if (field.input === 'number') {
    return (
      <input
        id={id}
        type="number"
        min="0"
        value={value ?? 0}
        aria-describedby={describedBy}
        onChange={(e) => onValue(parseInt(e.target.value, 10) || 0)}
      />
    );
  }

  return (
    <input
      id={id}
      type="text"
      inputMode={field.input === 'email' ? 'email' : undefined}
      value={value ?? ''}
      aria-required={field.required ? 'true' : undefined}
      aria-invalid={invalid ? 'true' : undefined}
      aria-describedby={describedBy}
      onChange={(e) => onValue(e.target.value)}
    />
  );
};

/**
 * Edits the selected step: its name, its settings and, for a step outside
 * the stage cards, where it leads. Stage steps are wired by their card.
 */
export default function StepEditor({
  step, steps, isManaged, requiresSender, canRemove, fieldId, focusRequest = 0, renderPicker, onChange, onRemove,
}) {
  const headingRef = useRef(null);

  // Picking a step moves focus here, so keyboard users land on what they
  // picked rather than tabbing past the rest of the stage list.
  useEffect(() => {
    if (focusRequest > 0 && headingRef.current) headingRef.current.focus();
  }, [focusRequest]);

  const stepMeta = metaFor(step.type);
  const fields = configFieldsFor(step.type, { requiresSender }) || [];

  const setConfig = (key, value) => onChange({ ...step, config: { ...(step.config || {}), [key]: value } });

  const renderField = (field) => {
    const value = (step.config || {})[field.key];
    const id = fieldId('config', field.key);
    const helpId = field.help ? `${id}-help` : undefined;
    const errorId = `${id}-error`;
    const invalid = Boolean(field.required) && isBlank(value);
    const describedBy = [helpId, invalid ? errorId : null].filter(Boolean).join(' ') || undefined;

    const control = field.input === 'multiselect'
      ? renderPicker(field.source, value, (ids) => setConfig(field.key, ids), id)
      : renderControl(field, {
        id, value, describedBy, invalid, onValue: (next) => setConfig(field.key, next),
      });

    return (
      <div className="wf-builder__edit-row" key={field.key}>
        {field.input !== 'checkbox' && (
          <FieldLabel htmlFor={id}>
            {field.label}
            {field.required && <span className="wf-builder__required" aria-hidden="true"> *</span>}
          </FieldLabel>
        )}
        {field.help && <p className="wf-builder__field-help" id={helpId}>{field.help}</p>}
        {control}
        {invalid && (
          <p className="wf-builder__field-error" id={errorId}>
            {i18n._t('WorkflowBuilder.FIELD_REQUIRED', 'This field is required.')}
          </p>
        )}
      </div>
    );
  };

  return (
    <div className="wf-builder__edit">
      <div className="wf-builder__edit-header">
        <h3 className="wf-builder__edit-heading" tabIndex={-1} ref={headingRef}>{step.title}</h3>
        <span className="wf-builder__edit-badge"><Icon name={stepMeta.icon} /> {stepMeta.label}</span>
      </div>

      <p className="wf-builder__edit-desc">{stepMeta.description}</p>

      <div className="wf-builder__edit-row">
        <FieldLabel htmlFor={fieldId('title')}>{i18n._t('WorkflowBuilder.STEP_NAME', 'Step name')}</FieldLabel>
        <input id={fieldId('title')} value={step.title} onChange={(e) => onChange({ ...step, title: e.target.value })} />
      </div>

      {fields.length > 0 && (
        <>
          <div className="wf-builder__edit-divider" />
          {fields.map(renderField)}
        </>
      )}

      <div className="wf-builder__edit-divider" />
      {isManaged ? (
        <p className="wf-builder__field-help">
          <Icon name="circle" /> {i18n._t(
            'WorkflowBuilder.MANAGED_STEP_HELP',
            'This step is part of a review stage — the builder wires it up automatically. '
              + 'Use the stage card on the left to add or remove its steps.'
          )}
        </p>
      ) : (
        <>
          <p className="wf-builder__edit-label">{i18n._t('WorkflowBuilder.AFTER_THIS_STEP', 'What happens after this step?')}</p>
          <TransitionEditor step={step} steps={steps} onChange={onChange} fieldId={fieldId} renderPicker={renderPicker} />
          {canRemove && (
            <>
              <div className="wf-builder__edit-divider" />
              <button className="wf-builder__btn wf-builder__btn--delete" onClick={onRemove} type="button">
                {i18n._t('WorkflowBuilder.REMOVE_STEP', 'Remove this step')}
              </button>
            </>
          )}
        </>
      )}
    </div>
  );
}
