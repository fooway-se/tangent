<?php

declare(strict_types=1);

use Tangent\Core\Runtime;
use Tangent\Modules\Projects\ProjectDeletion;
use Tangent\Modules\Projects\ProjectRepository;
use Tangent\Modules\Workspaces\WorkspaceDeletion;
use Tangent\Modules\Workspaces\WorkspaceRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

if (!Runtime::isConfigured()) {
    fwrite(STDERR, "Tangent is not configured. Complete installation before purging deleted projects and workspaces.\n");
    exit(1);
}

$pdo = Runtime::database()->pdo();
$projects = new ProjectRepository($pdo);
$projectDeletion = new ProjectDeletion($pdo, $projects);
$workspaceDeletion = new WorkspaceDeletion($pdo, new WorkspaceRepository($pdo), $projects);
fwrite(STDOUT, sprintf("Permanently deleted %d project(s).\n", $projectDeletion->purgeExpired()));
fwrite(STDOUT, sprintf("Permanently deleted %d workspace(s).\n", $workspaceDeletion->purgeExpired()));
