<?php

declare(strict_types=1);

namespace Tangent\Modules\Projects;

use Tangent\Core\AuthenticatedUser;
use Tangent\Core\PositiveId;
use Tangent\Core\Request;
use Tangent\Core\Response;
use Tangent\Core\Router;

final class ProjectRoutes
{
    public function __construct(
        private readonly ProjectService $service,
        private readonly ProjectDeletion $deletion,
        private readonly ProjectMove $move,
    )
    {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/api/v1/projects', function (Request $request, array $params, AuthenticatedUser $user): Response {
            return Response::json(200, ['projects' => $this->service->list($user)]);
        });

        $router->add('POST', '/api/v1/projects', function (Request $request, array $params, AuthenticatedUser $user): Response {
            return Response::json(201, ['project' => $this->service->create($user, $request->body)]);
        });

        $router->add('GET', '/api/v1/projects/deleted', function (Request $request, array $params, AuthenticatedUser $user): Response {
            return Response::json(200, ['projects' => $this->deletion->list($user)], ['cache-control' => 'no-store']);
        });

        $router->add('GET', '/api/v1/projects/bulk-move', function (Request $request, array $params, AuthenticatedUser $user): Response {
            return Response::json(200, $this->move->bulkPreview($user), ['cache-control' => 'no-store']);
        });

        $router->add('POST', '/api/v1/projects/bulk-move', function (Request $request, array $params, AuthenticatedUser $user): Response {
            $result = $this->move->moveAll($user, $request->body['workspace_id'] ?? null);
            unset($result['moved_project_ids']);
            return Response::json(200, $result, ['cache-control' => 'no-store']);
        });

        $router->add('DELETE', '/api/v1/projects/{id}', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, [
                'project' => $this->deletion->schedule($user, PositiveId::parse($params['id']), $request->body['name'] ?? null),
            ], ['cache-control' => 'no-store']);
        });

        $router->add('POST', '/api/v1/projects/{id}/restore', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            $projectId = PositiveId::parse($params['id']);
            $this->deletion->restore($user, $projectId);
            return Response::json(200, ['project' => $this->service->get($user, $projectId)['project']], ['cache-control' => 'no-store']);
        });

        $router->add('GET', '/api/v1/projects/{id}/move-destinations', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, [
                'workspaces' => $this->move->destinations($user, PositiveId::parse($params['id'])),
            ], ['cache-control' => 'no-store']);
        });

        $router->add('POST', '/api/v1/projects/{id}/move', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, [
                'project' => $this->move->move($user, PositiveId::parse($params['id']), $request->body['workspace_id'] ?? null),
            ], ['cache-control' => 'no-store']);
        });

        $router->add('GET', '/api/v1/projects/{id}/members', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, ['members' => $this->service->members($user, PositiveId::parse($params['id']))]);
        });

        $router->add('GET', '/api/v1/users/{userId}/projects', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{userId: string} $params */
            return Response::json(200, $this->service->guestProjectAccess($user, PositiveId::parse($params['userId'])));
        });

        $router->add('PUT', '/api/v1/users/{userId}/projects', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{userId: string} $params */
            return Response::json(200, $this->service->updateGuestProjectAccess(
                $user,
                PositiveId::parse($params['userId']),
                $request->body,
            ));
        });

        $router->add('PUT', '/api/v1/projects/{id}/members/{userId}', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string, userId: string} $params */
            $member = $this->service->addMember(
                $user,
                PositiveId::parse($params['id']),
                PositiveId::parse($params['userId']),
            );
            return Response::json(200, ['member' => $member]);
        });

        $router->add('DELETE', '/api/v1/projects/{id}/members/{userId}', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string, userId: string} $params */
            $this->service->removeMember(
                $user,
                PositiveId::parse($params['id']),
                PositiveId::parse($params['userId']),
            );
            return new Response(204);
        });

        $router->add('PUT', '/api/v1/projects/{id}/pin', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, $this->service->pin($user, PositiveId::parse($params['id'])));
        });

        $router->add('DELETE', '/api/v1/projects/{id}/pin', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            $this->service->unpin($user, PositiveId::parse($params['id']));
            return new Response(204);
        });

        $router->add('GET', '/api/v1/projects/{id}', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, $this->service->get($user, PositiveId::parse($params['id'])));
        });

        $router->add('PATCH', '/api/v1/projects/{id}', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, [
                'project' => $this->service->update($user, PositiveId::parse($params['id']), $request->body),
            ]);
        });

        $router->add('GET', '/api/v1/projects/{id}/notes', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, $this->service->notes($user, PositiveId::parse($params['id'])));
        });

        $router->add('PUT', '/api/v1/projects/{id}/notes', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, $this->service->saveNotes($user, PositiveId::parse($params['id']), $request->body));
        });
    }

}
