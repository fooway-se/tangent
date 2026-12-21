<?php

declare(strict_types=1);

namespace Tangent\Modules\Chat;

use Tangent\Core\ApiException;
use Tangent\Core\AuthenticatedUser;
use Tangent\Core\PositiveId;
use Tangent\Core\Request;
use Tangent\Core\Response;
use Tangent\Core\Router;

final class ChatRoutes
{
    public function __construct(private readonly ChatService $service)
    {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/api/v1/lounge/members', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            return Response::json(200, $this->service->loungeMembers($user));
        });

        $router->add('POST', '/api/v1/lounge/presence', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            return Response::json(200, $this->service->heartbeatLoungePresence($user));
        });

        $router->add('GET', '/api/v1/lounge/presence', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            return Response::json(200, $this->service->loungePresence($user));
        });

        $router->add('GET', '/api/v1/lounge/messages', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            $result = $this->service->loungeMessages(
                $user,
                self::sinceId($request),
                $request->header('If-None-Match'),
            );
            if ($result['not_modified']) {
                return Response::notModified([
                    'ETag' => $result['etag'],
                    'Cache-Control' => 'no-cache',
                ]);
            }

            return Response::json(200, ['messages' => $result['messages']], [
                'ETag' => $result['etag'],
                'Cache-Control' => 'no-cache',
            ]);
        });

        $router->add('POST', '/api/v1/lounge/messages', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            return Response::json(201, [
                'message' => $this->service->sendLoungeMessage($user, $request->body),
            ]);
        });

        $router->add('GET', '/api/v1/lounge/dms', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            return Response::json(200, $this->service->loungeDms($user));
        });

        $router->add('GET', '/api/v1/lounge/dms/{userId}/messages', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            /** @var array{userId: string} $params */
            $result = $this->service->loungeDmMessages(
                $user,
                PositiveId::parse($params['userId']),
                self::sinceId($request),
                $request->header('If-None-Match'),
            );
            if ($result['not_modified']) {
                return Response::notModified([
                    'ETag' => $result['etag'],
                    'Cache-Control' => 'no-cache',
                ]);
            }

            return Response::json(200, ['messages' => $result['messages']], [
                'ETag' => $result['etag'],
                'Cache-Control' => 'no-cache',
            ]);
        });

        $router->add('POST', '/api/v1/lounge/dms/{userId}/messages', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            /** @var array{userId: string} $params */
            return Response::json(201, ['message' => $this->service->sendLoungeDmMessage(
                $user,
                PositiveId::parse($params['userId']),
                $request->body,
            )]);
        });

        $router->add('GET', '/api/v1/projects/{id}/messages/{messageId}', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            /** @var array{id: string, messageId: string} $params */
            return Response::json(200, ['message' => $this->service->message(
                $user,
                PositiveId::parse($params['id']),
                PositiveId::parse($params['messageId']),
            )]);
        });

        $router->add('GET', '/api/v1/events', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            $result = $this->service->events(
                $user,
                self::eventCursor($request),
                self::sinceId($request),
                $request->header('If-None-Match'),
            );
            if ($result['not_modified']) {
                return Response::notModified([
                    'ETag' => $result['etag'],
                    'Cache-Control' => 'no-cache',
                ]);
            }

            return Response::json(200, ['events' => $result['events']], [
                'ETag' => $result['etag'],
                'Cache-Control' => 'no-cache',
            ]);
        });

        $router->add('GET', '/api/v1/projects/{id}/events', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            /** @var array{id: string} $params */
            $result = $this->service->projectEvents(
                $user,
                PositiveId::parse($params['id']),
                self::eventCursor($request),
                self::sinceId($request),
                $request->header('If-None-Match'),
            );
            if ($result['not_modified']) {
                return Response::notModified([
                    'ETag' => $result['etag'],
                    'Cache-Control' => 'no-cache',
                ]);
            }

            return Response::json(200, ['events' => $result['events']], [
                'ETag' => $result['etag'],
                'Cache-Control' => 'no-cache',
            ]);
        });

        $router->add('GET', '/api/v1/projects/{id}/messages', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            /** @var array{id: string} $params */
            $result = $this->service->messages(
                $user,
                PositiveId::parse($params['id']),
                self::sinceId($request),
                $request->header('If-None-Match'),
            );
            if ($result['not_modified']) {
                return Response::notModified([
                    'ETag' => $result['etag'],
                    'Cache-Control' => 'no-cache',
                ]);
            }

            return Response::json(200, ['messages' => $result['messages']], [
                'ETag' => $result['etag'],
                'Cache-Control' => 'no-cache',
            ]);
        });

        $router->add('POST', '/api/v1/projects/{id}/presence', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            /** @var array{id: string} $params */
            return Response::json(200, $this->service->heartbeatProjectPresence(
                $user,
                PositiveId::parse($params['id']),
            ));
        });

        $router->add('POST', '/api/v1/projects/{id}/messages', function (
            Request $request,
            array $params,
            AuthenticatedUser $user,
        ): Response {
            /** @var array{id: string} $params */
            return Response::json(201, [
                'message' => $this->service->sendMessage(
                    $user,
                    PositiveId::parse($params['id']),
                    $request->body,
                ),
            ]);
        });
    }


    private static function sinceId(Request $request): ?int
    {
        if (!array_key_exists('since', $request->query)) {
            return null;
        }

        $value = $request->query['since'];
        if (!is_int($value) && !is_string($value)) {
            throw new ApiException(422, 'validation_failed', 'The since cursor must be a non-negative integer.');
        }
        $parsed = filter_var((string) $value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($parsed === false) {
            throw new ApiException(422, 'validation_failed', 'The since cursor must be a non-negative integer.');
        }
        return $parsed;
    }

    private static function eventCursor(Request $request): ?int
    {
        if (!array_key_exists('cursor', $request->query)) {
            return null;
        }

        $value = $request->query['cursor'];
        if (!is_int($value) && !is_string($value)) {
            throw new ApiException(422, 'validation_failed', 'The event cursor must be a non-negative integer.');
        }
        $parsed = filter_var((string) $value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($parsed === false) {
            throw new ApiException(422, 'validation_failed', 'The event cursor must be a non-negative integer.');
        }
        return $parsed;
    }
}
