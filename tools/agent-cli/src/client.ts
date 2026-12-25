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

import {
  createAgentClient,
  validateAgentClientConfig,
} from './agent-client.js';

export { TangentApiError } from './agent-client.js';

export function validateTangentClientConfig(config: TangentClientConfig): void {
  validateAgentClientConfig(config, 'cli');
}

export function createTangentClient(config: TangentClientConfig): TangentClient {
  return createAgentClient(config, 'cli');
}
