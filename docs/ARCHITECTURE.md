# Architecture and conventions

This document is for contributors and AI agents. Follow it unless there is a good reason not to, and then update this file in the same change.

## Hard constraints (and why)

- **PHP 8.4.27 or later within PHP 8, with PHP 8.5.0 through 8.5.11 excluded; no framework or runtime dependencies in the web app.** The tool must install on a plain PHP + MySQL or MariaDB webhost by uploading files. No Composer in production. PHPUnit is a dev-only dependency. The optional Node MCP adapter lives outside the web app.
- **The backend is a REST API.** It serves JSON, never HTML; the authenticated `/api/v1/events/stream` endpoint is the one Server-Sent Events stream.
- **Frontend is plain HTML, CSS and TypeScript** (ES modules). No React or other framework. `tsc` is a dev tool. The release ships content-hashed modules and stylesheets, with small forwarding files at unversioned paths. The early theme initializer is a synchronous classic script available at both paths.
- **Authentication uses opaque tokens.** API and session tokens, invite links, and password-reset links are generated with `random_bytes`; only hashes are stored. Browser sessions use `HttpOnly`, `SameSite=Lax` cookies with a CSRF token required for state-changing requests. One-time invite and password-reset tokens are carried in the URL fragment, then sent in request bodies. Passwords are account-level credentials in `user_accounts`, normalized to NFC and hashed with Argon2id. A single policy covers seed, direct API creation, invite acceptance, and reset. Login upgrades older password hashes.
- **Coding agents have separate principals and narrow API access.** Agent tokens remain workspace-scoped opaque bearer tokens but are linked to a named agent, its human owner, explicit project grants, and a fixed issue capability allowlist. The permission layer denies all ordinary human actions for an agent token; dedicated agent routes expose only granted project discovery, issue reads, progress comments, and transitions to Doing or Testing. Token expiry and revocation are enforced during authentication. Issue discussion and status history retain the human owner FK and record the agent ID for attribution.
- **Realtime SSE is opt-in and has adaptive polling as fallback.** The stream sends cursor-only refresh signals; clients fetch changed data through their normal permission-checked APIs. Successful authenticated workspace mutations and matched GitHub webhooks advance the workspace cursor; presence heartbeats and per-user inbox read-state writes do not. The stream sends heartbeats and closes after 20 seconds so EventSource can reconnect with `Last-Event-ID`. If SSE is disabled, at capacity, or cannot connect, the frontend resumes the existing polling loops and retries SSE after a delay. SSE is disabled by default because each active stream holds one PHP request worker while connected, and checks its cursor once a second. Hosts must explicitly enable it after checking their worker budget, using `TANGENT_SSE_ENABLED=true` or `realtime.stream_enabled` in the private `config.php`. A database-backed global limit (`TANGENT_SSE_MAX_CONNECTIONS` or `realtime.max_connections`, default `1`) prevents an unbounded number of streams; only one stream per workspace user is allowed, and abandoned leases expire after 45 seconds. The message feed's own cursor remains the source for ordered chat delivery.
- **Project chat presence is a separate heartbeat.** While the project page is visible, the client posts to `POST /api/v1/projects/{id}/presence` every 15 seconds. The server checks normal chat access and returns only whether a different user has checked in within 45 seconds; it never returns names or counts. Presence expires after 45 seconds, and rows older than a day are cleaned on the next heartbeat for that project.
- **The workspace Lounge has one internal standalone General chat per workspace, presents accessible project chats as secondary channel links, and supports one-to-one DMs.** General and project chats use the existing channel and message storage; each DM is a separate workspace-scoped conversation for one active admin/developer pair and reuses its channel for both participants. Guests cannot access Lounge chats. DMs support nested replies, do not create project inbox events, and do not support group conversations. `@` autocomplete in General lists active workspace admins and developers; selected names are highlighted in messages but do not send notifications. User-created channels remain out of scope.
- **Issue lists use conditional reads** while a project issue view is open. `ETag`/`If-None-Match` avoids resending an unchanged issue collection; the frontend retains unchanged row elements and defers remote changes while issue controls are being edited. SSE refresh signals replace the recurring request when the stream is healthy.
- **Email notification summaries are opt-in and workspace-scoped.** `src/Modules/EmailNotifications/` owns preferences, schedule calculation, delivery idempotency, and the hourly CLI runner. It calls the public Chat, Issues, Projects/Roadmap, and Workspaces APIs for eligible items and recipients; it does not query those modules' tables. Roadmap alerts follow the roadmap's date rules, and only Todo, Doing, and Testing issues count as committed work for “Needs attention”; Backlog issues remain part of missed-deadline progress but do not trigger attention by themselves. Mail uses the existing plain-text `Mailer`. Notification deliveries store the scheduled slot and send time, never the rendered body or customer message text. The runner serializes invocations with a database advisory lock. Hosts that cannot run PHP CLI jobs may enable `POST /api/v1/cron/email-notification-summaries` with `email_notifications.http_trigger.enabled` and a SHA-256 token hash in private config; it uses the same runner and requires a dedicated bearer token.
- **Issue blocking is a marker independent of workflow status.** `is_blocked`, `blocked_at`, and the optional `blocking_reason` are updated through the existing issue API and rendered in the existing issue UI. A new blocking period starts when an issue changes from unblocked to blocked; unblocking clears the period and reason. Notification summaries use the issue marker without introducing another issue status.
- **Open source and self-hostable.** Prefer simple over clever.

