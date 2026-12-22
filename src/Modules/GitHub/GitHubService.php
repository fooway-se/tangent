<?php

declare(strict_types=1);

namespace Tangent\Modules\GitHub;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Tangent\Core\ApiException;
use Tangent\Core\AppConfig;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Permissions;
use Tangent\Core\Request;
use Tangent\Core\WorkspaceRealtimeFeed;
use Tangent\Modules\Inbox\InboxEvents;
use Tangent\Modules\Issues\IssueRepository;
use Tangent\Modules\Projects\ProjectLifecycle;
use Tangent\Modules\Projects\ProjectRepository;
use Tangent\Modules\Projects\ProjectTransferSnapshot;

/**
 * @phpstan-import-type Issue from IssueRepository
 * @phpstan-import-type Project from ProjectRepository
 * @phpstan-import-type GithubRepository from ProjectRepository
 * @phpstan-import-type PullRequest from GitHubPullRequestRepository
 * @phpstan-type PullRequestUrlTarget array{owner: string, repository: string, number: int}
 * @phpstan-type WebhookPayload array{...<string, mixed>}
 */
final class GitHubService
{
    /** @var array<int, string> */
    private array $workspaceSlugs = [];

    public function __construct(
        private readonly GitHubApiClient $client,
        private readonly GitHubInstallationRepository $installations,
        private readonly GitHubPullRequestRepository $pullRequests,
        private readonly GitHubCommitRepository $commits,
        private readonly GitHubCheckRunRepository $checkRuns,
        private readonly ProjectRepository $projects,
        private readonly IssueRepository $issues,
        private readonly InboxEvents $inboxEvents,
        private readonly PDO $pdo,
        private readonly AppConfig $config,
        private readonly ?WorkspaceRealtimeFeed $realtimeFeed = null,
    ) {
    }

    /** @return array{configured: bool, can_connect: bool, connected: bool, repositories: list<array{id: int, installation_id: int, owner: string, name: string, full_name: string, html_url: string, default_branch: string|null, private: bool}>} */
    public function repositories(AuthenticatedUser $user): array
    {
        $this->requireAdmin($user);
        $installations = $this->installations->listForWorkspace($user->workspaceId);
        $repositories = [];
        $configured = $this->client->isConfigured() && $this->config->githubAppSlug !== '';
        if ($configured) {
            foreach ($installations as $installation) {
                try {
                    foreach ($this->client->repositories($installation['installation_id']) as $repository) {
                        if ($this->repositoryAllowed($user->workspaceId, (string) ($repository['full_name'] ?? ''))) {
                            $repositories[] = $repository;
                        }
                    }
                } catch (ApiException $exception) {
                    if (!in_array($exception->status, [403, 404], true)) throw $exception;
                }
            }
        }
        usort($repositories, static fn (array $left, array $right): int => strcasecmp($left['full_name'], $right['full_name']));
        return [
            'configured' => $configured,
            'can_connect' => $configured && $this->client->isUserAuthorizationConfigured(),
            'connected' => $installations !== [],
            'repositories' => $repositories,
        ];
    }

    /**
     * @return array{url: non-falsy-string}
     */
    public function startInstallation(AuthenticatedUser $user): array
    {
        $this->requireAdmin($user);
        $this->requireSetupSession($user);
        if (!$this->client->isConfigured() || $this->config->githubAppSlug === '' || !$this->client->isUserAuthorizationConfigured()) {
            throw new ApiException(503, 'github_not_configured', 'Configure the GitHub App and user authorization before connecting a repository.');
        }
        $state = bin2hex(random_bytes(32));
        $this->installations->createState($user->workspaceId, $user->id, $user->tokenId, hash('sha256', $state));
        $url = 'https://github.com/apps/' . rawurlencode($this->config->githubAppSlug)
            . '/installations/new?state=' . rawurlencode($state);
        return ['url' => $url];
    }

