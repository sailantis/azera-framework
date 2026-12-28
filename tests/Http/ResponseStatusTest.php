<?php

declare(strict_types=1);

namespace Azera\Tests\Http;

require_once __DIR__ . '/../../vendor/autoload.php';

use Azera\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * `setStatus()`, including the optional body that goes with the status.
 *
 * The pair exists for a status that carries its own message (`404, 'Not Found'`).
 * The rules that must not drift: an omitted body leaves whatever was already
 * there alone, an empty string clears it, and a supplied body behaves exactly
 * like `setBody()` -- including dropping a file body.
 */
class ResponseStatusTest extends TestCase
{
    public function testStatusWithoutBodyLeavesTheBodyAlone(): void
    {
        $response = (new Response(200, [], '<p>page</p>'))->setStatus(203);

        $this->assertSame(203, $response->getStatus());
        $this->assertSame('<p>page</p>', $response->getBody(), 'a status-only override keeps the body middleware wrote');
    }

    public function testStatusWithBodySetsBoth(): void
    {
        $response = (new Response())->setStatus(404, 'Not Found');

        $this->assertSame(404, $response->getStatus());
        $this->assertSame('Not Found', $response->getBody());
    }

    public function testEmptyStringClearsTheBody(): void
    {
        $response = (new Response(200, [], '<p>page</p>'))->setStatus(204, '');

        $this->assertSame(204, $response->getStatus());
        $this->assertSame('', $response->getBody(), "'' is a body, null is an omitted argument");
    }

    public function testBodyArgumentDropsAFileBody(): void
    {
        $path = sys_get_temp_dir() . '/azera-status-body-' . uniqid() . '.txt';
        file_put_contents($path, 'hello');

        $response = (new Response())->setFileToSend($path);
        $this->assertSame($path, $response->getFile());

        $response->setStatus(410, 'Gone');

        $this->assertNull($response->getFile(), 'a supplied body is setBody(), so the file slot is dropped');
        $this->assertSame('Gone', $response->getBody());

        @unlink($path);
    }

    public function testStatusOnlyKeepsAFileBody(): void
    {
        $path = sys_get_temp_dir() . '/azera-status-file-' . uniqid() . '.txt';
        file_put_contents($path, 'hello');

        $response = (new Response())->setFileToSend($path)->setStatus(200);

        $this->assertSame($path, $response->getFile());
        $this->assertSame('hello', $response->getBody());

        @unlink($path);
    }

    public function testReturnsTheResponseForChaining(): void
    {
        $response = new Response();

        $this->assertSame($response, $response->setStatus(404, 'Not Found'));
    }
}
