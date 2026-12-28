<?php

declare(strict_types=1);

namespace Tangent\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tangent\Core\Response;

final class ResponseTest extends TestCase
{
    public function testJsonResponseMarksTimestampFieldsAsUtc(): void
    {
        $response = Response::json(200, [
            'created_at' => '2026-11-22 10:00:00',
            'nested' => [
                'approved_at' => '2026-11-22T12:00:00+02:00',
                'date' => '2026-11-22',
                'body' => '2026-11-22 10:00:00',
            ],
        ]);

        self::assertSame('2026-11-22T10:00:00Z', $response->body['created_at']);
        self::assertSame('2026-11-22T10:00:00Z', $response->body['nested']['approved_at']);
        self::assertSame('2026-11-22', $response->body['nested']['date']);
        self::assertSame('2026-11-22 10:00:00', $response->body['nested']['body']);
    }
}
