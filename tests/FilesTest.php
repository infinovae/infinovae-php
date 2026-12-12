<?php

declare(strict_types=1);

namespace Infinovae\Tests;

use Infinovae\File;
use Infinovae\Multipart;
use Infinovae\Upload;

final class FilesTest extends \PHPUnit\Framework\TestCase
{
    public function testReadsContentDisposition(): void
    {
        self::assertSame('FA2612-0001.pdf', File::filenameOf('attachment; filename="FA2612-0001.pdf"'));
        self::assertSame('export.csv', File::filenameOf('attachment; filename=export.csv'));
        self::assertSame('été.pdf', File::filenameOf("attachment; filename=\"x.pdf\"; filename*=UTF-8''%C3%A9t%C3%A9.pdf"));
        self::assertSame('été.pdf', File::filenameOf("attachment; filename*=ISO-8859-1''%E9t%E9.pdf"));
        self::assertSame('a "b".pdf', File::filenameOf('attachment; filename="a \"b\".pdf"'));
        self::assertNull(File::filenameOf('inline'));
        self::assertNull(File::filenameOf(null));
    }

    public function testPutsFilesAsFilesAndTheRestAsText(): void
    {
        $form = new Multipart([
            'file' => Upload::fromString('abc', 'a.txt'),
            'description' => 'Scan',
            'tags' => ['a', 'b'],
            'meta' => ['x' => 1],
            'count' => 2,
            'public' => false,
            'skipped' => null,
        ]);
        $body = $form->body();
        $boundary = $form->boundary;
        $part = fn (string $name, string $value) => "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        self::assertStringContainsString("--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nabc\r\n", $body);
        self::assertStringContainsString($part('description', 'Scan'), $body);
        self::assertStringContainsString($part('tags', 'a') . $part('tags', 'b'), $body);
        self::assertStringContainsString($part('meta', '{"x":1}'), $body);
        self::assertStringContainsString($part('count', '2'), $body);
        self::assertStringContainsString($part('public', 'false'), $body);
        self::assertStringNotContainsString('skipped', $body);
        self::assertStringEndsWith("--{$boundary}--\r\n", $body);
        self::assertSame("multipart/form-data; boundary={$boundary}", $form->contentType());
    }

    public function testQuotesNamesAsBrowsersDo(): void
    {
        $body = (new Multipart(['file' => Upload::fromString('x', "a\"b\r\n.pdf")]))->body();
        self::assertStringContainsString('filename="a%22b%0D%0A.pdf"', $body);
    }

    public function testNeverReadsAPlainStringAsAPath(): void
    {
        $body = (new Multipart(['file' => '/etc/passwd']))->body();
        self::assertStringContainsString("name=\"file\"\r\n\r\n/etc/passwd\r\n", $body);
        self::assertStringNotContainsString('root:', $body);
    }

    public function testRefusesAFileItCannotRead(): void
    {
        $this->expectException(\Infinovae\Exception\InvalidArgumentException::class);
        Upload::fromPath('/no/such/file.pdf');
    }
}
