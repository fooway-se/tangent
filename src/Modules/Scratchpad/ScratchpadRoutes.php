<?php

declare(strict_types=1);

namespace Tangent\Modules\Scratchpad;

use Tangent\Core\AuthenticatedUser;
use Tangent\Core\Request;
use Tangent\Core\Response;
use Tangent\Core\Router;

final class ScratchpadRoutes
{
    public function __construct(private readonly ScratchpadService $service)
    {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/api/v1/scratchpad', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            $note = $this->service->read($user);
            $etag = Response::etag(json_encode($note, JSON_THROW_ON_ERROR));
            return Response::conditionalJson($etag, $request->matchesIfNoneMatch($etag), fn (): array => $note);
        });

        $router->add('PUT', '/api/v1/scratchpad', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            return Response::json(200, $this->service->save($user, $request->body));
        });
    }
}
