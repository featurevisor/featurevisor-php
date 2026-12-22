<?php

namespace Featurevisor\Schemas\Internal;

/**
 * Schema patterns, written for JavaScript's RegExp with the u flag, compiled to
 * mean the same in PCRE. Both read code points, so ^.$ takes an emoji in each.
 * Without the rewrites, PCRE's $ matches before a final line break, its .
 * takes \r, its \s misses NBSP and the BOM, \h and \v are classes, and
 * [:alpha:] inside a class is a POSIX class. What the u flag rejects, such as
 * an escaped letter without a meaning or a lone brace, does not compile here
 * either, so it fails every value as it does in JavaScript.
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

    /**
     * Notes an item of a class, refusing a range bounded by a class such as \d, as u does.
     *
     * @param string|null $lastAtom the class's last item, which a dash can make the low end of a range
     * @param bool $rangePending whether a range waits for its high end
     */
    private static function classItem(?string &$lastAtom, bool &$rangePending, string $atom): bool
    {
        if ($rangePending) {
            if ($atom === 'class' || $lastAtom === 'class') return false;
            $lastAtom = null;
            $rangePending = false;
        } else {
            $lastAtom = $atom;
        }
        return true;
    }

    /** Characters the u flag lets an escape name as themselves, besides - in a class. */
    private const SYNTAX = '^$\\.*+?()[]{}|/';

    /** JavaScript's pattern in PCRE's syntax, with / escaped for the delimiter, or null for one the u flag rejects. */
    public static function translate(string $source): ?string
    {
        if (preg_match('//u', $source) !== 1) return null;
        $out = '';
        $inClass = false;
        // The class's last item, which a dash can make the low end of a range, and whether one waits for its high end.
        $lastAtom = null;
        $rangePending = false;
        $index = 0;
        $length = strlen($source);
        while ($index < $length) {
            $current = $source[$index];
            if ($current === '\\') {
                if ($index + 1 >= $length) return null;
                $code = $source[$index + 1];
                if ($inClass && !self::classItem($lastAtom, $rangePending, strpos('dDwWsS', $code) !== false ? 'class' : 'character')) return null;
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
                    // PCRE's own \b reads letters beyond ASCII as word characters under u, where JavaScript's does not.
                    case 'b': $out .= $inClass ? '\x{08}' : '(?:(?<=[A-Za-z0-9_])(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]))'; break;
                    case 'B':
                        if ($inClass) return null;
                        $out .= '(?:(?<=[A-Za-z0-9_])(?=[A-Za-z0-9_])|(?<![A-Za-z0-9_])(?![A-Za-z0-9_]))';
                        break;
                    case 'n': case 'r': case 't': case 'f': $out .= '\\'.$code; break;
                    case 'u':
                        // \u{...}, a code point, since \uXXXX was read above.
                        if (preg_match('/\A\{([0-9A-Fa-f]+)\}/', substr($source, $index), $match) !== 1
                            || hexdec($match[1]) > 0x10FFFF) return null;
                        $out .= '\x{'.$match[1].'}';
                        $index += strlen($match[0]);
                        break;
                    case 'x':
                        $hexadecimal = substr($source, $index, 2);
                        if (preg_match('/\A[0-9A-Fa-f]{2}\z/', $hexadecimal) !== 1) return null;
                        $out .= '\x{'.$hexadecimal.'}';
                        $index += 2;
                        break;
                    case 'c':
                        $letter = $source[$index] ?? '';
                        if (!self::isLetter($letter)) return null;
                        $out .= sprintf('\x{%02X}', ord($letter) % 32);
                        $index++;
                        break;
                    case '0':
                        if (self::isDigit($source[$index] ?? '')) return null;
                        $out .= '\x{00}';
                        break;
                    default:
                        if ($code >= '1' && $code <= '9') {
                            // A back reference, which lint refuses in delivered schemas.
                            $out .= '\\'.$code;
                        } elseif (strpos(self::SYNTAX, $code) !== false || ($inClass && $code === '-')) {
                            $out .= $code === '-' ? '\\-' : preg_quote($code, '/');
                        } else {
                            // The u flag rejects an escape without a meaning, such as \a or \- outside a class.
                            return null;
                        }
                }
                continue;
            }
            if ($inClass) {
                if ($current === ']') {
                    $inClass = false;
                    $out .= ']';
                    $index++;
                    continue;
                }
                if ($current === '-' && $lastAtom !== null && !$rangePending && $index + 1 < $length && $source[$index + 1] !== ']') {
                    $rangePending = true;
                } elseif (!self::classItem($lastAtom, $rangePending, 'character')) {
                    return null;
                }
                if ($current === '[' || $current === '/') {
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
                    $lastAtom = null;
                    $rangePending = false;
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
                    if ($finish === null) return null;
                    $out .= substr($source, $index, $finish - $index + 1);
                    $index = $finish;
                    break;
                case '}':
                case ']':
                    return null;
                default: $out .= $current;
            }
            $index++;
        }
        return $out;
    }
}
