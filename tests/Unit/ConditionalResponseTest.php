<?php

declare(strict_types=1);

namespace Tangent\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tangent\Core\Request;
use Tangent\Core\Response;

final class ConditionalResponseTest extends TestCase
{
    public function testMatchingRevisionSkipsCollectionLoading(): void
    {
        $loads = 0;
        $request = Request::json('GET', '/api/v1/projects/12/issues', [], ['If-None-Match' => '"revision-a"']);
        $etag = '"revision-a"';
        $response = Response::conditionalJson(
            $etag,
            $request->matchesIfNoneMatch($etag),
            static function () use (&$loads): array {
                $loads++;
                return ['issues' => [['id' => 1]]];
            },
        );

        self::assertSame(304, $response->status);
        self::assertSame('"revision-a"', $response->headers['etag']);
        self::assertSame(0, $loads);
    }

    public function testChangedRevisionLoadsCollectionAndReturnsItWithTheRevision(): void
    {
        $loads = 0;
        $request = Request::json('GET', '/api/v1/projects/12/issues', [], ['If-None-Match' => '"revision-a"']);
        $etag = '"revision-b"';
        $response = Response::conditionalJson(
            $etag,
            $request->matchesIfNoneMatch($etag),
            static function () use (&$loads): array {
                $loads++;
                return ['issues' => [['id' => 2]]];
            },
        );

        self::assertSame(200, $response->status);
        self::assertSame([['id' => 2]], $response->body['issues']);
        self::assertSame('"revision-b"', $response->headers['etag']);
        self::assertSame(1, $loads);
    }
}
