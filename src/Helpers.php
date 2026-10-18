<?php

namespace Featurevisor;

class Helpers
{
    /** @param mixed $value @return mixed */
    public static function copyValue($value)
    {
        if ($value instanceof \stdClass) {
            $copy = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) $copy->{$key} = self::copyValue($item);
            return $copy;
        }
        if (is_array($value)) return array_map([self::class, 'copyValue'], $value);
        return $value;
    }

    /** @param mixed $value @return mixed */
    public static function objectValueToArray($value)
    {
        if ($value instanceof \stdClass) {
            $result = [];
            foreach (get_object_vars($value) as $key => $item) $result[$key] = self::objectValueToArray($item);
            return $result;
        }
        if (is_array($value)) return array_map([self::class, 'objectValueToArray'], $value);
        return $value;
    }

    public static function getValueByType($value, string $fieldType)
    {
        try {
            if ($value === null) {
                return null;
            }

            switch ($fieldType) {
                case 'string':
                    return is_string($value) ? $value : null;
                case 'integer':
                    if (is_int($value)) {
                        return $value;
                    }
                    if (is_float($value) && is_finite($value) && floor($value) === $value) {
                        return (int) $value;
                    }
                    return null;
                case 'number':
                    return (is_int($value) || is_float($value)) && is_finite((float) $value)
                        ? (float) $value
                        : null;
                case 'boolean':
                    return is_bool($value) ? $value : null;
                case 'array':
                    return is_array($value) && self::isList($value) ? $value : null;
                case 'object':
                    return (is_array($value) && !self::isList($value)) || is_object($value) ? $value : null;
                // @NOTE: `json` is not handled here intentionally
                default:
                    return $value;
            }
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @param array<mixed> $value */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }
}
