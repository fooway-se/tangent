<?php

declare(strict_types=1);

use Tangent\Core\Runtime;
use Tangent\Modules\Projects\ProjectRepository;
use Tangent\Modules\Workspaces\WorkspaceDeletion;
use Tangent\Modules\Workspaces\WorkspaceRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

if (!Runtime::isConfigured()) {
    fwrite(STDERR, "Tangent is not configured. Complete installation before purging deleted workspaces.\n");
    exit(1);
}

$pdo = Runtime::database()->pdo();
$deletion = new WorkspaceDeletion($pdo, new WorkspaceRepository($pdo), new ProjectRepository($pdo));
fwrite(STDOUT, sprintf("Permanently deleted %d workspace(s).\n", $deletion->purgeExpired()));
