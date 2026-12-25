import { createAgentClient, validateAgentClientConfig } from '../../agent-cli/src/agent-client.js';

export { TangentApiError } from '../../agent-cli/src/agent-client.js';

export function validateTangentClientConfig(config) {
  validateAgentClientConfig(config, 'mcp');
}

export function createTangentClient(config) {
  return createAgentClient(config, 'mcp');
}