    public function beginInstallationAuthorization(AuthenticatedUser $user, int $installationId, string $state): string
    {
        $this->requireAdmin($user);
        $this->requireSetupSession($user);
        if ($installationId < 1 || preg_match('/^[a-f0-9]{64}$/', $state) !== 1) {
            throw new ApiException(400, 'github_setup_invalid', 'The GitHub setup response is invalid. Start the connection again.');
        }
        if (!$this->installations->bindInstallation(
            $user->workspaceId,
            $user->id,
            $user->tokenId,
            hash('sha256', $state),
            $installationId,
        )) {
            throw new ApiException(403, 'github_setup_state_invalid', 'The GitHub setup link expired or was already used. Start the connection again.');
        }
        $callbackUrl = rtrim($this->config->publicAppUrl, '/') . '/api/v1/github/setup/authorize';
        return $this->client->userAuthorizationUrl($state, $callbackUrl);
    }

    public function completeInstallation(AuthenticatedUser $user, string $code, string $state): void
    {
        $this->requireAdmin($user);
        $this->requireSetupSession($user);
        if ($code === '' || strlen($code) > 2048 || preg_match('/^[a-f0-9]{64}$/', $state) !== 1) {
            throw new ApiException(400, 'github_setup_invalid', 'The GitHub authorization response is invalid. Start the connection again.');
        }
        $stateHash = hash('sha256', $state);
        $installationId = $this->installations->installationForState(
            $user->workspaceId,
            $user->id,
            $user->tokenId,
            $stateHash,
        );
        if ($installationId === null) {
            throw new ApiException(403, 'github_setup_state_invalid', 'The GitHub setup link expired or was already used. Start the connection again.');
        }
        if (!$this->client->canUserAccessInstallation($code, $installationId)) {
            throw new ApiException(403, 'github_installation_not_authorized', 'The authorized GitHub user cannot access this installation. Start the connection again with an account that can manage it.');
        }
        $installation = $this->client->verifyInstallation($installationId);
        $accountLogin = $installation['account']['login'] ?? null;
        if (!is_string($accountLogin) || $accountLogin === '') {
            throw new ApiException(422, 'github_setup_invalid', 'GitHub did not identify the installation account.');
        }
        if (!$this->installations->consumeState(
            $user->workspaceId,
            $user->id,
            $user->tokenId,
            $stateHash,
            $installationId,
        )) {
            throw new ApiException(403, 'github_setup_state_invalid', 'The GitHub setup link expired or was already used. Start the connection again.');
        }
        $this->installations->add($user->workspaceId, $installationId, $accountLogin, $user->id);
    }

    /** @return GithubRepository */
    public function repositoryForWorkspace(int $workspaceId, int $repositoryId): array
    {
        if ($repositoryId < 1) throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository available to this workspace.');
        foreach ($this->installations->listForWorkspace($workspaceId) as $installation) {
            try {
                foreach ($this->client->repositories($installation['installation_id']) as $repository) {
                    if ((int) $repository['id'] === $repositoryId
                        && $this->repositoryAllowed($workspaceId, (string) ($repository['full_name'] ?? ''))) return $repository;
                }
            } catch (ApiException $exception) {
                if (!in_array($exception->status, [403, 404], true)) throw $exception;
            }
        }
        throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository connected to this workspace.');
    }

    /** @return GithubRepository */
    public function repositoryForInstallation(
        int $workspaceId,
        int $installationId,
        int $repositoryId,
        string $owner,
        string $repositoryName,
    ): array
    {
        if ($installationId < 1 || $repositoryId < 1 || trim($owner) === '' || trim($repositoryName) === ''
            || !$this->installations->isConnectedForWorkspace($workspaceId, $installationId)) {
            throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository connected to this workspace.');
        }

        if (!$this->repositoryAllowed($workspaceId, $owner . '/' . $repositoryName)) {
            throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository available to this workspace.');
        }

        try {
            $repository = $this->client->repositoryById($installationId, $repositoryId, $owner, $repositoryName);
        } catch (ApiException $exception) {
            if (!in_array($exception->status, [403, 404], true)) throw $exception;
            throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository connected to this workspace.');
        }

        if ((int) ($repository['id'] ?? 0) !== $repositoryId) {
            throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository connected to this workspace.');
        }
        foreach (['owner', 'name', 'full_name', 'html_url'] as $field) {
            // Preserve rejection when the remote repository omits a required field.
            // @phpstan-ignore nullCoalesce.unnecessary
            if (!is_string($repository[$field] ?? null) || $repository[$field] === '') {
                throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository connected to this workspace.');
            }
        }

        if (!$this->repositoryAllowed($workspaceId, $repository['full_name'])) {
            throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository available to this workspace.');
        }

        $repository['installation_id'] = $installationId;
        return $repository;
    }

