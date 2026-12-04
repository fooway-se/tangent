# Tangent agent CLI

A local Node.js command-line tool for Tangent coding issues. It connects to a hosted Tangent installation over HTTPS and uses the named agent's scoped API token. It does not need the Tangent application or database installed locally.

It lists the projects available to the configured agent, lists their open issues, displays saved issue context, and can start Codex in a local Git repository for an issue.

## Requirements

- Node.js 20 or later.
- Codex CLI installed and signed in locally.
- A Tangent agent token with `issues.read`, `issues.comment`, and `issues.status.update` for the relevant projects when using `tangent run`.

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
tangent run 345
```

The IDs are the project and issue IDs returned by Tangent. `tangent help` shows command usage.

Run `tangent run` from the target Git repository. The CLI resolves its root and asks for confirmation before starting Codex; it warns if the working tree has local changes. Codex runs with the `workspace-write` sandbox in that repository. The CLI removes `TANGENT_*` variables from Codex's environment. After a successful run it posts Codex's final response to the issue and moves it to `testing`. A failed run leaves the issue in `doing` and posts a failure note when the token permits comments.

## Develop locally

From this directory, install the package's development dependency, build it, then link the command:

```sh
npm install
npm run build
npm link
```

The CLI can then be run from a separate local source repository. This package has not been published to a package registry yet.
