<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Sailantis\SpiralVolucer\RequestFactory;
use Sailantis\SpiralVolucer\WorkerRunner;
use Volucer\Request as VolucerRequest;

/**
 * What the bridge builds for PSR-7, and the three fields a worker cannot copy.
 */
final class RequestFactoryTest extends TestCase
{
    private RequestFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new RequestFactory();
    }

    private static function request(array $overrides = []): VolucerRequest
    {
        return new VolucerRequest(
            method: $overrides['method'] ?? 'GET',
            uri: $overrides['uri'] ?? '/',
            protocol: $overrides['protocol'] ?? 'HTTP/1.1',
            headers: $overrides['headers'] ?? [],
            remoteAddr: $overrides['remoteAddr'] ?? '127.0.0.1',
            scriptFilename: $overrides['scriptFilename'] ?? '/srv/app/public/index.php',
            https: $overrides['https'] ?? false,
            body: $overrides['body'] ?? '',
            post: $overrides['post'] ?? [],
            files: $overrides['files'] ?? [],
        );
    }

    public function test_the_request_line_and_headers(): void
    {
        $psr = $this->factory->create(self::request([
            'method' => 'POST',
            'uri' => '/submit?page=2',
            'headers' => [
                'Host' => 'example.test:8443',
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
            ],
            'body' => 'a=1&b=2',
        ]));

        self::assertSame('POST', $psr->getMethod());
        self::assertSame('/submit', $psr->getUri()->getPath());
        self::assertSame('page=2', $psr->getUri()->getQuery());
        self::assertSame('1.1', $psr->getProtocolVersion());
        self::assertSame('application/json', $psr->getHeaderLine('Accept'));
        self::assertSame('example.test:8443', $psr->getHeaderLine('Host'));
    }

    public function test_the_protocol_version_is_the_psr7_form(): void
    {
        self::assertSame('1.1', RequestFactory::protocolVersion('HTTP/1.1'));
        self::assertSame('2', RequestFactory::protocolVersion('HTTP/2'));
        self::assertSame('1.0', RequestFactory::protocolVersion('HTTP/1.0'));
    }

    public function test_a_url_encoded_body_becomes_the_parsed_body(): void
    {
        $psr = $this->factory->create(self::request([
            'method' => 'POST',
            'uri' => '/submit',
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => 'a=1&b=two&list%5B%5D=x',
        ]));

        self::assertSame(
            ['a' => '1', 'b' => 'two', 'list' => ['x']],
            $psr->getParsedBody(),
        );
    }

    public function test_a_json_body_is_not_a_parsed_body(): void
    {
        // PSR-7's `parsedBody` is what a SAPI's `$_POST` would hold, and PHP does not populate it
        // for JSON. An application reads `getBody()`, which still carries the bytes.
        $psr = $this->factory->create(self::request([
            'method' => 'POST',
            'uri' => '/api',
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"a":1}',
        ]));

        self::assertNull($psr->getParsedBody());
        self::assertSame('{"a":1}', (string) $psr->getBody());
    }

    public function test_a_multipart_body_is_deliberately_not_parsed(): void
    {
        $psr = $this->factory->create(self::request([
            'method' => 'POST',
            'uri' => '/upload',
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=x'],
            'body' => "--x\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--x--\r\n",
        ]));

        self::assertNull($psr->getParsedBody());
        self::assertSame([], $psr->getUploadedFiles(), 'no files are invented from a body nobody parsed');
    }

    public function test_query_and_cookies_reach_the_request(): void
    {
        $psr = $this->factory->create(self::request([
            'uri' => '/items?page=2&sort=name',
            'headers' => ['Cookie' => 'PHPSESSID=abc123; theme=dark'],
        ]));

        self::assertSame(['page' => '2', 'sort' => 'name'], $psr->getQueryParams());
        self::assertSame('abc123', $psr->getCookieParams()['PHPSESSID']);
        self::assertSame('dark', $psr->getCookieParams()['theme']);
    }

    public function test_server_params_carry_what_psr7_cannot(): void
    {
        $psr = $this->factory->create(self::request([
            'uri' => '/',
            'headers' => ['Host' => 'example.test'],
            'https' => true,
            'remoteAddr' => '10.0.0.5',
        ]));

        $params = $psr->getAttribute('server_params');
        self::assertSame('example.test', $params['SERVER_NAME']);
        self::assertSame('443', $params['SERVER_PORT'], "the scheme's default");
        self::assertSame('10.0.0.5', $params['REMOTE_ADDR']);
        self::assertSame('on', $params['HTTPS']);
    }

    public function test_an_ipv6_host_header_keeps_its_brackets(): void
    {
        self::assertSame(['[::1]', '8080'], RequestFactory::splitHost('[::1]:8080', false));
        self::assertSame(['[::1]', '80'], RequestFactory::splitHost('[::1]', false));
        self::assertSame(['localhost', '80'], RequestFactory::splitHost(null, false));
    }

    /**
     * A multipart upload reaches `getUploadedFiles()` and `getParsedBody()`, and can be moved.
     *
     * This bridge needed no test-flag of its own, unlike the two Symfony-based ones:
     * `Nyholm\Psr7\UploadedFile::moveTo()` branches on `PHP_SAPI === 'cli'` and uses `rename()`
     * instead of `move_uploaded_file()`, which is precisely the situation a worker is in. The
     * test asserts that rather than assuming it, because a Nyholm upgrade could change it.
     */
    public function test_a_multipart_upload_reaches_the_psr7_request_and_can_be_moved(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'spup');
        self::assertIsString($path);
        file_put_contents($path, 'FILEBYTES');

        $request = self::request([
            'method' => 'POST',
            'uri' => '/upload',
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=X'],
            'body' => "--X\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nA title\r\n"
                . "--X\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.txt\"\r\n"
                . "Content-Type: text/plain\r\n\r\nFILEBYTES\r\n--X--\r\n",
            'post' => ['title' => 'A title'],
            'files' => ['doc' => [
                'name' => 'a.txt',
                'full_path' => 'a.txt',
                'type' => 'text/plain',
                'tmp_name' => $path,
                'error' => UPLOAD_ERR_OK,
                'size' => 9,
            ]],
        ]);

        $psr = (new RequestFactory(new Psr17Factory()))->create($request);

        self::assertSame(['title' => 'A title'], $psr->getParsedBody(), 'the text field reaches the parsed body');

        $uploaded = $psr->getUploadedFiles();
        self::assertArrayHasKey('doc', $uploaded);
        self::assertSame('a.txt', $uploaded['doc']->getClientFilename());
        self::assertSame(9, $uploaded['doc']->getSize());
        self::assertSame(UPLOAD_ERR_OK, $uploaded['doc']->getError());

        $destination = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'spup-moved-' . bin2hex(random_bytes(6));
        $uploaded['doc']->moveTo($destination);
        self::assertSame('FILEBYTES', file_get_contents($destination), 'moveTo() stores the client bytes');

        @unlink($destination);
        @unlink($path);
    }

    /**
     * A bracketed upload field keeps `$_FILES`' transposed nesting in the PSR-7 tree.
     */
    public function test_a_bracketed_upload_field_is_nested_like_php(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'spup');
        self::assertIsString($path);
        file_put_contents($path, 'BYE');

        $request = self::request([
            'method' => 'POST',
            'uri' => '/upload',
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=X'],
            'body' => '',
            'post' => [],
            'files' => ['a' => [
                'name' => ['b' => 'y.txt'],
                'full_path' => ['b' => 'y.txt'],
                'type' => ['b' => 'text/plain'],
                'tmp_name' => ['b' => $path],
                'error' => ['b' => UPLOAD_ERR_OK],
                'size' => ['b' => 3],
            ]],
        ]);

        $uploaded = (new RequestFactory(new Psr17Factory()))->create($request)->getUploadedFiles();

        self::assertArrayHasKey('a', $uploaded);
        self::assertIsArray($uploaded['a']);
        self::assertArrayHasKey('b', $uploaded['a']);
        self::assertSame('y.txt', $uploaded['a']['b']->getClientFilename());

        @unlink($path);
    }
}
