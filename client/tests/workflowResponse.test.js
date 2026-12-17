import {
  classifyLoadFailure,
  classifyWorkflowResponse,
  LOAD_FAILURE,
  RESPONSE_DENIED,
  RESPONSE_FAILED,
  RESPONSE_NOT_APPLICABLE,
  RESPONSE_OK,
} from '../src/lib/workflowResponse';

describe('classifyWorkflowResponse', () => {
  it('treats a 200 as readable workflow data', () => {
    expect(classifyWorkflowResponse(200)).toBe(RESPONSE_OK);
  });

  it('treats a 404 as workflow not applying to the record', () => {
    expect(classifyWorkflowResponse(404)).toBe(RESPONSE_NOT_APPLICABLE);
  });

  it.each([401, 403])('reports a %i as access denied', (status) => {
    expect(classifyWorkflowResponse(status)).toBe(RESPONSE_DENIED);
  });

  it.each([400, 422, 500, 502, 0])('reports a %i as a failure', (status) => {
    expect(classifyWorkflowResponse(status)).toBe(RESPONSE_FAILED);
  });
});

describe('classifyLoadFailure', () => {
  it.each([401, 403])('reports a %i as a permission problem', (status) => {
    expect(classifyLoadFailure(status)).toBe(LOAD_FAILURE.FORBIDDEN);
  });

  it('reports other statuses as unavailable', () => {
    expect(classifyLoadFailure(404)).toBe(LOAD_FAILURE.UNAVAILABLE);
    expect(classifyLoadFailure(500)).toBe(LOAD_FAILURE.UNAVAILABLE);
  });

  it('reports a failed request as a network problem', () => {
    expect(classifyLoadFailure(null)).toBe(LOAD_FAILURE.NETWORK);
  });
});
