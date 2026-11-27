<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Schema patterns, written for JavaScript's RegExp without flags, compiled to
 * mean the same in PCRE. Without the rewrites, PCRE's $ matches before a final
 * line break, its . takes \r, its \s misses NBSP and the BOM, \h and \v are
 * classes, and [:alpha:] inside a class is a POSIX class.
 *
 * One difference stays: JavaScript without flags reads a string in UTF-16
 * units, so ^.$ refuses an emoji there and accepts it here.
 *
 * @internal
 */
final class Patterns
{
    private const SPACES = '\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
    private const NOT_SPACES = '\x{00}-\x{08}\x{0E}-\x{1F}\x{21}-\x{9F}\x{A1}-\x{167F}\x{1681}-\x{1FFF}\x{200B}-\x{2027}\x{202A}-\x{202E}'
        .'\x{2030}-\x{205E}\x{2060}-\x{2FFF}\x{3001}-\x{FEFE}\x{FF00}-\x{10FFFF}';
    private const NOT_DIGITS = '\x{00}-\x{2F}\x{3A}-\x{10FFFF}';
    private const NOT_WORD = '\x{00}-\x{2F}\x{3A}-\x{40}\x{5B}-\x{5E}\x{60}\x{7B}-\x{10FFFF}';
    private const CACHE_LIMIT = 4096;

    /** @var array<string, string|false> */
    private static array $cache = [];

    /** The pattern compiled for preg_match, or null when PCRE cannot compile it. */
    public static function compile(string $source): ?string
    {
        if (!array_key_exists($source, self::$cache)) {
            $compiled = self::translate($source);
            $regex = $compiled === null ? false : '/'.$compiled.'/u';
            // A pattern PCRE refuses, such as a lookbehind of varying length, cannot be compiled.
            if ($regex !== false && @preg_match($regex, '') === false) $regex = false;
            if (count(self::$cache) < self::CACHE_LIMIT) self::$cache[$source] = $regex;
            return $regex === false ? null : $regex;
        }
        $cached = self::$cache[$source];
        return $cached === false ? null : $cached;
    }

    /** Whether a value matches, false for text that is not UTF-8 or a match PCRE gives up on. */
    public static function matches(string $regex, string $text): bool
    {
        return @preg_match($regex, $text) === 1;
    }

    private static function isDigit(string $character): bool
    {
        return $character !== '' && $character >= '0' && $character <= '9';
    }

    private static function isLetter(string $character): bool
    {
        return preg_match('/\A[A-Za-z]\z/', $character) === 1;
    }

    private static function quantifierEnd(string $source, int $start): ?int
    {
        $length = strlen($source);
        $index = $start + 1;
        while ($index < $length && self::isDigit($source[$index])) $index++;
        if ($index === $start + 1 || $index >= $length) return null;
        if ($source[$index] === '}') return $index;
        if ($source[$index] !== ',') return null;
        $index++;
        while ($index < $length && self::isDigit($source[$index])) $index++;
        return $index < $length && $source[$index] === '}' ? $index : null;
    }

    /** @return array{0: int, 1: int}|null A \uXXXX code unit at an offset, and the offset after it. */
    private static function unit(string $source, int $index): ?array
    {
        if (substr($source, $index, 2) !== '\\u') return null;
        $hexadecimal = substr($source, $index + 2, 4);
        return preg_match('/\A[0-9A-Fa-f]{4}\z/', $hexadecimal) === 1 ? [(int) hexdec($hexadecimal), $index + 6] : null;
    }

