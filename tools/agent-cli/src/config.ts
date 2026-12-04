import { validateTangentClientConfig, type TangentClientConfig } from './client.js';

export type Environment = Record<string, string | undefined>;

export function configFromEnvironment(environment: Environment): TangentClientConfig {
  const baseUrl = environment.TANGENT_URL?.trim();
  if (baseUrl === undefined || baseUrl === '') {
    throw new TypeError('Set TANGENT_URL to the Tangent app URL.');
  }

  const token = environment.TANGENT_AGENT_TOKEN;
  if (token === undefined || token === '') {
    throw new TypeError('Set TANGENT_AGENT_TOKEN to the named agent token.');
  }

  const workspaceValue = environment.TANGENT_WORKSPACE_ID;
  let workspaceId: number | undefined;
  if (workspaceValue !== undefined && workspaceValue !== '') {
    if (!/^\d+$/.test(workspaceValue)) {
      throw new TypeError('TANGENT_WORKSPACE_ID must be a positive integer.');
    }
    workspaceId = Number(workspaceValue);
    if (!Number.isSafeInteger(workspaceId) || workspaceId <= 0) {
      throw new TypeError('TANGENT_WORKSPACE_ID must be a positive integer.');
    }
  }

  const config: TangentClientConfig = { baseUrl, token, workspaceId };
  validateTangentClientConfig(config);
  return config;
}