    /** @param GithubRepository $repository */
    public function revalidateRepositoryConnection(int $workspaceId, array $repository): void
    {
        $installationId = (int) ($repository['installation_id'] ?? 0);
        if ($installationId < 1 || !$this->installations->isConnectedForWorkspaceForUpdate($workspaceId, $installationId)
            || !$this->repositoryAllowed($workspaceId, (string) ($repository['full_name'] ?? ''))) {
            throw new ApiException(422, 'validation_failed', 'Choose a GitHub repository connected to this workspace.');
        }
    }

    /** @param GithubRepository|null $repository */
    public function canWorkspaceViewRepository(int $workspaceId, ?array $repository): bool
    {
        return $repository === null || $this->repositoryAllowed($workspaceId, (string) ($repository['full_name'] ?? ''));
    }

    /** @param GithubRepository|null $repository */
    public function captureForMove(ProjectTransferSnapshot $snapshot, int $destinationId, ?array $repository): bool
    {
        $this->pullRequests->captureForMove($snapshot);
        $this->commits->captureForMove($snapshot);
        $this->checkRuns->captureForMove($snapshot);
        $historyRows = array_merge($snapshot->rows('issue_pull_requests'), $snapshot->rows('issue_commits'));
        /** @var array{repository_full_name: mixed, ...<string, mixed>} $record */
        foreach ($historyRows as $record) {
            if (!$this->repositoryAllowed($destinationId, (string) $record['repository_full_name'])) {
                throw new ApiException(409, 'project_move_github_scope', 'The destination workspace must allow the repositories in this project’s GitHub history.');
            }
        }

        return $repository !== null
            && $this->repositoryAllowed($destinationId, $repository['full_name'])
            && $this->installations->isConnectedForWorkspaceForUpdate($destinationId, (int) $repository['installation_id']);
    }

    /** @return list<PullRequest> */
    public function listPullRequests(AuthenticatedUser $user, int $issueId): array
    {
        $this->requireInternalUser($user);
        [, $project] = $this->issueAndProject($user, $issueId, 'issues.read');
        // Keep the defensive default for callers with an incomplete project array.
        // @phpstan-ignore nullCoalesce.unnecessary
        if (!$this->canWorkspaceViewRepository($user->workspaceId, $project['github_repository'] ?? null)) return [];
        $pullRequests = $this->pullRequests->listForIssue($user->workspaceId, $issueId);
        $checkRuns = $this->checkRuns->listForPullRequests($pullRequests);
        foreach ($pullRequests as &$pullRequest) {
            $pullRequest['check_runs'] = $checkRuns[$pullRequest['id']] ?? [];
        }
        unset($pullRequest);
        return $pullRequests;
    }