    /** JavaScript's pattern in PCRE's syntax, with / escaped for the delimiter, or null for one PCRE cannot read. */
    public static function translate(string $source): ?string
    {
        if (preg_match('//u', $source) !== 1) return null;
        $out = '';
        $inClass = false;
        $index = 0;
        $length = strlen($source);
        while ($index < $length) {
            $current = $source[$index];
            if ($current === '\\' && $index + 1 < $length) {
                $code = $source[$index + 1];
                if ($code === 'u' && ($unit = self::unit($source, $index)) !== null) {
                    [$value, $next] = $unit;
                    // A surrogate pair is one character, as JavaScript reads the two units together.
                    $low = $value >= 0xD800 && $value <= 0xDBFF ? self::unit($source, $next) : null;
                    if ($low !== null && $low[0] >= 0xDC00 && $low[0] <= 0xDFFF) {
                        $value = 0x10000 + (($value - 0xD800) << 10) + ($low[0] - 0xDC00);
                        $next = $low[1];
                    } elseif ($value >= 0xD800 && $value <= 0xDFFF) {
                        // A lone surrogate is no character in UTF-8, so the pattern cannot mean what it says.
                        return null;
                    }
                    $out .= sprintf('\x{%X}', $value);
                    $index = $next;
                    continue;
                }
                $index += 2;
                switch ($code) {
                    case 'd': $out .= $inClass ? '0-9' : '[0-9]'; break;
                    case 'D': $out .= $inClass ? self::NOT_DIGITS : '[^0-9]'; break;
                    case 'w': $out .= $inClass ? 'A-Za-z0-9_' : '[A-Za-z0-9_]'; break;
                    case 'W': $out .= $inClass ? self::NOT_WORD : '[^A-Za-z0-9_]'; break;
                    case 's': $out .= $inClass ? self::SPACES : '['.self::SPACES.']'; break;
                    case 'S': $out .= $inClass ? self::NOT_SPACES : '[^'.self::SPACES.']'; break;
                    case 'v': $out .= '\x{0B}'; break;
                    case 'b': $out .= $inClass ? '\x{08}' : '\b'; break;
                    case 'B': $out .= $inClass ? 'B' : '\B'; break;
                    case 'n': case 'r': case 't': case 'f': $out .= '\\'.$code; break;
                    case 'x':
                        $hexadecimal = substr($source, $index, 2);
                        if (preg_match('/\A[0-9A-Fa-f]{2}\z/', $hexadecimal) === 1) {
                            $out .= '\x{'.$hexadecimal.'}';
                            $index += 2;
                        } else {
                            $out .= 'x';
                        }
                        break;
                    case 'c':
                        $letter = $source[$index] ?? '';
                        if (self::isLetter($letter)) {
                            $out .= sprintf('\x{%02X}', ord($letter) % 32);
                            $index++;
                        } else {
                            $out .= '\\\\c';
                        }
                        break;
                    case '0': $out .= '\x{00}'; break;
                    default:
                        if (self::isDigit($code)) {
                            $out .= '\\'.$code;
                        } elseif (self::isLetter($code)) {
                            // An escape JavaScript does not know is the letter, not PCRE's \h, \p or \Q.
                            $out .= $code;
                        } else {
                            $out .= preg_quote($code, '/');
                        }
                }
                continue;
            }
            if ($inClass) {
                if ($current === ']') {
                    $inClass = false;
                    $out .= ']';
                } elseif ($current === '[' || $current === '/') {
                    // PCRE reads [: inside a class as a POSIX class, where JavaScript reads the characters.
                    $out .= '\\'.$current;
                } else {
                    $out .= $current;
                }
                $index++;
                continue;
            }
            switch ($current) {
                case '[':
                    if (substr($source, $index, 3) === '[^]') {
                        // Any character, as JavaScript reads an empty negated class.
                        $out .= '[\x{00}-\x{10FFFF}]';
                        $index += 3;
                        continue 2;
                    }
                    if (substr($source, $index, 2) === '[]') {
                        // Nothing, as JavaScript reads an empty class.
                        $out .= '(?!)';
                        $index += 2;
                        continue 2;
                    }
                    $inClass = true;
                    $out .= '[';
                    if (($source[$index + 1] ?? '') === '^') {
                        $out .= '^';
                        $index++;
                    }
                    break;
                case '^': $out .= '\A'; break;
                case '$': $out .= '\z'; break;
                case '.': $out .= '[^\n\r\x{2028}\x{2029}]'; break;
                case '/': $out .= '\/'; break;
                case '{':
                    $finish = self::quantifierEnd($source, $index);
                    if ($finish !== null) {
                        $out .= substr($source, $index, $finish - $index + 1);
                        $index = $finish;
                    } else {
                        $out .= '\{';
                    }
                    break;
                case '}': $out .= '\}'; break;
                default: $out .= $current;
            }
            $index++;
        }
        return $out;
    }
}
