<?php

declare(strict_types=1);

namespace Infinovae;

/**
 * An upload's fields as a `multipart/form-data` body: files as files, the
 * rest as text (`true`/`false`, numbers as written, arrays repeated, objects
 * as JSON).
 *
 * @internal
 */
final class Multipart
{
    public readonly string $boundary;

    /** @param array<string, mixed> $fields */
    public function __construct(private readonly array $fields)
    {
        $this->boundary = 'infinovae-' . bin2hex(random_bytes(12));
    }

    public function contentType(): string
    {
        return "multipart/form-data; boundary={$this->boundary}";
    }

    /** The body, built once: sent again as it is on a retry. */
    public function body(): string
    {
        $body = '';
        foreach ($this->fields as $name => $value) {
            $body .= $this->part((string) $name, $value);
        }
        return $body . "--{$this->boundary}--\r\n";
    }

    private function part(string $name, mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $upload = Upload::of($value);
        if ($upload) {
            return "--{$this->boundary}\r\n"
                . 'Content-Disposition: form-data; name="' . self::quote($name) . '"; filename="' . self::quote($upload->filename) . "\"\r\n"
                . "Content-Type: {$upload->contentType}\r\n\r\n"
                . $upload->contents() . "\r\n";
        }
        if (is_array($value) && array_is_list($value)) {
            $parts = '';
            foreach ($value as $one) {
                $parts .= $this->part($name, $one);
            }
            return $parts;
        }
        $text = match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            $value instanceof \DateTimeInterface => Client::isoDate($value),
            $value instanceof \Stringable && !$value instanceof \JsonSerializable => (string) $value,
            default => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
        return "--{$this->boundary}\r\n"
            . 'Content-Disposition: form-data; name="' . self::quote($name) . "\"\r\n\r\n"
            . $text . "\r\n";
    }

    /** A name in a header's quotes, as browsers write it. */
    private static function quote(string $name): string
    {
        return str_replace(["\r", "\n", '"'], ['%0D', '%0A', '%22'], $name);
    }
}
