<?php

declare(strict_types=1);

namespace App\Serializer;

use InvalidArgumentException;
use stdClass;

/**
 * The exact output of Python's json.dumps(value, sort_keys=True).
 *
 * Transfer receipts store this string, and a retried transfer must produce
 * the same string on any server. PHP's json_encode() has other separators.
 *
 * Supported values: ints, strings, bools, null, lists and dicts, the shapes a
 * receipt holds. A PHP array that is a list encodes as a JSON array, any other
 * array as an object with its keys sorted as strings by code point. PHP cannot
 * tell an empty list from an empty dict: an empty array encodes as [], an empty
 * stdClass as {}.
 */
final readonly class PythonJson
{
    private const ITEM_SEPARATOR = ', ';
    private const KEY_SEPARATOR = ': ';

    public function encode(mixed $value): string
    {
        return match (true) {
            $value instanceof stdClass => $this->encodeObject((array) $value),
            is_array($value) => array_is_list($value) ? $this->encodeList($value) : $this->encodeObject($value),
            is_string($value) => $this->encodeString($value),
            is_int($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            default => throw new InvalidArgumentException(sprintf('PythonJson cannot encode a %s.', get_debug_type($value))),
        };
    }

    /** @param list<mixed> $list */
    private function encodeList(array $list): string
    {
        return '['.implode(self::ITEM_SEPARATOR, array_map($this->encode(...), $list)).']';
    }

    /** @param array<mixed> $object */
    private function encodeObject(array $object): string
    {
        uksort($object, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));

        $members = [];
        foreach ($object as $key => $value) {
            $members[] = $this->encodeString((string) $key).self::KEY_SEPARATOR.$this->encode($value);
        }

        return '{'.implode(self::ITEM_SEPARATOR, $members).'}';
    }

    /**
     * json_encode() escapes exactly like Python's ensure_ascii (lowercase
     * \uXXXX, surrogate pairs), except that it leaves DEL alone.
     */
    private function encodeString(string $string): string
    {
        return str_replace("\x7f", '\\u007f', json_encode($string, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
