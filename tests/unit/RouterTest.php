<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Uhf\Monocycle\Proto\Http\Server\Response;
use Uhf\Monocycle\Proto\Http\Server\Router;

class RouterTest extends TestCase
{
    private function createRouter(array $paths): Router
    {
        $router = new Router(__DIR__ . '/fixtures/public');
        foreach ($paths as $path) {
            $router->addRoute($path, ['GET'], function () use ($path) {
                return $path;
            });
        }

        return $router;
    }

    private function route(Router $router, string $uri, string $method = 'GET'): string
    {
        return $router->route(Request::create($uri, $method), function () {})->getContent();
    }

    private function body(Router $router, string $uri): string
    {
        $content = $this->route($router, $uri);

        return substr($content, strpos($content, "\r\n\r\n") + 4);
    }

    public function testDocumentationExamples(): void
    {
        $router = $this->createRouter([
            '/images/',
            '~ \.jpg$',
            '^~/images/static/',
            '= /images/logo.jpg',
        ]);

        $this->assertSame('= /images/logo.jpg', $this->body($router, '/images/logo.jpg'));
        $this->assertSame('^~/images/static/', $this->body($router, '/images/static/photo.jpg'));
        $this->assertSame('~ \.jpg$', $this->body($router, '/images/photo.jpg'));
        $this->assertSame('/images/', $this->body($router, '/images/photo.png'));
    }

    public function testExactMatchDoesNotMatchPrefix(): void
    {
        $router = $this->createRouter(['=/api']);

        $this->assertSame('=/api', $this->body($router, '/api'));
        $this->assertSame('=/api', $this->body($router, '/api?x=1'));
        $this->assertSame('Not Found', $this->body($router, '/api/users'));
    }

    public function testLongestPrefixWins(): void
    {
        $router = $this->createRouter(['/api', '/api/v2/', '/']);

        $this->assertSame('/api/v2/', $this->body($router, '/api/v2/users'));
        $this->assertSame('/api', $this->body($router, '/api/v1/users'));
        $this->assertSame('/', $this->body($router, '/other'));
    }

    public function testShorterNoRegexPrefixDoesNotBlockRegex(): void
    {
        $router = $this->createRouter(['^~/images/', '/images/static/', '~ \.jpg$']);

        $this->assertSame('~ \.jpg$', $this->body($router, '/images/static/a.jpg'));
        $this->assertSame('^~/images/', $this->body($router, '/images/a.jpg'));
    }

    public function testRegexOrderAndCaseSensitivity(): void
    {
        $router = $this->createRouter(['~ \.JPG$', '~* \.jpg$', '~ \.jpg$']);

        $this->assertSame('~ \.JPG$', $this->body($router, '/a.JPG'));
        $this->assertSame('~* \.jpg$', $this->body($router, '/a.jpg'));
        $this->assertSame('~* \.jpg$', $this->body($router, '/a.Jpg'));
    }

    public function testRegexCaptures(): void
    {
        $router = new Router();
        $router->addRoute('~ ^/users/(?<id>\d+)$', ['GET'], function (Request $request) {
            return $request->attributes->get('matches')['id'];
        });

        $this->assertSame('42', $this->body($router, '/users/42'));
    }

    public function testMethodIsRespected(): void
    {
        $router = $this->createRouter(['/api']);

        $this->assertSame('Not Found', substr($this->route($router, '/api', 'POST'), -9));
    }

    public function testFallsBackToFilesystem(): void
    {
        $router = $this->createRouter(['=/api']);

        $this->assertStringStartsWith('1234567890', $this->body($router, '/test.txt'));
    }

    private function fileResponse(array $headers = [], string $method = 'GET'): Response
    {
        $request = Request::create('/test.txt', $method);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return (new Router(__DIR__ . '/fixtures/public'))->route($request, function () {});
    }

    public function testFileHasValidators(): void
    {
        $file = __DIR__ . '/fixtures/public/test.txt';
        $response = $this->fileResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(sprintf('"%x-%x"', filemtime($file), filesize($file)), $response->getHeader('ETag'));
        $this->assertSame(gmdate('D, d M Y H:i:s', filemtime($file)) . ' GMT', $response->getHeader('Last-Modified'));
    }

    public function testIfNoneMatchReturnsNotModified(): void
    {
        $etag = $this->fileResponse()->getHeader('ETag');

        foreach ([$etag, "W/$etag", "\"other\", $etag", '*'] as $ifNoneMatch) {
            $response = $this->fileResponse(['If-None-Match' => $ifNoneMatch]);
            $this->assertSame(304, $response->getStatusCode(), $ifNoneMatch);
            $this->assertSame($etag, $response->getHeader('ETag'));
            $this->assertNull($response->getHeader('Content-Length'));
            $this->assertStringEndsWith("\r\n\r\n", $response->getContent());
        }
    }

    public function testIfNoneMatchMismatchWinsOverIfModifiedSince(): void
    {
        $response = $this->fileResponse([
            'If-None-Match' => '"other"',
            'If-Modified-Since' => gmdate('D, d M Y H:i:s') . ' GMT',
        ]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testIfModifiedSince(): void
    {
        $mtime = filemtime(__DIR__ . '/fixtures/public/test.txt');

        $notModified = $this->fileResponse(['If-Modified-Since' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT']);
        $this->assertSame(304, $notModified->getStatusCode());

        $modified = $this->fileResponse(['If-Modified-Since' => gmdate('D, d M Y H:i:s', $mtime - 1) . ' GMT']);
        $this->assertSame(200, $modified->getStatusCode());

        $invalid = $this->fileResponse(['If-Modified-Since' => 'not a date']);
        $this->assertSame(200, $invalid->getStatusCode());
    }

    public function testConditionalOnlyForGetAndHead(): void
    {
        $etag = $this->fileResponse()->getHeader('ETag');

        $this->assertSame(304, $this->fileResponse(['If-None-Match' => $etag], 'HEAD')->getStatusCode());
        $this->assertSame(200, $this->fileResponse(['If-None-Match' => $etag], 'POST')->getStatusCode());
    }
}
