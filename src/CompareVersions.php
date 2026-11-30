<?php

namespace Featurevisor;

class CompareVersions
{
    private static $semver = '/^[v^~<>=]*?(\d+)(?:\.([x*]|\d+)(?:\.([x*]|\d+)(?:\.([x*]|\d+))?(?:-([\da-z\-]+(?:\.[\da-z\-]+)*))?(?:\+[\da-z\-]+(?:\.[\da-z\-]+)*)?)?)?$/i';

    public static function compare(string $v1, string $v2): int
    {
        // validate input and split into segments
        $n1 = self::validateAndParse($v1);
        $n2 = self::validateAndParse($v2);

        // Separate the prerelease from the core components
        $p1 = array_pop($n1);
        $p2 = array_pop($n2);

        // validate numbers
        $r = self::compareSegments($n1, $n2);
        if ($r !== 0) return $r;

        // validate pre-release
        if ($p1 !== null && $p2 !== null) {
            return self::compareSegments(explode('.', $p1), explode('.', $p2), true);
        } elseif ($p1 !== null || $p2 !== null) {
            return $p1 !== null ? -1 : 1;
        }

        return 0;
    }

    /** Whether a value is a version the semver operators accept, for packages that check versions. */
    public static function isValidVersion($value): bool
    {
        return is_string($value) && preg_match(self::$semver, $value, $match) === 1 && $match[0] === $value;
    }

    private static function validateAndParse(string $version): array
    {
        if (!preg_match(self::$semver, $version, $match, PREG_UNMATCHED_AS_NULL) || $match[0] !== $version) {
            throw new \Exception("Invalid argument not valid semver ('$version' received)");
        }

        array_shift($match);
        return $match;
    }

    private static function isWildcard(string $s): bool
    {
        return $s === '*' || $s === 'x' || $s === 'X';
    }

    private static function compareStrings(string $a, string $b, bool $prerelease = false): int
    {
        if (!$prerelease && (self::isWildcard($a) || self::isWildcard($b))) return 0;
        $an = preg_match('/\A[0-9]+\z/', $a) === 1;
        $bn = preg_match('/\A[0-9]+\z/', $b) === 1;
        if ($an && $bn) {
            $a = ltrim($a, '0');
            $b = ltrim($b, '0');
            if (strlen($a) !== strlen($b)) return strlen($a) <=> strlen($b);
        } elseif ($prerelease && $an !== $bn) {
            return $an ? -1 : 1;
        }
        return strcmp($a, $b) <=> 0;
    }

    private static function compareSegments($a, $b, bool $prerelease = false): int
    {
        $maxLength = max(count($a), count($b));

        for ($i = 0; $i < $maxLength; $i++) {
            if ($prerelease && ($i === count($a) || $i === count($b))) return count($a) <=> count($b);
            $r = self::compareStrings($a[$i] ?? '0', $b[$i] ?? '0', $prerelease);
            if ($r !== 0) return $r;
        }

        return 0;
    }
}
