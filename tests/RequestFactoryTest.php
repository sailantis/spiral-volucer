<?php

declare(strict_types=1);

namespace Sailantis\SpiralVolucer\Tests;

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
}
