<?php

namespace Featurevisor\Internal;

use Closure;
use Featurevisor\Conditions;

/**
 * Reading and comparing both sides of a comparison whose other side is read
 * through valueFrom. Conditions::missingValue() stands for a side that read
 * nothing, which differs from null.
 */
final class Reads
{
    /** Operators that match when only the other side of a comparison is missing. */
    private const NEGATIVES = ['notEquals' => true, 'notIn' => true, 'notIncludes' => true, 'notIncludesAny' => true,
        'notContains' => true, 'semverNotEquals' => true];

    /**
     * Patterns, which never read their pattern, and operators that take no value,
     * which never compare with a read.
     */
    private const NO_READ = ['matches' => true, 'notMatches' => true, 'exists' => true, 'notExists' => true,
        'isNull' => true, 'notNull' => true, 'empty' => true, 'notEmpty' => true];

    private static ?Closure $noPattern = null;

    /**
     * What a context holds at a dot separated path, or Conditions::missingValue(),
     * telling an absent attribute from a null one in one walk.
     *
     * @param array<string, mixed> $context
     * @return mixed
     */
    public static function attribute(array $context, string $path)
    {
        if (strpos($path, '.') === false) {
            return array_key_exists($path, $context) ? $context[$path] : Conditions::missingValue();
        }
        $current = $context;
        foreach (explode('.', $path) as $key) {
            if ($current instanceof \stdClass) {
                if (!property_exists($current, $key)) return Conditions::missingValue();
                $current = $current->{$key};
                continue;
            }
            if (!is_array($current) || !array_key_exists($key, $current)) return Conditions::missingValue();
            $current = $current[$key];
        }
        return $current;
    }

    /**
     * Compares two reads, the left side and what valueFrom reads, either of which
     * may be missing. A missing side follows one safe rule: no operator matches a
     * missing left side, and with only the other side missing, each negative
     * operator matches as the complement of its positive one. Patterns are never
     * read, and operators that take no value never compare with a read.
     *
     * @param mixed $value
     * @param mixed $other
     * @param mixed $operator
     */
    public static function areMatched($value, $other, $operator): bool
    {
        $missing = Conditions::missingValue();
        if ($value === $missing || !is_string($operator) || isset(self::NO_READ[$operator])) return false;
        if ($other === $missing) return isset(self::NEGATIVES[$operator]);
        // Patterns returned above, so no regular expression is ever asked for here.
        self::$noPattern ??= static function (): string {
            throw new \LogicException('A pattern is never read');
        };
        return Conditions::valueIsMatched($value, ['operator' => $operator, 'value' => $other], self::$noPattern);
    }
}