## Structure

```
public/index.php            builds Request, hands it to the gateway
src/Core/                   Request, Response, Router, Database, Gateway
src/Modules/Auth/           routes, handlers, repository, rules
src/Modules/Agents/         named agent identities, scoped tokens and issue tools
src/Modules/Workspaces/     workspace membership, creation and switching
src/Modules/Projects/
src/Modules/Chat/
src/Modules/Issues/
src/Modules/Inbox/
src/Modules/EmailNotifications/  workspace-scoped notification preferences and scheduled summaries
src/Modules/Scratchpad/       one private workspace-scoped quick note per user
src/Modules/GitHub/         GitHub pull-request, push, and check-run webhooks
migrations/                 numbered SQL files
tests/                      mirrors src/
tools/agent-mcp/            optional stdio MCP adapter for agent endpoints
```

## Request flow

1. `public/index.php` creates a `Request` from the PHP superglobals. This is the only place they are read.
2. The gateway matches the route, runs middleware (token auth, rate limiting, error formatting) and calls the module's handler.
3. The handler returns a `Response`, which may be JSON or the event stream.

Each module registers its own routes. Modules do not touch each other's tables; they call each other's public classes.

## Class design

- Keep classes small and clear: `Database`, `Request`, `Router`, `Response`.
- **A class must add behavior, or have a second implementation that is actually planned.** No thin wrappers or adapter classes that only forward calls.
- Do not add a service layer that only forwards to a repository. Simple CRUD handlers may call the repository directly. Add a service where there is logic: permissions, status transitions, creating an issue from a message.
- Use an interface only where a second implementation is expected (for example GitHub and GitLab).
- `Request` and `Response` are plain value objects.
- The only small class allowed purely for testability is `Clock`.

## Rules that always apply

- Every tenant-data query is scoped by `workspace_id`. The workspace membership directory may span workspaces, but must be scoped to the authenticated `account_id` and return only memberships for that account.
- Use prepared statements only.
- Never use `innerHTML` with user data. Use `textContent` or escape.
- All permission checks go through `can(user, action, resource)`.
- Guest visibility is filtered in the API, never in the client.
- Strict Content-Security-Policy, no inline scripts.

## API conventions

- Resource-oriented, versioned under `/api/v1/`.
- Use sensible action endpoints where something is not a pure resource, for example `PATCH /issues/{id}` for issue field changes, `DELETE /issues/{id}` for permanent deletion, and `POST /messages/{id}/issue` to create an issue from a message.
- Read endpoints support `ETag` and `304` so unchanged fallback polls are almost free. The opt-in SSE stream is same-origin and session-cookie authenticated; guests and agent principals cannot subscribe.
- Non-empty API request bodies must use `Content-Type: application/json`. The gateway accepts request bodies up to 1 MiB and returns `413 payload_too_large` above that limit.
- Browser sessions use the `tangent_workspace` cookie to select the active workspace. Bearer tokens are workspace-scoped; non-default workspaces use the `X-Tangent-Workspace` header.
- Project deletion requires a workspace admin browser session and the exact project name. Scheduling deletion hides the project and its data from ordinary access while retaining its ID, membership, work status, and data. Workspace admins can restore it within seven days. The purge runner processes projects before workspaces. It locks each expired project and removes issue references before cascading through the remaining project-owned records. A workspace must retain its project rows until their recovery periods expire and the purge succeeds.
- Project moves require an active browser admin membership for the same account in both workspaces. The move locks both workspaces in ID order, then locks the project and its owned rows. It rekeys these records within one transaction and preserves their IDs. Project access and assignments carry over for active members with matching roles. The destination can hold inactive authors and agent identities to preserve attribution. Workspace-specific invitations, inbox events, presence, and agent grants are discarded for the moved project. GitHub history must satisfy the destination repository policy. Live GitHub tracking carries over when the installation is connected in the destination and the repository is allowed there.
- Bulk project moves use the same permission and transfer rules. The source workspace is locked before determining the set of eligible projects. The batch includes archived projects and commits in one transaction. Projects pending deletion stay in the source workspace and are reported separately.
- Workspace deletion can include a bulk project move to a destination the same account administers. The move and scheduling share one transaction and use the same locks and transfer checks. Projects pending deletion prevent the combined operation. The deletion records the moved project IDs and destination. Workspace recovery can use that record to return projects still available in the original destination. The same account must be an active admin of both workspaces, and the restore and return commit together. Successful recovery consumes the record. Permanent workspace deletion cascades to it.
- Workspace deletion requires a browser session, an admin of the active workspace, the exact workspace name, and zero project rows. The same account must also have an active admin membership in another workspace that is outside the deletion process. Project creation locks its workspace row before checking eligibility. Deletion scheduling locks the target and candidate admin workspaces in ID order and rechecks eligibility under those locks. Pending workspaces are excluded from normal access and workspace listings. Active admins of a pending workspace can use a recovery-only browser session until the seven-day deadline. Other workspace browser sessions can only restore workspaces their account administers. The purge runner rechecks expiry and absence of projects while holding the workspace lock before removing workspace-owned records in one transaction. Global accounts and other workspace memberships survive cleanup. Public authentication rate-limit buckets can operate even after the configured default workspace is purged.
- Issue deletion removes the issue immediately. Its status history, discussion, GitHub issue links, and inbox notifications are removed in the same transaction. The issue board has no deleted-items list or restore route. Migration 055 permanently removes issues that were in the old recoverable deleted state.
- Workspace admins manage only their own email summary subscription through `GET`/`PUT /api/v1/workspace/notifications`. Preferences are stored per workspace and user. The hourly `bin/email-notification-summaries.php` runner sends only due, non-empty summaries to active opted-in admins, using each recipient's selected IANA timezone and 09:00 local schedule. Module lookups use public APIs and remain scoped to one workspace. An optional external HTTP scheduler can invoke the same runner with a configured bearer-token hash; it is disabled by default.
- Workspace admins create one-use invites that Tangent emails to the invited address; raw invite tokens are never returned to the admin. Invite acceptance creates or links the global account, workspace membership, guest project access, and session in one transaction. Admin-initiated password recovery emails use the same typed, one-use credential-token table and revoke all sessions and API tokens for the account across workspaces after a successful reset.
- Cursor-based pagination.
- One consistent JSON error format.
- Unexpected server errors return a generic 500 with an `X-Request-ID`. The matching error log records only that ID, the exception class, and the event type.
- OpenAPI is the contract.