    /**
     * @return list<array{id: int, repository_full_name: string, sha: string, message: string, html_url: string, author_login: string, committed_at: string}>
     */
    public function listCommits(AuthenticatedUser $user, int $issueId): array
    {
        $this->requireInternalUser($user);
        [, $project] = $this->issueAndProject($user, $issueId, 'issues.read');
        // Keep the defensive default for callers with an incomplete project array.
        // @phpstan-ignore nullCoalesce.unnecessary
        if (!$this->canWorkspaceViewRepository($user->workspaceId, $project['github_repository'] ?? null)) return [];
        return $this->commits->listForIssue($user->workspaceId, $issueId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function linkPullRequest(AuthenticatedUser $user, int $issueId, array $input): array
    {
        $this->requireInternalUser($user);
        [$issue, $project] = $this->issueAndProject($user, $issueId, 'issues.update');
        ProjectLifecycle::requireWritable($project['status']);
        $repository = $project['github_repository'];
        if ($repository === null) {
            throw new ApiException(409, 'github_repository_not_connected', 'Connect a GitHub repository to this project first.');
        }
        if (!$this->repositoryAllowed($user->workspaceId, (string) ($repository['full_name'] ?? ''))) {
            throw new ApiException(404, 'not_found', 'The issue was not found.');
        }
        $url = is_string($input['url'] ?? null) ? trim($input['url']) : '';
        $target = self::parsePullRequestUrl($url);
        if (strcasecmp($target['owner'], $repository['owner']) !== 0
            || strcasecmp($target['repository'], $repository['name']) !== 0) {
            throw new ApiException(422, 'github_pull_request_repository_mismatch', 'The pull request must belong to the repository connected to this project.');
        }
        $remote = $this->client->pullRequest(
            (int) $repository['installation_id'],
            (int) $repository['id'],
            $repository['owner'],
            $repository['name'],
            $target['number'],
        );
        $pullRequest = self::normalizePullRequest($remote, $target['number'], $repository['full_name']);
        return $this->pullRequests->create(
            $user->workspaceId,
            (int) $project['id'],
            (int) $issue['id'],
            $user->id,
            $repository,
            $pullRequest,
        );
    }

    public function unlinkPullRequest(AuthenticatedUser $user, int $issueId, int $pullRequestId): void
    {
        $this->requireInternalUser($user);
        [, $project] = $this->issueAndProject($user, $issueId, 'issues.update');
        ProjectLifecycle::requireWritable($project['status']);
        if (!$this->pullRequests->delete($user->workspaceId, $issueId, $pullRequestId)) {
            throw new ApiException(404, 'not_found', 'The linked pull request was not found.');
        }
    }

    /**
     * @return array{accepted: bool, duplicate: bool}
     */
    public function handleWebhook(Request $request): array
    {
        $secret = $this->config->githubWebhookSecret;
        $signature = $request->header('X-Hub-Signature-256');
        if ($secret === '' || $signature === null || $request->rawBody === '') {
            throw new ApiException(401, 'github_signature_invalid', 'The GitHub webhook signature is missing or invalid.');
        }
        $expected = 'sha256=' . hash_hmac('sha256', $request->rawBody, $secret);
        if (!hash_equals($expected, $signature)) {
            throw new ApiException(401, 'github_signature_invalid', 'The GitHub webhook signature is missing or invalid.');
        }
        $deliveryId = $request->header('X-GitHub-Delivery');
        $eventType = $request->header('X-GitHub-Event');
        if ($deliveryId === null || $deliveryId === '' || strlen($deliveryId) > 100 || $eventType === null) {
            throw new ApiException(400, 'github_webhook_invalid', 'The GitHub webhook headers are invalid.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            if (!$this->pullRequests->recordDelivery($deliveryId, $eventType)) {
                if ($ownsTransaction) $this->pdo->commit();
                return ['accepted' => true, 'duplicate' => true];
            }
            $changedWorkspaceIds = [];
            if ($eventType === 'pull_request') $changedWorkspaceIds = $this->processPullRequestWebhook($request->body);
            if ($eventType === 'push') $changedWorkspaceIds = $this->processPushWebhook($request->body);
            if ($eventType === 'check_run') $changedWorkspaceIds = $this->processCheckRunWebhook($request->body);
            foreach (array_unique($changedWorkspaceIds) as $workspaceId) {
                $this->realtimeFeed?->notifyWorkspace($workspaceId);
            }
            if ($ownsTransaction) $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
        return ['accepted' => true, 'duplicate' => false];
    }

    /** @param WebhookPayload $payload
     *  @return array{}|array{int} */
    private function processPushWebhook(array $payload): array
    {
        $issueId = IssueBranchName::issueIdFromRef($payload['ref'] ?? null);
        $repository = $payload['repository'] ?? null;
        $installationId = is_array($payload['installation'] ?? null) ? (int) ($payload['installation']['id'] ?? 0) : 0;
        $repositoryId = is_array($repository) ? (int) ($repository['id'] ?? 0) : 0;
        $repositoryFullName = is_array($repository) ? ($repository['full_name'] ?? null) : null;
        if ($issueId === null || $installationId < 1 || $repositoryId < 1 || !is_string($repositoryFullName)) return [];

        $target = $this->commits->findTargetForPush($repositoryId, $installationId, $issueId);
        if ($target === null || strcasecmp($repositoryFullName, (string) $target['github_repository_full_name']) !== 0
            || !$this->repositoryAllowed((int) $target['workspace_id'], $repositoryFullName)) return [];

        $commitRows = is_array($payload['commits'] ?? null) ? $payload['commits'] : [];
        $recordedCount = 0;
        foreach ($commitRows as $commitRow) {
            if (!is_array($commitRow)) continue;
            $commit = GitHubCommitPayload::normalize($commitRow, (string) $target['github_repository_full_name']);
            if ($commit === null) continue;
            if ($this->commits->record(
                $target['workspace_id'],
                $target['project_id'],
                $target['issue_id'],
                $target['github_repository_id'],
                (string) $target['github_repository_full_name'],
                $commit,
            )) {
                $recordedCount++;
            }
        }

        if ($recordedCount > 0) {
            // A non-null issue ID is returned only after the ref has been validated.
            // @phpstan-ignore offsetAccess.notFound
            $ref = (string) $payload['ref'];
            $branch = substr($ref, strlen('refs/heads/'));
            $this->inboxEvents->recordGitHubCommits(
                $target['workspace_id'],
                $target['project_id'],
                $target['issue_id'],
                $recordedCount,
                $branch,
            );
            return [(int) $target['workspace_id']];
        }
        return [];
    }

    /** @param WebhookPayload $payload
     *  @return list<int> */
    private function processCheckRunWebhook(array $payload): array
    {
        $checkRunPayload = $payload['check_run'] ?? null;
        $repository = $payload['repository'] ?? null;
        $installationId = is_array($payload['installation'] ?? null) ? (int) ($payload['installation']['id'] ?? 0) : 0;
        $repositoryId = is_array($repository) ? (int) ($repository['id'] ?? 0) : 0;
        $repositoryFullName = is_array($repository) ? ($repository['full_name'] ?? null) : null;
        if (!is_array($checkRunPayload) || !is_array($repository) || $installationId < 1 || $repositoryId < 1
            || !is_string($repositoryFullName)) return [];

        $checkRun = GitHubCheckRun::normalize($checkRunPayload);
        $pullRequestRows = is_array($checkRunPayload['pull_requests'] ?? null) ? $checkRunPayload['pull_requests'] : [];
        if ($checkRun === null || $pullRequestRows === []) return [];

        $changedWorkspaceIds = [];
        foreach ($pullRequestRows as $pullRequestRow) {
            $number = is_array($pullRequestRow) ? (int) ($pullRequestRow['number'] ?? 0) : 0;
            if ($number < 1) continue;
            foreach ($this->pullRequests->findAllForWebhook($repositoryId, $number, $installationId) as $linked) {
                if ($linked['connected_repository_id'] !== $repositoryId
                    || $linked['connected_installation_id'] !== $linked['github_installation_id']
                    || $installationId !== $linked['github_installation_id']
                    || strcasecmp($repositoryFullName, (string) $linked['repository_full_name']) !== 0
                    || !$this->repositoryAllowed((int) $linked['workspace_id'], $repositoryFullName)) continue;
                if ($this->checkRuns->record((int) $linked['id'], $checkRun)) {
                    $changedWorkspaceIds[] = (int) $linked['workspace_id'];
                }
            }
        }
        return array_values(array_unique($changedWorkspaceIds));
    }

    /** @param WebhookPayload $payload
     *  @return list<int> */
    private function processPullRequestWebhook(array $payload): array
    {
        $action = $payload['action'] ?? null;
        $repository = $payload['repository'] ?? null;
        $remotePullRequest = $payload['pull_request'] ?? null;
        $repositoryId = is_array($repository) ? (int) ($repository['id'] ?? 0) : 0;
        $installationId = is_array($payload['installation'] ?? null) ? (int) ($payload['installation']['id'] ?? 0) : 0;
        $number = is_array($remotePullRequest) ? (int) ($remotePullRequest['number'] ?? $payload['number'] ?? 0) : 0;
        if (!is_string($action) || $repositoryId < 1 || $installationId < 1 || $number < 1
            || !is_array($repository) || !is_array($remotePullRequest)) return [];

        $linkedPullRequests = $this->pullRequests->findAllForWebhook($repositoryId, $number, $installationId);
        if ($linkedPullRequests === [] && $action === 'opened') {
            $head = $remotePullRequest['head'] ?? null;
            $issueId = IssueBranchName::issueIdFromBranch(is_array($head) ? ($head['ref'] ?? null) : null);
            if ($issueId !== null) {
                $target = $this->pullRequests->findAutoLinkTarget($repositoryId, $installationId, $issueId);
                if ($target !== null
                    && is_string($repository['full_name'] ?? null)
                    && strcasecmp($repository['full_name'], (string) $target['full_name']) === 0
                    && $this->repositoryAllowed((int) $target['workspace_id'], $repository['full_name'])) {
                    // This call validates the payload before the original create path normalizes it again.
                    // @phpstan-ignore assign.overwritten
                    $pullRequest = self::normalizePullRequest($remotePullRequest, $number, (string) $target['full_name']);
                    $connectedRepository = [
                        'installation_id' => $target['github_installation_id'],
                        'id' => $target['github_repository_id'],
                        'owner' => $target['owner'],
                        'name' => $target['name'],
                        'full_name' => $target['full_name'],
                    ];
                    $this->pullRequests->createAutomatically(
                        $target['workspace_id'],
                        $target['project_id'],
                        $issueId,
                        $connectedRepository,
                        self::normalizePullRequest($remotePullRequest, $number, (string) $target['full_name']),
                    );
                    $linkedPullRequests = $this->pullRequests->findAllForWebhook($repositoryId, $number, $installationId);
                }
            }
        }
        if ($linkedPullRequests === []) return [];

        $changedWorkspaceIds = [];
        foreach ($linkedPullRequests as $linked) {
            if ($linked['connected_repository_id'] !== $repositoryId
                || $linked['connected_installation_id'] !== $linked['github_installation_id']
                || $installationId !== $linked['github_installation_id']
                || strcasecmp((string) ($repository['full_name'] ?? ''), (string) $linked['repository_full_name']) !== 0
                || !$this->repositoryAllowed((int) $linked['workspace_id'], (string) $linked['repository_full_name'])) continue;

            $pullRequest = self::normalizePullRequest($remotePullRequest, $number, (string) $linked['repository_full_name']);
            if (strtotime($pullRequest['updated_at']) < strtotime((string) $linked['github_updated_at'])) continue;
            $oldState = $linked['state'];
            $oldDraft = $linked['is_draft'];
            if (!$this->pullRequests->updateFromWebhook((int) $linked['id'], $pullRequest)) continue;
            if ($oldState === $pullRequest['state'] && $oldDraft === $pullRequest['is_draft']
                && !in_array($action, ['opened', 'reopened', 'closed', 'ready_for_review', 'converted_to_draft', 'review_requested'], true)) continue;

            $actionText = match ($action) {
                'opened' => 'opened',
                'reopened' => 'reopened',
                'closed' => $pullRequest['state'] === 'merged' ? 'merged' : 'closed',
                'ready_for_review' => 'is ready for review',
                'converted_to_draft' => 'was changed to draft',
                'review_requested' => 'has a review requested',
                default => 'was updated',
            };
            $title = 'GitHub pull request ' . $actionText;
            $detail = $linked['repository_full_name'] . ' #' . $number . ' · ' . $pullRequest['title'];
            $this->inboxEvents->recordGitHubPullRequest(
                (int) $linked['workspace_id'],
                (int) $linked['project_id'],
                (int) $linked['issue_id'],
                $title,
                $detail,
            );
            $changedWorkspaceIds[] = (int) $linked['workspace_id'];
        }
        return array_values(array_unique($changedWorkspaceIds));
    }

    /** @return array{0: Issue, 1: Project} */
    private function issueAndProject(AuthenticatedUser $user, int $issueId, string $action): array
    {
        $issue = $this->issues->find($user->workspaceId, $issueId);
        if ($issue === null) throw new ApiException(404, 'not_found', 'The issue was not found.');
        $project = $this->projects->find($user->workspaceId, (int) $issue['project_id']);
        if ($project === null) throw new ApiException(404, 'not_found', 'The issue was not found.');
        $isMember = $this->projects->isMember($user->workspaceId, (int) $project['id'], $user->id);
        if (!Permissions::can($user, $action, ['is_member' => $isMember])) {
            throw new ApiException(404, 'not_found', 'The issue was not found.');
        }
        return [$issue, $project];
    }

    private function requireAdmin(AuthenticatedUser $user): void
    {
        if ($user->role !== 'admin') throw new ApiException(403, 'forbidden', 'Only workspace admins can connect GitHub.');
    }

    private function requireSetupSession(AuthenticatedUser $user): void
    {
        if ($user->authenticationMethod !== 'cookie') {
            throw new ApiException(403, 'github_setup_session_required', 'Connect a GitHub installation from a signed-in browser session.');
        }
    }

    private function requireInternalUser(AuthenticatedUser $user): void
    {
        if ($user->role === 'guest') throw new ApiException(404, 'not_found', 'The issue was not found.');
    }

    private function repositoryAllowed(int $workspaceId, string $fullName): bool
    {
        $allowlist = $this->config->githubRepositoryAllowlist;
        if ($allowlist === null) return true;

        $workspaceSlug = $this->workspaceSlug($workspaceId);
        $allowedRepositories = $allowlist[$workspaceSlug] ?? null;
        if (!is_array($allowedRepositories)) return false;
        foreach ($allowedRepositories as $allowedRepository) {
            if (is_string($allowedRepository) && trim($allowedRepository) !== ''
                && strcasecmp(trim($allowedRepository), $fullName) === 0) return true;
        }
        return false;
    }

    private function workspaceSlug(int $workspaceId): string
    {
        if (!array_key_exists($workspaceId, $this->workspaceSlugs)) {
            $statement = $this->pdo->prepare('SELECT slug FROM workspaces WHERE id = :workspace_id LIMIT 1');
            $statement->execute(['workspace_id' => $workspaceId]);
            $slug = $statement->fetchColumn();
            $this->workspaceSlugs[$workspaceId] = is_string($slug) ? $slug : '';
        }
        return $this->workspaceSlugs[$workspaceId];
    }

    /** @return PullRequestUrlTarget */
    private static function parsePullRequestUrl(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || strtolower((string) ($parts['host'] ?? '')) !== 'github.com'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new ApiException(422, 'validation_failed', 'Enter a GitHub pull request URL.');
        }
        if (preg_match('#^/([A-Za-z0-9_.-]{1,100})/([A-Za-z0-9_.-]{1,100})/pull/([1-9][0-9]*)/?$#', (string) ($parts['path'] ?? ''), $matches) !== 1) {
            throw new ApiException(422, 'validation_failed', 'Enter a URL in the form https://github.com/owner/repository/pull/123.');
        }
        $number = filter_var($matches[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4_294_967_295]]);
        if ($number === false) throw new ApiException(422, 'validation_failed', 'The pull request number is invalid.');
        return ['owner' => $matches[1], 'repository' => $matches[2], 'number' => $number];
    }

    /**
     * @param array{number?: mixed, title?: mixed, html_url?: mixed, state?: mixed, updated_at?: mixed, merged_at?: mixed, user?: mixed, draft?: mixed, ...<string, mixed>} $pullRequest
     * @return array{number: int, title: string, html_url: string, state: string, is_draft: bool, author_login: string, updated_at: string}
     */
    private static function normalizePullRequest(array $pullRequest, int $expectedNumber, string $expectedRepository): array
    {
        $number = (int) ($pullRequest['number'] ?? 0);
        $title = $pullRequest['title'] ?? null;
        $url = $pullRequest['html_url'] ?? null;
        $state = $pullRequest['state'] ?? null;
        $updatedAt = $pullRequest['updated_at'] ?? null;
        if ($number !== $expectedNumber || !is_string($title) || !is_string($url) || !is_string($state)
            || !in_array($state, ['open', 'closed'], true) || !is_string($updatedAt)
            || strtotime($updatedAt) === false) {
            throw new ApiException(502, 'github_invalid_response', 'GitHub returned incomplete pull request details.');
        }
        try {
            $urlTarget = self::parsePullRequestUrl($url);
        } catch (ApiException) {
            throw new ApiException(502, 'github_invalid_response', 'GitHub returned an invalid pull request URL.');
        }
        if ($urlTarget['number'] !== $expectedNumber
            || strcasecmp($urlTarget['owner'] . '/' . $urlTarget['repository'], $expectedRepository) !== 0) {
            throw new ApiException(502, 'github_invalid_response', 'GitHub returned a pull request for a different repository.');
        }
        $mergedAt = $pullRequest['merged_at'] ?? null;
        $author = is_array($pullRequest['user'] ?? null) ? (string) ($pullRequest['user']['login'] ?? '') : '';
        return [
            'number' => $number,
            'title' => $title,
            'html_url' => $url,
            'state' => $mergedAt !== null ? 'merged' : $state,
            'is_draft' => (bool) ($pullRequest['draft'] ?? false),
            'author_login' => $author,
            'updated_at' => (new DateTimeImmutable($updatedAt))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }
}
