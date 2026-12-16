/**
 * How the panel should read a `workflowData` response.
 *
 * A 404 means workflow does not apply to this record (its class has no
 * workflow, or the record no longer exists), so the panel renders nothing.
 * Every other failure is reported: the action bar's own workflow buttons are
 * replaced by the panel, so a silent panel would leave the editor with no way
 * to see or act on the workflow.
 */
export const RESPONSE_OK = 'ok';
export const RESPONSE_NOT_APPLICABLE = 'not-applicable';
export const RESPONSE_DENIED = 'denied';
export const RESPONSE_FAILED = 'failed';

const HTTP_UNAUTHORIZED = 401;
const HTTP_FORBIDDEN = 403;
const HTTP_NOT_FOUND = 404;

/**
 * @param {number} status HTTP status of the response.
 * @returns {string} One of the RESPONSE_* values.
 */
export const classifyWorkflowResponse = (status) => {
  if (status >= 200 && status < 300) {
    return RESPONSE_OK;
  }

  if (status === HTTP_NOT_FOUND) {
    return RESPONSE_NOT_APPLICABLE;
  }

  if (status === HTTP_UNAUTHORIZED || status === HTTP_FORBIDDEN) {
    return RESPONSE_DENIED;
  }

  return RESPONSE_FAILED;
};

export const LOAD_FAILURE = Object.freeze({
  FORBIDDEN: 'forbidden',
  UNAVAILABLE: 'unavailable',
  NETWORK: 'network',
});

/**
 * Why a request the builder depends on failed.
 *
 * @param {number|null} status HTTP status, or null when the request failed.
 * @returns {string} One of LOAD_FAILURE.
 */
export const classifyLoadFailure = (status) => {
  if (status === null) {
    return LOAD_FAILURE.NETWORK;
  }

  return status === HTTP_FORBIDDEN || status === HTTP_UNAUTHORIZED
    ? LOAD_FAILURE.FORBIDDEN
    : LOAD_FAILURE.UNAVAILABLE;
};
