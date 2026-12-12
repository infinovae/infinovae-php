<?php

declare(strict_types=1);

namespace Infinovae;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * A file Infinovae answered: a PDF, a CSV export, an attachment.
 *
 *     $pdf = $client->invoice->pdf->get($id);
 *     $pdf->saveTo('/tmp/' . basename($pdf->filename ?? 'invoice.pdf'));
 */
final class File
{
    /** The name the server gave it (`Content-Disposition`), if any. Not a path: `basename()` it before writing. */
    public readonly ?string $filename;
    /** Its media type, as `application/pdf`. */
    public readonly string $contentType;
    /** Its size in bytes, when the server said it. */
    public readonly ?int $size;

    /** @internal Made by the client. */
    public function __construct(
        /** The underlying answer, headers included. */
        public readonly ResponseInterface $response,
    ) {
        $this->filename = self::filenameOf($response->getHeaderLine('content-disposition'));
        $type = $response->getHeaderLine('content-type');
        $this->contentType = $type === '' ? 'application/octet-stream' : $type;
        $length = $response->getHeaderLine('content-length');
        $this->size = preg_match('/^\d+$/', $length) ? (int) $length : null;
    }

    /** The body as a stream, to copy it somewhere without holding it in memory. */
    public function stream(): StreamInterface
    {
        $body = $this->response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        return $body;
    }

    /** The whole body, as a string of bytes. */
    public function contents(): string
    {
        return $this->stream()->getContents();
    }

    /**
     * Writes the body to a file, chunk by chunk; answers the bytes written.
     *
     * @throws Exception\InvalidArgumentException when the file cannot be written
     */
    public function saveTo(string $path): int
    {
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new Exception\InvalidArgumentException("cannot write {$path}");
        }
        $stream = $this->stream();
        $written = 0;
        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                if (fwrite($handle, $chunk) !== strlen($chunk)) {
                    throw new Exception\InvalidArgumentException("cannot write {$path}");
                }
                $written += strlen($chunk);
            }
        } finally {
            fclose($handle);
        }
        return $written;
    }

    /**
     * The file name a `Content-Disposition` header gives: `filename*`
     * (RFC 5987, UTF-8) first, then `filename`.
     */
    public static function filenameOf(?string $header): ?string
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (preg_match("/filename\\*\\s*=\\s*([^']*)'[^']*'([^;]+)/i", $header, $match)) {
            $decoded = rawurldecode(trim(trim($match[2]), '"'));
            if (strtolower(trim($match[1])) === 'iso-8859-1' && function_exists('mb_convert_encoding')) {
                $decoded = (string) mb_convert_encoding($decoded, 'UTF-8', 'ISO-8859-1');
            }
            if (preg_match('//u', $decoded)) {
                return $decoded;
            }
            // Badly encoded: fall back on the plain name.
        }
        if (preg_match('/filename\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/i', $header, $match)) {
            return (string) preg_replace('/\\\\(.)/', '$1', $match[1]);
        }
        if (preg_match('/filename\s*=\s*([^;\s]+)/i', $header, $match)) {
            return $match[1];
        }
        return null;
    }
}
