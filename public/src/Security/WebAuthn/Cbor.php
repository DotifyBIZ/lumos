<?php

declare(strict_types=1);

namespace Dotify\Lumos\Security\WebAuthn;

/**
 * A strict CBOR decoder for what WebAuthn sends: unsigned and negative integers, byte and text strings, arrays, maps,
 * false, true and null. Indefinite lengths, tags, floats, duplicate keys, deep nesting and oversized containers are refused.
 */
final class Cbor
{
    private const MAX_DEPTH = 16;
    private const MAX_ITEMS = 1024;

    /** Decodes exactly one item; trailing bytes are an error. */
    public static function decode(string $bytes): mixed
    {
        $offset = 0;
        $value = self::decodeFirst($bytes, $offset);
        if ($offset !== strlen($bytes)) {
            throw new WebAuthnException('CBOR has trailing bytes');
        }

        return $value;
    }

    /** Decodes the item at $offset and moves $offset past it. */
    public static function decodeFirst(string $bytes, int &$offset): mixed
    {
        return self::item($bytes, $offset, 0);
    }

    private static function item(string $bytes, int &$offset, int $depth): mixed
    {
        if ($offset >= strlen($bytes)) {
            throw new WebAuthnException('CBOR is truncated');
        }
        $initial = ord($bytes[$offset++]);
        $major = $initial >> 5;
        $info = $initial & 0x1f;

        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22 => null,
                default => throw new WebAuthnException('CBOR simple value or float not supported'),
            };
        }
        if ($major === 6) {
            throw new WebAuthnException('CBOR tags not supported');
        }
        $arg = self::argument($bytes, $offset, $info);

        switch ($major) {
            case 0:
                return $arg;
            case 1:
                return -1 - $arg;
            case 2:
            case 3:
                if ($arg > strlen($bytes) - $offset) {
                    throw new WebAuthnException('CBOR string longer than input');
                }
                $string = substr($bytes, $offset, $arg);
                $offset += $arg;
                if ($major === 3 && preg_match('//u', $string) !== 1) {
                    throw new WebAuthnException('CBOR text is not UTF-8');
                }

                return $string;
        }

        if ($depth >= self::MAX_DEPTH) {
            throw new WebAuthnException('CBOR nested too deeply');
        }
        // Every item takes at least one byte, so a count beyond the remaining input is a lie.
        if ($arg > self::MAX_ITEMS || $arg > strlen($bytes) - $offset) {
            throw new WebAuthnException('CBOR container too large');
        }
        $result = [];
        for ($i = 0; $i < $arg; $i++) {
            if ($major === 4) {
                $result[] = self::item($bytes, $offset, $depth + 1);
                continue;
            }
            $key = self::item($bytes, $offset, $depth + 1);
            if (!is_int($key) && !is_string($key)) {
                throw new WebAuthnException('CBOR map key must be an integer or text');
            }
            if (array_key_exists($key, $result)) {
                throw new WebAuthnException('CBOR map has a duplicate key');
            }
            $result[$key] = self::item($bytes, $offset, $depth + 1);
        }

        return $result;
    }

    private static function argument(string $bytes, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $size = match ($info) {
            24 => 1,
            25 => 2,
            26 => 4,
            27 => 8,
            default => throw new WebAuthnException('CBOR indefinite or reserved length not supported'),
        };
        if ($size > strlen($bytes) - $offset) {
            throw new WebAuthnException('CBOR is truncated');
        }
        $raw = substr($bytes, $offset, $size);
        $offset += $size;
        $value = match ($size) {
            1 => ord($raw),
            2 => unpack('n', $raw)[1] ?? 0,
            4 => unpack('N', $raw)[1] ?? 0,
            default => unpack('J', $raw)[1] ?? -1,
        };
        if (!is_int($value) || $value < 0) {
            throw new WebAuthnException('CBOR integer too large');
        }

        return $value;
    }
}
