<?php

namespace Aixada\Http;

use RuntimeException;

/**
 * A minimal, dependency-free HTTP client built on cURL.
 *
 * Usage:
 *   $http = new Client();
 *
 *   $res = $http->get('https://api.example.com/users', headers: ['Accept' => 'application/json']);
 *   echo $res->status;
 *   $users = $res->json();
 *
 *   $res = $http->post('https://api.example.com/users',
 *       body: ['name' => 'Ada'],
 *       headers: ['Authorization' => 'Bearer xyz'],
 *   );
 *
 *   // PSR-7 style value object for the response:
 *   $res->body;           // raw string
 *   $res->headers;        // array<string, list<string>>
 */
final class Client
{
    public function __construct(
        private int $timeout = 30,
        private int $connectTimeout = 10,
        private int $maxRedirects = 5,
        private ?string $proxy = null,
        private bool $verifySsl = true,
    ) {
    }

    /* ---------------------------------------------------------------------
     * Verbs
     * ------------------------------------------------------------------- */

    public function get(string $url, array $headers = [], array $query = []): Response
    {
        if (!empty($query)) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        return $this->request('GET', $url, headers: $headers);
    }

    public function head(string $url, array $headers = []): Response
    {
        return $this->request('HEAD', $url, headers: $headers);
    }

    public function delete(string $url, array $headers = []): Response
    {
        return $this->request('DELETE', $url, headers: $headers);
    }

    public function post(string $url, mixed $body = null, array $headers = []): Response
    {
        return $this->request('POST', $url, $body, $headers);
    }

    public function put(string $url, mixed $body = null, array $headers = []): Response
    {
        return $this->request('PUT', $url, $body, $headers);
    }

    public function patch(string $url, mixed $body = null, array $headers = []): Response
    {
        return $this->request('PATCH', $url, $body, $headers);
    }

    /* ---------------------------------------------------------------------
     * Core request
     * ------------------------------------------------------------------- */

    /**
     * @param string                    $method  HTTP method.
     * @param string                    $url     Absolute URL.
     * @param mixed                     $body    array (form-encoded or JSON via $json flag), string, or resource.
     * @param array<string, string>     $headers Header name => value.
     * @param bool                      $json    When true and $body is an array, send JSON and set Content-Type.
     */
    public function request(
        string $method,
        string $url,
        mixed $body = null,
        array $headers = [],
        bool $json = false,
        ?int $timeout = null,
    ): Response {
        $ch = curl_init();

        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL.');
        }

        // Body
        $payload = null;

        if (is_array($body)) {
            if ($json) {
                $payload = json_encode($body, JSON_THROW_ON_ERROR);
                $headers['Content-Type'] ??= 'application/json';
            } else {
                $payload = http_build_query($body);
                $headers['Content-Type'] ??= 'application/x-www-form-urlencoded';
            }
        } elseif (is_string($body) || is_resource($body) || $body instanceof \Stringable) {
            $payload = $body;
        }

        // Headers
        $headerLines = [];

        foreach ($headers as $name => $value) {
            $headerLines[] = "$name: $value";
        }

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_TIMEOUT        => $timeout ?? $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_FOLLOWLOCATION => $this->maxRedirects > 0,
            CURLOPT_MAXREDIRS      => $this->maxRedirects,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_ENCODING       => '', // accept gzip/deflate transparently
        ]);

        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        if ($this->proxy !== null) {
            curl_setopt($ch, CURLOPT_PROXY, $this->proxy);
        }

        $raw   = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);

        if ($raw === false || $errno !== 0) {
            curl_close($ch);
            throw new Exception("cURL error $errno: $error", 0, null, $url);
        }

        $status     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $effective  = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        $raw = (string) $raw;

        return new Response(
            status: $status,
            headers: self::parse_headers(substr($raw, 0, $headerSize)),
            body: substr($raw, $headerSize),
            url: $effective !== '' ? $effective : $url,
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private static function parse_headers(string $raw): array
    {
        $headers = [];
        foreach (explode("\r\n", $raw) as $line) {
            if ($line === '' || str_starts_with($line, 'HTTP/')) {
                continue; // skip status lines (incl. those from redirects)
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name  = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            $headers[strtolower($name)][] = $value;
        }
        return $headers;
    }
}

/**
 * Immutable HTTP response value object.
 */
final class Response
{
    /** @param array<string, list<string>> $headers Lowercased header names. */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly string $url,
    ) {
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /**
     * @throws RuntimeException when the body is not valid JSON.
     */
    public function json(bool $assoc = true): mixed
    {
        $data = json_decode($this->body, $assoc);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Invalid JSON response: ' . json_last_error_msg());
        }

        return $data;
    }

    public function __toString(): string
    {
        return $this->body;
    }
}

/**
 * Transport-level failure (DNS, TLS, timeout, ...). HTTP error statuses are
 * NOT exceptions: check $response->ok().
 */
final class Exception extends RuntimeException
{
    public function __construct(
        string $message,
        int $code,
        ?\Throwable $previous,
        public readonly string $url,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
