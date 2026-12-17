import { useId } from 'react';

// React ids look like ":r5:". Colons are valid in an id attribute but break
// CSS and jQuery id selectors, which the CMS builds from label `for`
// attributes, so they are dropped.
const UNSAFE_ID_CHARS = /[^a-zA-Z0-9_-]/g;

/**
 * A stable, unique id for this component that is safe to use in selectors.
 *
 * @param {string} [prefix]
 * @returns {string}
 */
export default function useDomId(prefix = 'wf') {
  return `${prefix}-${useId().replace(UNSAFE_ID_CHARS, '')}`;
}
