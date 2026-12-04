# Tangent agent CLI

A local Node.js command-line client for reading Tangent projects and coding issues. It connects to a hosted Tangent installation over HTTPS and uses the named agent's scoped API token. It does not need the Tangent application or database installed locally.

This first version is read-only. It lists the projects available to the configured agent, lists their open issues, and displays the saved issue context and acceptance criteria.

## Requirements

- Node.js 20 or later.
- A Tangent agent token with `issues.read` for the relevant projects.

## Configure

Set these environment variables in your local shell or secret manager:

| Variable | Required | Purpose |
|---|---|---|
| `TANGENT_URL` | Yes | Hosted Tangent URL, including an optional install subpath. |
| `TANGENT_AGENT_TOKEN` | Yes | The named agent's token. Keep it out of source control. |
| `TANGENT_WORKSPACE_ID` | No | Select a non-default workspace. |

## Commands

```sh
tangent projects
tangent issues 12
tangent show 345
```

The IDs are the project and issue IDs returned by Tangent. `tangent help` shows command usage.

## Develop locally

From this directory, install the package's development dependency, build it, then link the command:

```sh
npm install
npm run build
npm link
```

The CLI can then be run from a separate local source repository. This package has not been published to a package registry yet.
