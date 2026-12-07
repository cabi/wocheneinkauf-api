<?php

declare(strict_types=1);

namespace App\Photo;

use App\Http\CacheControlBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The response of GET /images/{name} (app/main.py get_image): Starlette's
 * FileResponse sends an image that caches must not keep. A Range header gets
 * a part of the file as 206, or the 400 and 416 that FileResponse answers
 * (starlette responses.py). FileResponse does not look at If-None-Match and
 * If-Modified-Since, so the file is sent again.
 *
 * The ETag is the hash of the bytes. Starlette hashes the modification time
 * and the size instead, and PHP cannot read the fractions of a second of the
 * modification time that Starlette's hash depends on.
 */
final readonly class ImageResponse
{
    private const MAX_RANGES = 100;
    private const IMAGE_TYPE = 'image/jpeg';
    private const TEXT_TYPE = 'text/plain; charset=utf-8';
    private const DIGITS = '/^[+-]?[0-9](?:_?[0-9])*$/D';

    /** The characters Python's str.strip() removes. */
    private const OUTER_SPACE = '/^[\p{Z}\s\x{1c}-\x{1f}\x{85}]+|[\p{Z}\s\x{1c}-\x{1f}\x{85}]+$/u';

    public function __construct(
        private string $bytes,
        private int $modifiedAt,
    ) {
    }

    public function for(Request $request): Response
    {
        $etag = '"'.\md5($this->bytes).'"';
        $headers = [
            'Content-Type' => self::IMAGE_TYPE,
            'Accept-Ranges' => 'bytes',
            'Last-Modified' => \gmdate('D, d M Y H:i:s', $this->modifiedAt).' GMT',
            'ETag' => $etag,
        ];
        $range = $request->headers->get('Range');
        $ifRange = $request->headers->get('If-Range');

        // A range is used only when If-Range names the file as it is now
        // (Starlette's _should_use_range).
        if ($range === null || ($ifRange !== null && $ifRange !== $etag && $ifRange !== $headers['Last-Modified'])) {
            return $this->respond(200, $this->bytes, $headers);
        }

        return $this->partial($range, $headers);
    }

    /**
     * The answer to a Range header.
     *
     * @param array<string, string> $headers the headers of the whole file
     */
    private function partial(string $range, array $headers): Response
    {
        $size = \strlen($this->bytes);
        [$status, $text, $ranges] = self::parse($range, $size);

        if ($status === 400) {
            return $this->respond(400, $text, ['Content-Type' => self::TEXT_TYPE]);
        }
        if ($status === 416) {
            return $this->respond(416, '', ['Content-Type' => self::TEXT_TYPE, 'Content-Range' => "bytes */$size"]);
        }

        if ($ranges === []) {
            return $this->respond(200, $this->bytes, $headers);
        }

        if (\count($ranges) === 1) {
            [$start, $end] = $ranges[0];
            $headers['Content-Range'] = self::contentRange($start, $end, $size);

            return $this->respond(206, \substr($this->bytes, $start, $end - $start), $headers);
        }

        return $this->multipart($headers, $ranges, $size);
    }

    /**
     * Parses a Range header the way FileResponse does (_parse_range_header).
     *
     * @return array{int, string, list<array{int, int}>} The status 200 with the
     *     ranges of [start, end) to send, none for the whole file; or the status
     *     400 or 416 of the error and its text
     */
    private static function parse(string $range, int $size): array
    {
        $equals = \strpos($range, '=');
        if ($equals === false) {
            return [400, 'Malformed range header.', []];
        }
        if (\strtolower(self::strip(\substr($range, 0, $equals))) !== 'bytes') {
            return [400, 'Only support bytes range', []];
        }

        $list = \substr($range, $equals + 1);
        // More ranges than allowed send the whole file.
        if (\substr_count($list, ',') + 1 > self::MAX_RANGES) {
            return [200, '', []];
        }

        $ranges = self::ranges($list, $size);
        if ($ranges === []) {
            return [400, 'Range header: range must be requested', []];
        }

        return self::checked($ranges, $size);
    }

    /**
     * @param list<array{int, int}> $ranges
     *
     * @return array{int, string, list<array{int, int}>} The status with the
     *     ranges of [start, end) to send, or the error
     */
    private static function checked(array $ranges, int $size): array
    {
        foreach ($ranges as [$start]) {
            if ($start < 0 || $start >= $size) {
                return [416, '', []];
            }
        }
        foreach ($ranges as [$start, $end]) {
            if ($start >= $end) {
                return [400, 'Range header: start must be less than end', []];
            }
        }

        return [200, '', \count($ranges) === 1 ? $ranges : self::merged($ranges)];
    }

    /**
     * The ranges of the comma separated list behind "bytes=", each as
     * [start, end). A part that is empty or not numeric is left out, as
     * Starlette leaves it out (_parse_ranges).
     *
     * @return list<array{int, int}>
     */
    private static function ranges(string $list, int $size): array
    {
        $ranges = [];
        foreach (\explode(',', $list) as $part) {
            $part = self::strip($part);
            $dash = \strpos($part, '-');
            if ($part === '' || $dash === false) {
                continue;
            }

            $range = self::range(self::strip(\substr($part, 0, $dash)), self::strip(\substr($part, $dash + 1)), $size);
            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    /**
     * One range part as [start, end), or null when it is not numeric. An empty
     * start asks for the last bytes of the file ("bytes=-N"), an empty end
     * goes to the end of the file ("bytes=N-").
     *
     * @return array{int, int}|null
     */
    private static function range(string $startText, string $endText, int $size): ?array
    {
        $end = self::number($endText);
        if ($startText === '') {
            return $end === null ? null : [\max($size - $end, 0), $size];
        }

        $start = self::number($startText);
        if ($start === null || ($endText !== '' && $end === null)) {
            return null;
        }

        return [$start, $endText !== '' && $end < $size ? $end + 1 : $size];
    }

    /**
     * Sorts the ranges and merges the ones that overlap or touch, as Starlette
     * does before it sends them.
     *
     * @param list<array{int, int}> $ranges
     *
     * @return list<array{int, int}>
     */
    private static function merged(array $ranges): array
    {
        \sort($ranges);
        $merged = [];
        $last = null;
        foreach ($ranges as [$start, $end]) {
            if ($last !== null && $start <= $last[1]) {
                \array_pop($merged);
                $end = \max($last[1], $end);
                $start = $last[0];
            }

            $last = [$start, $end];
            $merged[] = $last;
        }

        return $merged;
    }

    /**
     * @param array<string, string> $headers the headers of the whole file
     * @param list<array{int, int}> $ranges
     */
    private function multipart(array $headers, array $ranges, int $size): Response
    {
        $boundary = \bin2hex(\random_bytes(13));
        $body = '';
        foreach ($ranges as [$start, $end]) {
            $body .= "--$boundary\r\nContent-Type: ".self::IMAGE_TYPE."\r\nContent-Range: "
                .self::contentRange($start, $end, $size)."\r\n\r\n"
                .\substr($this->bytes, $start, $end - $start)."\r\n";
        }
        $body .= "--$boundary--";
        $headers['Content-Type'] = "multipart/byteranges; boundary=$boundary";

        return $this->respond(206, $body, $headers);
    }

    private static function contentRange(int $start, int $end, int $size): string
    {
        return "bytes $start-".($end - 1)."/$size";
    }

    /**
     * The number in a range part, or null when it is not one (Python's int()
     * raises ValueError there). Only ASCII digits are read: int() reads the
     * digits of other scripts as well.
     */
    private static function number(string $text): ?int
    {
        if (\preg_match(self::DIGITS, $text) !== 1) {
            return null;
        }

        return (int) \str_replace('_', '', $text);
    }

    /** Python's str.strip(). */
    private static function strip(string $text): string
    {
        return (string) \preg_replace(self::OUTER_SPACE, '', $text);
    }

    /**
     * @param array<string, string> $headers
     */
    private function respond(int $status, string $body, array $headers): Response
    {
        // uvicorn sends the length of every body; the web server in front of PHP sends none.
        $response = new Response($body, $status, $headers + ['Content-Length' => (string) \strlen($body)]);
        CacheControlBag::setCacheControl($response, 'no-store');
        // Starlette sends none; a browser must not sniff a content type for the bytes of a photo.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
