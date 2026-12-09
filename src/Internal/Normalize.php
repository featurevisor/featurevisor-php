<?php

namespace Featurevisor\Internal;

final class Normalize
{
    public static function isList($value): bool
    {
        // PHP 8.1 tells a list without building its keys, which the engine asks of every list and group.
        return is_array($value) && (PHP_VERSION_ID >= 80100 ? array_is_list($value) // @phpstan-ignore function.notFound
            : ($value === [] || array_keys($value) === range(0, count($value) - 1)));
    }

    public static function legacy($value, bool $features = false)
    {
        if ($value instanceof InvalidConditions) return $value;
        if (is_string($value)) return $features ? ['feature' => $value] : $value;
        if (!is_array($value)) return $value;
        if (self::isList($value)) return $value === [] ? '*' : array_map(static fn($item) => self::legacy($item, $features), $value);
        foreach (['and', 'or', 'not'] as $operator) {
            if (!isset($value[$operator]) || !is_array($value[$operator])) continue;
            if ($operator === 'and' && $value[$operator] === []) return '*';
            return [$operator => array_map(static fn($item) => self::legacy($item, $features), $value[$operator])];
        }
        return $value;
    }

    /**
     * Normalize metadata only, leaving runtime object and array containers intact.
     * Diagnostics are returned so callers can cache before reporting. Conditions
     * holding a construct this SDK does not know become InvalidConditions, so they
     * never match, with one condition_unsupported diagnostic for the definition.
     */
    public static function entity(string $kind, string $key, array $value, bool $legacy = false, ?string $featurevisorVersion = null): array
    {
        $errors = [];
        $unsupported = null;
        $parse = static function ($conditions) use ($kind, $key, &$errors, &$unsupported) {
            $found = null;
            if (is_string($conditions) && preg_match('/^\s*[\{\[\"]/', $conditions) === 1) {
                try {
                    // Normalized and checked in one walk.
                    $conditions = Supported::fromJson(json_decode($conditions, false, 512, JSON_THROW_ON_ERROR), $found);
                } catch (\Throwable $error) {
                    $errors[] = ['level' => 'error', 'code' => 'conditions_parse_error', 'message' => 'Error parsing conditions',
                        'originalError' => $error, 'details' => ['conditions' => $conditions, 'entityType' => $kind, 'entityKey' => $key]];
                    return new InvalidConditions();
                }
            } elseif (is_array($conditions) || $conditions instanceof \stdClass) {
                $found = Supported::find($conditions);
            }
            if ($found === null) return $conditions;
            $unsupported ??= $found;
            return new InvalidConditions();
        };
        $select = static function (array $entry, bool $old = false) use ($parse): array {
            $result = $entry;
            unset($result['segments'], $result['requiredFeatures'], $result['requiredVariables'], $result['required']);
            $parts = [];
            if (array_key_exists('conditions', $entry)) {
                $conditions = $parse($entry['conditions']);
                $parts[] = $old ? self::legacy($conditions) : $conditions;
            }
            if (array_key_exists('segments', $entry)) $parts[] = self::legacy($parse($entry['segments']));
            if (array_key_exists('requiredFeatures', $entry)) {
                $features = self::isList($entry['requiredFeatures']) ? $entry['requiredFeatures'] : [$entry['requiredFeatures']];
                if ($features !== []) $parts[] = array_map(static fn($item) => self::legacy($item, true), $features);
            }
            foreach ($parts as $part) {
                if ($part instanceof InvalidConditions) {
                    $result['conditions'] = $part;
                    return $result;
                }
            }
            if (count($parts) === 1) $result['conditions'] = $parts[0];
            elseif ($parts !== []) {
                $combined = [];
                foreach ($parts as $part) {
                    if (self::isList($part)) $combined = array_merge($combined, $part === [] ? [['and' => []]] : $part);
                    else $combined[] = $part;
                }
                $result['conditions'] = $combined;
            }
            return $result;
        };
        $withOverrides = static function (array $entry) use ($select, $legacy): array {
            foreach ($entry['variableOverrides'] ?? [] as $variable => $overrides) {
                $entry['variableOverrides'][$variable] = array_map(static fn($item) => $select($item, $legacy), $overrides);
            }
            return $entry;
        };
        if ($kind === 'segment') {
            $conditions = $parse($value['conditions'] ?? null);
            $result = array_merge($value, ['conditions' => $legacy ? self::legacy($conditions) : $conditions]);
        } else {
            $result = $select($value);
            if ($kind === 'feature') {
                $result['traffic'] = array_map(static fn($item) => $withOverrides($select($item)), $value['traffic'] ?? []);
                if (isset($value['force'])) $result['force'] = array_map(static fn($item) => $select($item, $legacy), $value['force']);
                if (isset($value['variations'])) $result['variations'] = array_map($withOverrides, $value['variations']);
            } else {
                foreach (['overrides', 'overrideProgram'] as $field) {
                    if (isset($value[$field])) $result[$field] = array_map(static fn($item) => $select($item, $legacy && $field === 'overrides'), $value[$field]);
                }
            }
        }
        if ($unsupported !== null) $errors[] = Supported::diagnostic($kind, $key, $unsupported, $featurevisorVersion);
        return [$result, $errors];
    }

    public static function datafile(array $datafile): array
    {
        $errors = [];
        $version = is_string($datafile['featurevisorVersion'] ?? null) ? $datafile['featurevisorVersion'] : null;
        foreach (['features' => 'feature', 'segments' => 'segment', 'variables' => 'variable'] as $name => $kind) {
            foreach ($datafile[$name] ?? [] as $key => $value) {
                [$datafile[$name][$key], $diagnostics] = self::entity($kind, (string) $key, $value, true, $version);
                $errors = array_merge($errors, $diagnostics);
            }
        }
        return [$datafile, $errors];
    }

    public static function publicConditions($conditions)
    {
        return $conditions instanceof InvalidConditions ? ['or' => []] : $conditions;
    }
}
