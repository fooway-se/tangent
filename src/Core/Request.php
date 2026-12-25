<?php

declare(strict_types=1);

namespace Tangent\Core;

final class Request
{
    public const MAX_BODY_BYTES = 1_048_576;
    public readonly string $requestId;

    /**
     * @param array<array-key, mixed> $body
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $query
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $body,
        public readonly array $headers = [],
        public readonly array $cookies = [],
        public readonly string $remoteAddress = 'unknown',
        public readonly bool $validJson = true,
        public readonly array $query = [],
        public readonly string $rawBody = '',
        public readonly bool $bodyTooLarge = false,
    ) {
        $this->requestId = bin2hex(random_bytes(16));
    }

    /**
     * @param array<array-key, mixed> $body
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $query
     */
    public static function json(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        array $cookies = [],
        string $remoteAddress = 'unknown',
        array $query = [],
        ?string $rawBody = null,
    ): self {
        $encodedBody = json_encode($body);
        $rawBody ??= ($encodedBody === false ? '' : $encodedBody);
        if (!self::hasHeader($headers, 'Content-Type')) {
            $headers['Content-Type'] = 'application/json';
        }
        $uriPath = parse_url($path, PHP_URL_PATH);
        $uriQuery = parse_url($path, PHP_URL_QUERY);
        $uriParameters = [];
        if (is_string($uriQuery) && $uriQuery !== '') {
            parse_str($uriQuery, $uriParameters);
        }
        return new self(
            strtoupper($method),
            is_string($uriPath) && $uriPath !== '' ? $uriPath : '/',
            $body,
            $headers,
            $cookies,
            $remoteAddress,
            true,
            array_replace($uriParameters, $query),
            $rawBody,
            strlen($rawBody) > self::MAX_BODY_BYTES,
        );
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed> $cookies
     */
    public static function fromHttp(
        string $method,
        string $uri,
        array $query,
        array $headers,
        array $cookies,
        string $rawBody,
        string $remoteAddress,
    ): self {
        $body = [];
        $validJson = true;
        $bodyTooLarge = strlen($rawBody) > self::MAX_BODY_BYTES;
        if ($bodyTooLarge) {
            $validJson = false;
        } elseif ($rawBody !== '') {
            $contentType = self::headerValue($headers, 'Content-Type');
            $mediaType = strtolower(trim(explode(';', $contentType ?? '', 2)[0]));
            if ($mediaType !== 'application/json') {
                $validJson = false;
            } else {
                $decodedShape = json_decode($rawBody);
                $validJson = json_last_error() === JSON_ERROR_NONE && $decodedShape instanceof \stdClass;
                if ($validJson) {
                    $decodedBody = json_decode($rawBody, true);
                    $validJson = json_last_error() === JSON_ERROR_NONE && is_array($decodedBody);
                    if ($validJson) $body = $decodedBody;
                }
            }
        }

        $path = parse_url($uri, PHP_URL_PATH);
        return new self(
            strtoupper($method),
            is_string($path) && $path !== '' ? $path : '/',
            $body,
            $headers,
            $cookies,
            $remoteAddress,
            $validJson,
            $query,
            $rawBody,
            $bodyTooLarge,
        );
    }

    public function header(string $name): ?string
    {
        return self::headerValue($this->headers, $name);
    }

    public function matchesIfNoneMatch(string $etag): bool
    {
        $header = $this->header('If-None-Match');
        if ($header === null) return false;

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || preg_replace('/^W\\//', '', $candidate) === $etag) return true;
        }
        return false;
    }

    public function isSafeMethod(): bool
    {
        return in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /** @param array<array-key, mixed> $headers */
    private static function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $key => $_value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @param array<array-key, mixed> $headers */
    private static function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return is_string($value) ? $value : null;
            }
        }
        return null;
    }
}
