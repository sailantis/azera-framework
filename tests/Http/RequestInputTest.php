<?php

declare(strict_types=1);

namespace Azera\Tests\Http;

require_once __DIR__ . '/../../vendor/autoload.php';

use Azera\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * `Request` input bags and the setters that rewrite them.
 *
 * `input()` is a merged view of GET and POST that is built on first read and
 * dropped when either bag changes, so a value injected with `setQuery()` or
 * `setPost()` is visible to `input()` without touching the other bag.
 */
final class RequestInputTest extends TestCase
{
    public function testInputMergesGetAndPostWithPostWinning(): void
    {
        $request = new Request(server: [], get: ['a' => 'get', 'b' => 'get'], post: ['b' => 'post', 'c' => 'post']);

        $this->assertSame(
            ['a' => 'get', 'b' => 'post', 'c' => 'post'],
            $request->input()
        );
        $this->assertSame('post', $request->input('b'));
    }

    public function testSetQueryWritesOnlyTheQueryBagAndInvalidatesInput(): void
    {
        $request = new Request(server: [], get: ['a' => 'get'], post: ['b' => 'post']);
        $this->assertSame(['a' => 'get', 'b' => 'post'], $request->input());

        $this->assertSame($request, $request->setQuery('c', 'added'));
        $this->assertSame($request, $request->setQuery('b', 'shadowed'));

        $this->assertSame('added', $request->query('c'));
        $this->assertSame('shadowed', $request->query('b'));
        $this->assertNull($request->post('c'));
        $this->assertSame('post', $request->post('b'), 'setQuery() leaves the POST bag alone');
        $this->assertSame('added', $request->input('c'), 'input() reflects the new query value');
        $this->assertSame('post', $request->input('b'), 'POST still wins in the merged view');
    }

    public function testSetPostWritesOnlyThePostBagAndInvalidatesInput(): void
    {
        $request = new Request(server: [], get: ['a' => 'get'], post: ['b' => 'post']);
        $this->assertSame(['a' => 'get', 'b' => 'post'], $request->input());

        $this->assertSame($request, $request->setPost('a', 'override'));

        $this->assertSame('override', $request->post('a'));
        $this->assertSame('get', $request->query('a'), 'setPost() leaves the GET bag alone');
        $this->assertSame('override', $request->input('a'), 'input() reflects the new POST value');
    }

    public function testNullValuesReadAsAbsent(): void
    {
        $request = new Request(server: [], get: ['a' => null], post: ['b' => null]);

        $this->assertSame('fallback', $request->input('a', 'fallback'));
        $this->assertSame('fallback', $request->query('a', 'fallback'));
        $this->assertSame('fallback', $request->post('b', 'fallback'));
        $this->assertFalse($request->hasInput('a'));
        $this->assertFalse($request->hasQuery('a'));
        $this->assertFalse($request->hasPost('b'));
    }

    public function testSetCookieAndServerExposeValuesAndHasChecks(): void
    {
        $request = new Request(server: ['HTTP_HOST' => 'example.com'], get: [], post: [], cookies: ['theme' => 'light']);

        $this->assertSame($request, $request->setCookie('theme', 'dark'));
        $this->assertSame($request, $request->setServer('REMOTE_ADDR', '127.0.0.1'));

        $this->assertSame('dark', $request->cookie('theme'));
        $this->assertSame('127.0.0.1', $request->server('REMOTE_ADDR'));
        $this->assertTrue($request->hasCookie('theme'));
        $this->assertTrue($request->hasServer('REMOTE_ADDR'));
        $this->assertFalse($request->hasCookie('missing'));
        $this->assertFalse($request->hasServer('MISSING'));
    }
}
