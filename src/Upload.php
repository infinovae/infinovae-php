<?php

declare(strict_types=1);

namespace Infinovae;

use Infinovae\Exception\InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

/**
 * A file to send, with the name and type it is sent under:
 *
 *     $client->invoice->attachments->create($id, ['file' => Upload::fromPath('/scans/scan.pdf')]);
 *     $client->invoice->attachments->create($id, ['file' => Upload::fromString($bytes, 'scan.pdf', 'application/pdf')]);
 *
 * A file field also takes an `SplFileInfo`, an open stream (`fopen()`) or a
 * PSR-7 stream as they are. A plain string is sent as text, never read as a
 * path: wrap bytes in `Upload::fromString()`.
 */
final class Upload
{
    private const TYPES = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'csv' => 'text/csv',
        'txt' => 'text/plain', 'xml' => 'application/xml', 'json' => 'application/json', 'zip' => 'application/zip',
        'html' => 'text/html', 'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'eml' => 'message/rfc822', 'ics' => 'text/calendar', 'vcf' => 'text/vcard', 'p7s' => 'application/pkcs7-signature',
    ];

    /** @param string|resource|StreamInterface $source */
    private function __construct(
        private readonly string $kind,
        private readonly mixed $source,
        public readonly string $filename,
        public readonly string $contentType,
    ) {
    }

    /** A file on disk, read when the request is sent. */
    public static function fromPath(string $path, ?string $filename = null, ?string $contentType = null): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException("cannot read {$path}");
        }
        $filename ??= basename($path);
        return new self('path', $path, $filename, $contentType ?? self::typeOf($filename, $path));
    }

    /** Bytes held in a string. */
    public static function fromString(string $contents, string $filename = 'file', ?string $contentType = null): self
    {
        return new self('string', $contents, $filename, $contentType ?? self::typeOf($filename));
    }

    /**
     * An open stream (`fopen()`), read from where it stands when the request is sent.
     *
     * @param resource $resource
     */
    public static function fromResource(mixed $resource, ?string $filename = null, ?string $contentType = null): self
    {
        if (!is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new InvalidArgumentException('Upload::fromResource() takes an open stream');
        }
        $uri = stream_get_meta_data($resource)['uri'] ?? '';
        $filename ??= self::nameOfUri($uri);
        return new self('resource', $resource, $filename, $contentType ?? self::typeOf($filename));
    }

    /** A PSR-7 stream. */
    public static function fromStream(StreamInterface $stream, ?string $filename = null, ?string $contentType = null): self
    {
        $uri = $stream->getMetadata('uri');
        $filename ??= self::nameOfUri(is_string($uri) ? $uri : '');
        return new self('stream', $stream, $filename, $contentType ?? self::typeOf($filename));
    }

    /**
     * What a file field holds, as an upload.
     *
     * @internal
     */
    public static function of(mixed $value): ?self
    {
        return match (true) {
            $value instanceof self => $value,
            $value instanceof \SplFileInfo => self::fromPath($value->getPathname()),
            $value instanceof StreamInterface => self::fromStream($value),
            is_resource($value) && get_resource_type($value) === 'stream' => self::fromResource($value),
            default => null,
        };
    }

    /** The bytes to send. */
    public function contents(): string
    {
        switch ($this->kind) {
            case 'path':
                assert(is_string($this->source));
                $contents = @file_get_contents($this->source);
                if ($contents === false) {
                    throw new InvalidArgumentException("cannot read {$this->source}");
                }
                return $contents;
            case 'resource':
                assert(is_resource($this->source));
                $contents = stream_get_contents($this->source);
                if ($contents === false) {
                    throw new InvalidArgumentException("cannot read the stream of {$this->filename}");
                }
                return $contents;
            case 'stream':
                assert($this->source instanceof StreamInterface);
                return $this->source->getContents();
            default:
                assert(is_string($this->source));
                return $this->source;
        }
    }

    private static function nameOfUri(string $uri): string
    {
        if ($uri === '' || str_starts_with($uri, 'php://')) {
            return 'file';
        }
        $name = basename($uri);
        return $name === '' ? 'file' : $name;
    }

    private static function typeOf(string $filename, ?string $path = null): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (isset(self::TYPES[$extension])) {
            return self::TYPES[$extension];
        }
        if ($path !== null && function_exists('mime_content_type')) {
            $type = @mime_content_type($path);
            if (is_string($type) && $type !== '') {
                return $type;
            }
        }
        return 'application/octet-stream';
    }
}
