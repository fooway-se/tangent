# Roadmap

Planned work, in no fixed order. Tangent is actively developed, so this list will change. See the [README](README.md) for implemented features and current project status.

## Chat

The project chat header has a privacy-preserving presence light: it shows whether another authorized viewer has an active heartbeat, without exposing their identity or a viewer count. Heartbeats run while the project page is visible and expire after 45 seconds. The workspace-wide **Lounge** has a shared **General** chat, links to accessible project channels, and private one-to-one DMs for internal team members. DMs support threaded replies. User-created channels are not planned.

- Realtime refresh now uses opt-in Server-Sent Events (SSE) with adaptive polling fallback across chat, inbox, and issue views. SSE is disabled by default for shared hosts; operators can enable it in the private `config.php` and limit concurrent streams. See [development and hosting configuration](docs/DEVELOPMENT.md).

## Projects

- Add workspace-scoped project templates for repeatable project types. Let a team save a project's description, notes, milestones, and issue structure as a template, then use it when creating a project. New projects get fresh records; template issues start in Backlog with no assignee or due date. Templates do not carry over chat, history, members, guest access, or GitHub links, and later template edits do not change projects already created from them.

## GitHub and other integrations

- Keep GitHub as the current integration focus. Tangent tracks linked pull requests, commits, and CI check runs; two-way issue and comment sync is deferred.
- Add admin-managed, per-workspace GitHub repository assignments. Admins decide which installed repositories each workspace can use; members see only approved repositories and their GitHub data. Replace the private `config.php` allowlist with persisted settings and an admin UI.

## AI and API

- Named agents now have expiring tokens, project grants, three issue capabilities, and dedicated project discovery, issue read, discussion, and status endpoints. Agents use the existing `doing` and `testing` statuses; human review remains the completion step. See [coding agent access](docs/AGENTS.md).
- An optional stdio MCP adapter now exposes the agent issue tools to MCP hosts. Consider a CLI adapter only if real workflows need one. The REST API is described in [docs/openapi.yaml](docs/openapi.yaml).

## Installation and hosting

- Continue testing the release archive and installer across common shared-host providers and layouts. Installation and upgrades have been verified on one shared server; initial installation has also been tested on a second server.
- Support production Docker deployment with Nginx and PHP-FPM alongside the existing shared-hosting release archive. Build both from the same release, persist database and private configuration, document migrations and scheduled jobs, and configure Nginx to match the routing and security rules in `public/.htaccess`.
- Decide whether to offer Tangent as a hosted service.

## Later

- Add GitLab support through a provider-neutral integration interface.
