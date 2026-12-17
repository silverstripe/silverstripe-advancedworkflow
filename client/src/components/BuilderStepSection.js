import React from 'react';
import Icon from './Icon';
import { metaFor } from '../lib/stepMeta';

/**
 * A titled group of steps outside the stage cards (those run on approval,
 * the rejection path, other steps). Each row is a button that selects the
 * step for editing; the selected one carries aria-current. `problemFor`
 * names what a step still needs before the workflow can be saved.
 */
export default function BuilderStepSection({
  modifier, label, help, steps, selectedId, onSelect, problemFor = () => null,
}) {
  if (steps.length === 0) {
    return null;
  }

  return (
    <div className={`wf-builder__section wf-builder__section--${modifier}`}>
      <div className="wf-builder__section-label">{label}</div>
      <p className="wf-builder__section-help">{help}</p>
      {steps.map((step) => {
        const stepMeta = metaFor(step.type);
        const isSelected = selectedId === step.id;

        return (
          <button
            key={step.id}
            type="button"
            className={`wf-builder__raw-step ${isSelected ? 'wf-builder__raw-step--selected' : ''}`}
            onClick={() => onSelect(step.id)}
            aria-current={isSelected ? 'true' : undefined}
          >
            <span className="wf-builder__substep-icon" aria-hidden="true"><Icon name={stepMeta.icon} /></span>
            <span className="wf-builder__substep-info">
              <span className="wf-builder__substep-title">{step.title}</span>
              <span className="wf-builder__substep-role">{stepMeta.label}</span>
              {problemFor(step) && <span className="wf-builder__substep-problem">{problemFor(step)}</span>}
            </span>
          </button>
        );
      })}
    </div>
  );
}
