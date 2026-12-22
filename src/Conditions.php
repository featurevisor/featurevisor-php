<?php

namespace Featurevisor;

final class Conditions
{
    /** @param mixed $left @param mixed $right */
    private static function primitiveEquals($left, $right): bool
    {
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) {
            return (float) $left === (float) $right;
        }

        if ($left === null || is_string($left) || is_bool($left)) {
            return $left === $right;
        }

        return false;
    }

    /** @param array<mixed> $values @param mixed $needle */
    private static function containsPrimitive(array $values, $needle): bool
    {
        foreach ($values as $value) {
            if (self::primitiveEquals($value, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<mixed> $value */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * @param array<string, mixed> $context
     * @return mixed
     */
    public static function getValueFromContext(array $context, string $path)
    {
        $current = $context;

        foreach (explode('.', $path) as $key) {
            if ($current instanceof \stdClass) {
                if (!property_exists($current, $key)) return null;
                $current = $current->{$key};
                continue;
            }
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return null;
            }

            $current = $current[$key];
        }

        return $current;
    }

    /** @param array<string, mixed> $context */
    public static function pathExists(array $context, string $path): bool
    {
        $current = $context;

        foreach (explode('.', $path) as $key) {
            if ($current instanceof \stdClass) {
                if (!property_exists($current, $key)) return false;
                $current = $current->{$key};
                continue;
            }
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return false;
            }

            $current = $current[$key];
        }

        return true;
    }

    /**
     * @param mixed $condition
     * @param array<string, mixed> $context
     */
    public static function conditionIsMatched($condition, array $context, callable $getRegex): bool
    {
        if ($condition === '*') {
            return true;
        }

        if (!is_array($condition)) {
            return false;
        }

        $attribute = $condition['attribute'] ?? '';
        if (isset($condition['valueFrom'])) {
            // Two attributes compared. Only an attribute is read from the context alone,
            // and nothing on the other side is read when the left side is missing.
            $from = $condition['valueFrom'];
            $source = is_array($from) ? ($from['attribute'] ?? null) : ($from instanceof \stdClass ? ($from->attribute ?? null) : null);
            if (!is_string($source)) return false;
            $value = Internal\Reads::attribute($context, $attribute);
            return $value !== self::missingValue()
                && Internal\Reads::areMatched($value, Internal\Reads::attribute($context, $source), $condition['operator'] ?? null);
        }
        if (strpos($attribute, '.') === false) {
            $present = array_key_exists($attribute, $context);

            return self::valueIsMatched(
                $present ? $context[$attribute] : null,
                $condition,
                $getRegex,
                $present
            );
        }

        $current = $context;
        foreach (explode('.', $attribute) as $key) {
            if ($current instanceof \stdClass) {
                if (!property_exists($current, $key)) return self::valueIsMatched(null, $condition, $getRegex, false);
                $current = $current->{$key};
                continue;
            }
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return self::valueIsMatched(null, $condition, $getRegex, false);
            }
            $current = $current[$key];
        }

        return self::valueIsMatched($current, $condition, $getRegex, true);
    }

    /**
     * Shared comparisons for context conditions and evaluated variable requirements.
     *
     * @param mixed $contextValue
     * @param array<string, mixed> $condition
     */
    public static function valueIsMatched($contextValue, array $condition, callable $getRegex, bool $present = true): bool
    {
        $operator = $condition['operator'] ?? '';
        $value = $condition['value'] ?? null;

        if ($operator === 'isNull') return $present && $contextValue === null;
        if ($operator === 'notNull') return $present && $contextValue !== null;
        if ($operator === 'empty' || $operator === 'notEmpty') {
            if (!$present || $contextValue === null) return false;

            if (is_string($contextValue) || is_array($contextValue)) {
                $size = is_string($contextValue) ? strlen($contextValue) : count($contextValue);
            } elseif ($contextValue instanceof \stdClass) {
                $size = count(get_object_vars($contextValue));
            } else {
                return false;
            }

            return $operator === 'empty' ? $size === 0 : $size > 0;
        }

        if ($operator === 'equals') {
            return $present && self::primitiveEquals($contextValue, $value);
        }

        if ($operator === 'notEquals') {
            return !$present || !self::primitiveEquals($contextValue, $value);
        }

        if ($operator === 'before' || $operator === 'after') {
            $contextDate = self::portableDate($contextValue, true);
            $conditionDate = self::portableDate($value, true);
            if ($contextDate === null || $conditionDate === null) {
                return false;
            }

            return $operator === 'before' ? $contextDate < $conditionDate : $contextDate > $conditionDate;
        }

        if (is_array($value) && (is_string($contextValue) || is_int($contextValue) || is_float($contextValue) || $contextValue === null)) {
            if (!$present) {
                return false;
            }

            if ($operator === 'in') {
                return self::containsPrimitive($value, $contextValue);
            }

            if ($operator === 'notIn') {
                return !self::containsPrimitive($value, $contextValue);
            }
        }

        if (is_string($contextValue) && is_string($value)) {
            if ($operator === 'contains') {
                return strpos($contextValue, $value) !== false;
            }
            if ($operator === 'notContains') {
                return strpos($contextValue, $value) === false;
            }
            if ($operator === 'startsWith') {
                return strpos($contextValue, $value) === 0;
            }
            if ($operator === 'endsWith') {
                return $value === '' || substr($contextValue, -strlen($value)) === $value;
            }
            if ($operator === 'semverEquals') {
                return CompareVersions::compare($contextValue, $value) === 0;
            }
            if ($operator === 'semverNotEquals') {
                return CompareVersions::compare($contextValue, $value) !== 0;
            }
            if ($operator === 'semverGreaterThan') {
                return CompareVersions::compare($contextValue, $value) === 1;
            }
            if ($operator === 'semverGreaterThanOrEquals') {
                return CompareVersions::compare($contextValue, $value) >= 0;
            }
            if ($operator === 'semverLessThan') {
                return CompareVersions::compare($contextValue, $value) === -1;
            }
            if ($operator === 'semverLessThanOrEquals') {
                return CompareVersions::compare($contextValue, $value) <= 0;
            }
            if ($operator === 'matches' || $operator === 'notMatches') {
                $result = @preg_match($getRegex($value, (string) ($condition['regexFlags'] ?? '')), $contextValue);
                if ($result === false) {
                    throw new \RuntimeException('Invalid regular expression');
                }

                return $operator === 'matches' ? $result === 1 : $result === 0;
            }
        }

        if ((is_int($contextValue) || is_float($contextValue)) && (is_int($value) || is_float($value))) {
            // Doubles, as JavaScript reads numbers, so integers above 2^53 compare as JavaScript compares them.
            $left = (float) $contextValue;
            $right = (float) $value;
            if ($operator === 'greaterThan') {
                return $left > $right;
            }
            if ($operator === 'greaterThanOrEquals') {
                return $left >= $right;
            }
            if ($operator === 'lessThan') {
                return $left < $right;
            }
            if ($operator === 'lessThanOrEquals') {
                return $left <= $right;
            }
        }

        if ($operator === 'exists') {
            return $present;
        }
        if ($operator === 'notExists') {
            return !$present;
        }

        if ($operator === 'includesAny' || $operator === 'notIncludesAny') {
            if (!is_array($contextValue) || !self::isList($contextValue) || !is_array($value) || !self::isList($value)) return false;
            foreach ($value as $candidate) {
                if ($candidate !== null && !is_string($candidate) && !is_int($candidate) && !is_float($candidate) && !is_bool($candidate)) return false;
            }
            foreach ($value as $candidate) {
                if (self::containsPrimitive($contextValue, $candidate)) return $operator === 'includesAny';
            }
            return $operator === 'notIncludesAny';
        }

        if (is_array($contextValue) && (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null)) {
            if ($operator === 'includes') {
                return self::containsPrimitive($contextValue, $value);
            }
            if ($operator === 'notIncludes') {
                return !self::containsPrimitive($contextValue, $value);
            }
        }

        return false;
    }

    /**
     * The value a reader returns for no value, which differs from null.
     */
    public static function missingValue(): object
    {
        static $missing = null;
        return $missing ??= new class {
        };
    }

    /**
     * Milliseconds since the epoch of a portable timestamp, as `before` and
     * `after` read one, or null for a value that is not one. With `$dates`, as
     * `before` and `after` read both sides, a date alone, such as 2026-12-24, is
     * midnight UTC of that day.
     *
     * @param mixed $value
     */
    public static function getPortableTimestamp($value, bool $dates = false): ?float
    {
        $date = self::portableDate($value, $dates);
        return $date === null ? null : $date->getTimestamp() * 1000.0 + (int) $date->format('v');
    }

    private static function portableDate($value, bool $dates = false): ?\DateTimeInterface
    {
        try {
            if ($dates && is_string($value) && strlen($value) === 10) $value .= 'T00:00:00Z';
            if ($value instanceof \DateTimeInterface) {
                $year = (int) $value->format('Y');
                if ($year < 1 || $year > 9999 || abs($value->getOffset()) > 14 * 3600) {
                    return null;
                }
                $date = \DateTimeImmutable::createFromInterface($value);
            } elseif (is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,9})?(?:Z|([+\-])([0-9]{2}):([0-9]{2}))\z/D', $value, $match)) {
                if (substr($value, 0, 4) === '0000') return null;
                if (isset($match[2]) && ((int) $match[2] > 14 || (int) $match[3] > 59 || ($match[2] === '14' && $match[3] !== '00'))) {
                    return null;
                }
                $normalized = preg_replace('/(\.[0-9]{3})[0-9]{1,6}(?=Z|[+\-][0-9]{2}:[0-9]{2}\z)/', '$1', $value);
                $date = new \DateTimeImmutable($normalized ?? $value);
                if ($date->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
                    return null;
                }
            } else {
                return null;
            }
            $date = $date->setTimezone(new \DateTimeZone('UTC'));
            $year = (int) $date->format('Y');
            if ($year < 1 || $year > 9999) {
                return null;
            }
            return $date->setTime((int) $date->format('H'), (int) $date->format('i'), (int) $date->format('s'), intdiv((int) $date->format('u'), 1000) * 1000);
        } catch (\Exception $error) {
            return null;
        }
    }

    /**
     * @param mixed $conditions
     * @param array<string, mixed> $context
     */
    public static function allConditionsAreMatched($conditions, array $context, callable $getRegex, ?callable $reportDiagnostic = null): bool
    {
        if (is_string($conditions)) {
            return $conditions === '*';
        }

        if (!is_array($conditions)) {
            return false;
        }

        if (array_key_exists('attribute', $conditions)) {
            try {
                return self::conditionIsMatched($conditions, $context, $getRegex);
            } catch (\Throwable $error) {
                if ($reportDiagnostic) {
                    $reportDiagnostic([
                        'level' => 'warn',
                        'code' => 'condition_match_error',
                        'message' => $error->getMessage(),
                        'originalError' => $error,
                        'details' => ['condition' => $conditions, 'context' => $context],
                    ]);
                }

                return false;
            }
        }

        if (array_key_exists('and', $conditions) && is_array($conditions['and'])) {
            foreach ($conditions['and'] as $condition) {
                if (!self::allConditionsAreMatched($condition, $context, $getRegex, $reportDiagnostic)) {
                    return false;
                }
            }

            return true;
        }

        if (array_key_exists('or', $conditions) && is_array($conditions['or'])) {
            foreach ($conditions['or'] as $condition) {
                if (self::allConditionsAreMatched($condition, $context, $getRegex, $reportDiagnostic)) {
                    return true;
                }
            }

            return false;
        }

        if (array_key_exists('not', $conditions) && is_array($conditions['not'])) {
            if ($conditions['not'] === []) {
                return false;
            }

            return !self::allConditionsAreMatched(['and' => $conditions['not']], $context, $getRegex, $reportDiagnostic);
        }

        if (self::isList($conditions)) {
            foreach ($conditions as $condition) {
                if (!self::allConditionsAreMatched($condition, $context, $getRegex, $reportDiagnostic)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /** @param mixed $conditions @return mixed */
    public static function parseConditionsIfStringified($conditions, ?callable $reportDiagnostic = null)
    {
        if (!is_string($conditions) || $conditions === '*') {
            return $conditions;
        }

        try {
            return Internal\JsonValues::normalizeConditionsValue(json_decode($conditions, false, 512, JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            if ($reportDiagnostic) {
                $reportDiagnostic([
                    'level' => 'error',
                    'code' => 'conditions_parse_error',
                    'message' => 'Error parsing conditions',
                    'originalError' => $error,
                    'details' => ['conditions' => $conditions],
                ]);
            }

            return $conditions;
        }
    }

    /** @param mixed $segments @return mixed */
    public static function parseSegmentsIfStringified($segments)
    {
        if (is_string($segments) && ($segments[0] ?? '') !== '{' && ($segments[0] ?? '') !== '[') {
            return $segments;
        }

        return is_string($segments)
            ? json_decode($segments, true, 512, JSON_THROW_ON_ERROR)
            : $segments;
    }

    /**
     * @param mixed $groupSegments
     * @param array<string, mixed> $context
     */
    public static function allSegmentsAreMatched($groupSegments, array $context, callable $getSegment, callable $getRegex, ?callable $reportDiagnostic = null): bool
    {
        if ($groupSegments === '*') {
            return true;
        }

        if (is_string($groupSegments)) {
            $segment = $getSegment($groupSegments);

            return $segment
                ? self::allConditionsAreMatched(
                    self::parseConditionsIfStringified($segment['conditions'], $reportDiagnostic),
                    $context,
                    $getRegex,
                    $reportDiagnostic
                )
                : false;
        }

        if (!is_array($groupSegments)) {
            return false;
        }

        if (array_key_exists('and', $groupSegments) && is_array($groupSegments['and'])) {
            foreach ($groupSegments['and'] as $segment) {
                if (!self::allSegmentsAreMatched($segment, $context, $getSegment, $getRegex, $reportDiagnostic)) {
                    return false;
                }
            }

            return true;
        }

        if (array_key_exists('or', $groupSegments) && is_array($groupSegments['or'])) {
            foreach ($groupSegments['or'] as $segment) {
                if (self::allSegmentsAreMatched($segment, $context, $getSegment, $getRegex, $reportDiagnostic)) {
                    return true;
                }
            }

            return false;
        }

        if (array_key_exists('not', $groupSegments) && is_array($groupSegments['not'])) {
            if ($groupSegments['not'] === []) {
                return false;
            }

            return !self::allSegmentsAreMatched(['and' => $groupSegments['not']], $context, $getSegment, $getRegex, $reportDiagnostic);
        }

        if (self::isList($groupSegments)) {
            foreach ($groupSegments as $segment) {
                if (!self::allSegmentsAreMatched($segment, $context, $getSegment, $getRegex, $reportDiagnostic)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }
}
