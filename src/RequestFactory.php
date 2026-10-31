<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\UploadedFile;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Spiral\Core\ContainerInterface;
use Volucer\Request as VolucerRequest;

/**
 * Translate one volucer request into a PSR-7 {@see ServerRequestInterface}.
 *
 * PSR-7 is the right target rather than a Spiral-specific type, because Spiral's dispatcher
 * takes a PSR-7 request and every Spiral middleware already reads one. That also makes this
 * class the only place the translation happens, which is where a bridge's bugs live.
 *
 * ## Three things PSR-7 expects that a worker does not have
 *
 * - **Parsed body.** A PSR-7 server request carries `parsedBody` separately from the raw body,
 *   and nothing parses it for you. PHP's SAPI fills `$_POST` for two media types; the same two
 *   are parsed here, and `multipart/form-data` is deliberately **not** — see the note on
 *   {@see RequestFactory::parsedBody}.
 * - **Uploaded files.** A worker receives an already-read body, so the multipart boundary is the
 *   only thing left to parse from. A half-parsed upload is worse than an empty one, so none is
 *   invented. A deployment that needs uploads uses the `upstream` backend.
 * - **Server parameters.** Spiral's session and CSRF middleware read `REMOTE_ADDR` and
 *   `HTTP_HOST` from the request's server params, so those are stated rather than left to a
 *   default that would make every client look like the same one.
 */
final class RequestFactory
{
    private readonly Psr17Factory $psr17;

    public function __construct(?Psr17Factory $psr17 = null)
    {
        $this->psr17 = $psr17 ?? new Psr17Factory();
    }

    public function create(VolucerRequest $request): ServerRequestInterface
    {
        [$host, $port] = self::splitHost($request->header('Host'), $request->https);

        $psr = $this->psr17->createServerRequest($request->method, $request->uri);

        $psr = $psr
            ->withProtocolVersion(self::protocolVersion($request->protocol))
            ->withBody($this->psr17->createStream($request->body));

        foreach ($request->headers as $name => $value) {
            $psr = $psr->withHeader((string) $name, (string) $value);
        }

        // `createServerRequest` derives `Host` from the URI, so a second `withHeader` would
        // produce `host, host`. An empty URI path gives no implicit one, but a caller passing an
        // absolute-form target would, so the header is only added when it is missing.
        if ($request->header('Host') !== null && !$psr->hasHeader('Host')) {
            $psr = $psr->withHeader('Host', $request->header('Host'));
        }

        $parsed = self::parsedBody($request);

        return $psr->withQueryParams(self::queryParams($request->uri))
            ->withCookieParams(self::cookies($request->header('Cookie') ?? ''))
            ->withParsedBody($parsed)
            ->withUploadedFiles(self::uploadedFiles($request))
            ->withAttribute('volucer.script_filename', $request->scriptFilename)
            // PSR-7 has no separate "server params" concept, so they travel as an attribute —
            // which is what `ServerRequestInterface::getServerParams()` is conventionally built
            // from. Spiral's session and CSRF middleware read `REMOTE_ADDR` and `HTTP_HOST` here.
            ->withAttribute('server_params', self::serverParams($request, $host, $port));
    }

    /**
     * The uploaded files, as PSR-7 `UploadedFileInterface` objects.
     *
     * Built from the SDK's `$_FILES` shape because that is what the parser produced, and because
     * a second parser here would be a second answer to the same question. `$_FILES` is
     * transposed — `name="a[b]"` gives `$_FILES['a']['name']['b']` — so the file *fields* are
     * reassembled from the `name` sub-tree, which is the same order `FileBag` uses on the
     * Symfony side.
     *
     * `Nyholm\Psr7\UploadedFile::moveTo()` already works here: it branches on
     * `PHP_SAPI === 'cli'` and uses `rename()` rather than `move_uploaded_file()`, which is
     * exactly the situation a worker is in. That is why this bridge needed no flag of its own,
     * unlike the two Symfony-based ones.
     *
     * @return array<string, mixed>
     */
    private static function uploadedFiles(VolucerRequest $request): array
    {
        $files = $request->files();
        if ($files === []) {
            return [];
        }

        $out = [];
        foreach ($files as $field => $entry) {
            if (!is_array($entry) || !isset($entry['name'], $entry['tmp_name'])) {
                continue;
            }
            $out[$field] = self::fromFilesEntry($entry['name'], $entry);
        }

        return $out;
    }

    /**
     * Rebuild one `$_FILES` group from its `name` sub-tree and the parallel leaf keys.
     *
     * @param mixed $names the `name` leaf (a string, or a nested array for `a[b]`/`a[]`)
     * @param array<string, mixed> $entry the whole `$_FILES` entry
     * @return mixed
     */
    private static function fromFilesEntry($names, array $entry)
    {
        if (is_array($names)) {
            $out = [];
            foreach ($names as $key => $child) {
                $nested = [];
                foreach (self::FILE_LEAVES as $leaf) {
                    $nested[$leaf] = $entry[$leaf][$key] ?? null;
                }
                $out[$key] = self::fromFilesEntry($child, $nested);
            }

            return $out;
        }

        $path = $entry['tmp_name'] ?? '';
        $error = $entry['error'] ?? UPLOAD_ERR_NO_FILE;
        $size = $entry['size'] ?? null;

        // Nyholm's order is `($streamOrFile, $size, $errorStatus, $clientFilename,
        // $clientMediaType)` — **not** Symfony's `($path, $name, $type, $error)`. Getting these
        // the wrong way round is silent: `$size` would receive a filename and throw, or worse, a
        // correct-looking int would land in `$errorStatus`.
        return new UploadedFile(
            is_string($path) ? $path : '',
            is_int($size) ? $size : 0,
            is_int($error) ? $error : UPLOAD_ERR_NO_FILE,
            is_string($names) ? $names : '',
            is_string($entry['type'] ?? null) && $entry['type'] !== '' ? $entry['type'] : null,
        );
    }