## Database and migrations

- MySQL or MariaDB, `utf8mb4`, InnoDB.
- Migrations are numbered SQL files in `migrations/`, with a table that records which have run. The installer, web upgrader, and CLI use the same runner, which serializes work with a database-scoped advisory lock. Add-column, add-index, and add-constraint steps are reconciled against `information_schema` so a retry can continue when those objects already exist; migration 009 keeps these operations separate for that recovery path. Back up the database before upgrading, and restore it if a failed step leaves an incompatible schema object.

## Inbox events and guest visibility

- Inbox events are recipient-scoped records. Producers write them in the same database transaction as the message, assignment, status change, client comment, or approval that caused them.
- Lounge, project chat, and DM threads are limited to 32 messages including the root. Reply writes bound parent ancestry resolution and reject attempts to exceed this limit. Existing over-depth rows are not repaired by this check: history and event reads may still exceed the database's recursive-query limit for sufficiently deep legacy threads, so deployments with such data need a separate scan and repair or root-ID backfill.
- Event recipients are filtered at creation to active project members and active admins; the actor never receives their own event. Reads are filtered again by recipient, workspace, and current project visibility. Leaving a project hides its old events.
- Guest permissions use an allowlist: a project member guest can read the client view, write a client comment, and approve a requested shared issue. All internal actions remain denied, including workspace, member, issue, chat, token, and inbox access.
- The scratchpad stores one private note per authenticated admin or developer in the current workspace. Guests and agent principals cannot read or write it.
- Guest project lists return only the member's projects and only `id`, `name`, and `slug`. All client-view queries filter `is_shared = 1`, `deleted_at IS NULL`, and exclude cancelled issues before calculating progress, approvals, milestones, or updates.
- Ongoing issues are excluded from internal project and milestone progress denominators and from guest progress, items, approvals, and updates. The classification remains internal to the project team.
- Issues and messages default to internal (`is_shared = 0`, `is_client_visible = 0`). Guest comments are stored in the existing project channel with `is_client_visible = 1`; replies in a thread started by a guest-visible message are also visible in the client view. Guests still cannot read project chat endpoints or unrelated project messages.
- `issue_status_history` records each real status transition. The client timeline and seven-day completion count must use this table because an issue's `updated_at` also changes for title or description edits. The history starts with transitions made after migration 009; past status-change times cannot be reconstructed from `updated_at`.
- Milestone references use a composite `(workspace_id, milestone_id)` foreign key with its default restrict behavior. Deleting a milestone clears matching issue references and deletes the milestone in one transaction; `ON DELETE SET NULL` would also try to null the non-null workspace key.

## Testing (TDD)

- Write the failing test first, then the code.
- **Do not mock the database.** Tests run against a real MySQL test database. Migrations run in setup and each test is rolled back in a transaction.
- **Test the API without HTTP:** build a `Request`, pass it through the gateway, assert on the `Response`.
- Pure logic (router, `can()`, quick-add parser, status transitions) gets plain unit tests.
- Permission and guest-visibility tests are mandatory.
- Frontend tests: use Node's built-in test runner on compiled TypeScript, to avoid new dependencies (to be confirmed).

## Working method

- Build one vertical slice first (auth + projects, from migration to simple UI). It becomes the template for everything else.
- Fix problems in the template or in this file, not repeatedly in later code.
- Run the full test suite before finishing a change.
