export interface TangentClientConfig {
  baseUrl: string;
  token: string;
  workspaceId?: number;
  fetchImpl?: typeof fetch;
}

export interface AgentProject {
  id: number;
  name: string;
  status: string;
}

export interface AgentIssue {
  id: number;
  project_id: number;
  title: string;
  description: string;
  context: string;
  expected_outcome: string;
  acceptance_criteria: string;
  type: string;
  status: string;
  priority: string;
}

export interface TangentClient {
  listProjects(): Promise<{ projects: AgentProject[] }>;
  listIssues(projectId: number): Promise<{ issues: AgentIssue[] }>;
  getIssue(issueId: number): Promise<{ issue: AgentIssue }>;
  addComment(issueId: number, body: string): Promise<{ message: Record<string, unknown> }>;
  updateStatus(issueId: number, status: 'doing' | 'testing'): Promise<{ issue: AgentIssue }>;
}

export class TangentApiError extends Error {
  readonly status: number;
  readonly code: string;

  constructor(message: string, status: number, code = 'api_error') {
    super(message);
    this.name = 'TangentApiError';
    this.status = status;
    this.code = code;
  }
}

interface ValidatedConfig {
  token: string;
  workspaceId?: number;
  fetchImpl: typeof fetch;
  apiBase: URL;
}

function validateConfig(config: TangentClientConfig): ValidatedConfig {
  const { baseUrl, token, workspaceId, fetchImpl = globalThis.fetch } = config;
  if (typeof baseUrl !== 'string' || baseUrl.trim() === '') {
    throw new TypeError('TANGENT_URL is required.');
  }

  let parsedBase: URL;
  try {
    parsedBase = new URL(baseUrl);
  } catch {
    throw new TypeError('TANGENT_URL must be a valid http or https URL.');
  }
  if (!['http:', 'https:'].includes(parsedBase.protocol)) {
    throw new TypeError('TANGENT_URL must use http or https.');
  }
  if (parsedBase.protocol === 'http:' && !['localhost', '127.0.0.1', '[::1]'].includes(parsedBase.hostname)) {
    throw new TypeError('TANGENT_URL must use HTTPS except for localhost development.');
  }
  if (parsedBase.username !== '' || parsedBase.password !== '') {
    throw new TypeError('TANGENT_URL must not contain credentials.');
  }
  if (parsedBase.search !== '' || parsedBase.hash !== '') {
    throw new TypeError('TANGENT_URL must not contain a query or fragment.');
  }
  if (typeof token !== 'string' || !/^[a-f0-9]{64}$/.test(token)) {
    throw new TypeError('TANGENT_AGENT_TOKEN must be a 64-character lowercase hexadecimal token.');
  }
  if (workspaceId !== undefined && (!Number.isSafeInteger(workspaceId) || workspaceId <= 0)) {
    throw new TypeError('TANGENT_WORKSPACE_ID must be a positive integer.');
  }
  if (typeof fetchImpl !== 'function') {
    throw new TypeError('This Node.js runtime must provide fetch.');
  }

  const installPath = parsedBase.pathname.replace(/\/+$/, '');
  const apiBase = new URL(`${installPath}/api/v1/`, parsedBase.origin);
  return { token, workspaceId, fetchImpl, apiBase };
}

export function validateTangentClientConfig(config: TangentClientConfig): void {
  validateConfig(config);
}

export function createTangentClient(config: TangentClientConfig): TangentClient {
  const { token, workspaceId, fetchImpl, apiBase } = validateConfig(config);

  async function request<T>(method: 'GET' | 'POST' | 'PATCH', route: string, body?: unknown): Promise<T> {
    const headers = new Headers({
      Accept: 'application/json',
      Authorization: `Bearer ${token}`,
    });
    if (workspaceId !== undefined) headers.set('X-Tangent-Workspace', String(workspaceId));
    const init: RequestInit = {
      method,
      headers,
      cache: 'no-store',
      signal: AbortSignal.timeout(30_000),
    };
    if (body !== undefined) {
      headers.set('Content-Type', 'application/json');
      init.body = JSON.stringify(body);
    }

    let response: Response;
    try {
      response = await fetchImpl(new URL(route, apiBase), init);
    } catch {
      throw new TangentApiError('Could not reach Tangent. Check your connection and TANGENT_URL.', 0, 'network_error');
    }

    let payload: unknown;
    try {
      payload = await response.json();
    } catch {
      throw new TangentApiError(`Tangent returned an unreadable response (${response.status}).`, response.status);
    }

    if (!response.ok) {
      const error = isRecord(payload) && isRecord(payload.error) ? payload.error : undefined;
      const rawMessage = typeof error?.message === 'string'
        ? error.message
        : `Tangent request failed (${response.status}).`;
      const message = rawMessage.split(token).join('[redacted]');
      const code = typeof error?.code === 'string' ? error.code : 'api_error';
      throw new TangentApiError(message, response.status, code);
    }

    return payload as T;
  }

  return {
    async listProjects() {
      return request('GET', 'agent/projects');
    },
    async listIssues(projectId) {
      return request('GET', `agent/projects/${positiveId(projectId, 'project_id')}/issues`);
    },
    async getIssue(issueId) {
      return request('GET', `agent/issues/${positiveId(issueId, 'issue_id')}`);
    },
    async addComment(issueId, body) {
      const id = positiveId(issueId, 'issue_id');
      if (typeof body !== 'string' || body.trim() === '' || [...body].length > 10_000) {
        throw new TypeError('body must contain between 1 and 10000 characters.');
      }
      return request('POST', `agent/issues/${id}/discussion`, { body });
    },
    async updateStatus(issueId, status) {
      const id = positiveId(issueId, 'issue_id');
      if (status !== 'doing' && status !== 'testing') {
        throw new TypeError('status must be doing or testing.');
      }
      return request('PATCH', `agent/issues/${id}/status`, { status });
    },
  };
}

function positiveId(value: number, name: string): number {
  if (!Number.isSafeInteger(value) || value <= 0) {
    throw new TypeError(`${name} must be a positive integer.`);
  }
  return value;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}
