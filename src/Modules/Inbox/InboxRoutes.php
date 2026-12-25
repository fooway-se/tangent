<?php

declare(strict_types=1);

namespace Tangent\Modules\Inbox;

use Tangent\Core\AuthenticatedUser;
use Tangent\Core\PositiveId;
use Tangent\Core\Request;
use Tangent\Core\Response;
use Tangent\Core\Router;

final class InboxRoutes
{
    public function __construct(private readonly InboxService $service, private readonly InboxEvents $events)
    {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/api/v1/inbox', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            $etag = Response::etag('task-inbox:' . $this->service->listRevision($user));
            return Response::conditionalJson(
                $etag,
                $request->matchesIfNoneMatch($etag),
                fn (): array => ['issues' => $this->service->list($user)],
            );
        });

        $router->add('GET', '/api/v1/inbox/events', function (Request $request, array $params, AuthenticatedUser $user): Response {
            if (array_key_exists('tab', $request->query) || array_key_exists('before_id', $request->query)) {
                $page = $this->events->page($user, $request->query['tab'] ?? null, $request->query['before_id'] ?? null);
                return self::conditionalResponse($request, $page);
            }
            return self::conditionalResponse($request, ['events' => $this->events->list($user)]);
        });

        $router->add('PATCH', '/api/v1/inbox/events/{id}', function (Request $request, array $params, AuthenticatedUser $user): Response {
            /** @var array{id: string} $params */
            return Response::json(200, ['event' => $this->events->update($user, PositiveId::parse($params['id']), $request->body)]);
        });

        $router->add('POST', '/api/v1/inbox/events/read-all', function (Request $request, array $params, AuthenticatedUser $user): Response {
            $this->events->markAllRead($user);
            return Response::json(204);
        });
    }

    /** @param array<string, mixed> $body */
    private static function conditionalResponse(Request $request, array $body): Response
    {
        $etag = Response::etag(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return Response::conditionalJson($etag, $request->matchesIfNoneMatch($etag), fn (): array => $body);
    }
}