    /** The leaf keys of a `$_FILES` entry, in the order PHP emits them. */
    private const FILE_LEAVES = ['name', 'full_path', 'type', 'tmp_name', 'error', 'size'];

    /**
     * The CGI-shaped server parameters a PSR-7 request cannot carry natively.
     *
     * @return array<string, string>
     */
    public static function serverParams(
        VolucerRequest $request,
        ?string $host = null,
        ?string $port = null,
    ): array {
        if ($host === null || $port === null) {
            [$host, $port] = self::splitHost($request->header('Host'), $request->https);
        }

        return [
            'REQUEST_METHOD' => $request->method,
            'REQUEST_URI' => $request->uri,
            'QUERY_STRING' => self::queryString($request->uri),
            'SERVER_PROTOCOL' => $request->protocol,
            'SERVER_NAME' => $host,
            'SERVER_PORT' => $port,
            'HTTP_HOST' => $request->header('Host') ?? $host,
            'REMOTE_ADDR' => $request->remoteAddr,
            'SCRIPT_NAME' => '',
            'SCRIPT_FILENAME' => $request->scriptFilename,
            'HTTPS' => $request->https ? 'on' : 'off',
        ];
    }

    /**
     * The parsed body, for the media types a PHP SAPI would populate `$_POST` from.
     *
     * Both of the two a SAPI parses are handled, but by different routes: a urlencoded body is
     * parsed here, while `multipart/form-data` is taken from the SDK's already-parsed `post`
     * array. Re-parsing the raw body for multipart would write every upload a second time, since
     * the SDK streamed each file part to disk as it arrived.
     *
     * @return array<string, mixed>|null null is PSR-7's "no parsed body"
     */
    public static function parsedBody(VolucerRequest $request): ?array
    {
        $contentType = strtolower(trim(explode(';', $request->contentType() ?? '')[0]));

        if ($contentType === 'multipart/form-data') {
            $post = $request->post();

            // `null`, not `[]`, because PSR-7 distinguishes "no parsed body" from "an empty one".
            // A multipart form with no text fields is the former as far as a PSR-7 application is
            // concerned, and the files arrive through `getUploadedFiles()`.
            return $post === [] ? null : $post;
        }

        if ($request->body === '') {
            return null;
        }

        if ($contentType !== 'application/x-www-form-urlencoded') {
            return null;
        }

        $parsed = [];
        // `parse_str` is what a SAPI uses, including its legacy key mangling, so a worker
        // behaves like the deployment the application was tested on rather than tidier than it.
        parse_str($request->body, $parsed);

        return $parsed;
    }

    /**
     * @return array<string, string>
     */
    public static function cookies(string $header): array
    {
        $cookies = [];

        foreach (explode(';', $header) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }

            $at = strpos($pair, '=');
            if ($at === false) {
                continue;
            }

            $name = urldecode(substr($pair, 0, $at));
            if ($name === '') {
                continue;
            }

            $cookies[$name] = urldecode(substr($pair, $at + 1));
        }

        return $cookies;
    }

    /**
     * @return array<string, string>
     */
    public static function queryParams(string $uri): array
    {
        $query = self::queryString($uri);
        if ($query === '') {
            return [];
        }

        $params = [];
        parse_str($query, $params);

        return $params;
    }

    public static function queryString(string $uri): string
    {
        $at = strpos($uri, '?');

        return $at === false ? '' : substr($uri, $at + 1);
    }

    /**
     * `HTTP/1.1` → `1.1`, which is the only form PSR-7 accepts.
     */
    public static function protocolVersion(string $protocol): string
    {
        $at = strpos($protocol, '/');

        return $at === false ? $protocol : substr($protocol, $at + 1);
    }

    /**
     * Split a `Host` header into a name and a port, handling a bracketed IPv6 literal.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitHost(?string $host, bool $https): array
    {
        $default = $https ? '443' : '80';

        if ($host === null || trim($host) === '') {
            return ['localhost', $default];
        }

        $host = trim($host);

        if (str_starts_with($host, '[')) {
            $closing = strpos($host, ']');
            if ($closing !== false) {
                $name = substr($host, 0, $closing + 1);
                $rest = substr($host, $closing + 1);

                return str_starts_with($rest, ':') && strlen($rest) > 1
                    ? [$name, substr($rest, 1)]
                    : [$name, $default];
            }

            return [$host, $default];
        }

        if (str_contains($host, ':')) {
            $at = strrpos($host, ':');
            $name = substr($host, 0, $at);
            $port = substr($host, $at + 1);
            if ($name !== '' && $port !== '') {
                return [$name, $port];
            }
        }

        return [$host, $default];
    }
}
