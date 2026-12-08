<?php

namespace Featurevisor;

final class Events
{
    public static function getParamsForStickyFeaturesSetEvent(array $previous = [], array $current = [], bool $replace = false): array
    {
        return ['features' => array_values(array_unique(array_merge(array_keys($previous), array_keys($current)))), 'replaced' => $replace];
    }

    public static function getParamsForStickyVariablesSetEvent(array $previous = [], array $current = [], bool $replace = false): array
    {
        return ['variables' => array_values(array_unique(array_merge(array_keys($previous), array_keys($current)))), 'replaced' => $replace];
    }

    public static function getParamsForDatafileSetEvent(array $previous, array $current, bool $replace = false, ?array &$cache = null, ?array $incoming = null): array
    {
        if (empty($previous['features']) && empty($previous['variables']) && empty($previous['segments'])) {
            // Every incoming entity is already announced, so no dependency traversal is needed.
            return [
                'revision' => $current['revision'],
                'previousRevision' => $previous['revision'],
                'revisionChanged' => $previous['revision'] !== $current['revision'],
                'features' => array_keys($current['features'] ?? []),
                'variables' => array_keys($current['variables'] ?? []),
                'segments' => array_keys($current['segments'] ?? []),
                'replaced' => $replace,
            ];
        }

        $touched = $replace || $incoming === null ? null : $incoming;
        $features = self::changedEntities($previous['features'] ?? [], $current['features'] ?? [], $touched['features'] ?? ($touched === null ? null : []));
        $variables = self::changedEntities($previous['variables'] ?? [], $current['variables'] ?? [], $touched['variables'] ?? ($touched === null ? null : []));
        $changedSegments = [];
        $segmentKeys = $touched === null
            ? array_unique(array_merge(array_keys($previous['segments'] ?? []), array_keys($current['segments'] ?? [])))
            : array_keys($touched['segments'] ?? []);
        foreach ($segmentKeys as $key) {
            if (($previous['segments'][$key] ?? null) !== ($current['segments'][$key] ?? null)) $changedSegments[] = $key;
        }

        if ($cache !== null || $features !== [] || $variables !== [] || $changedSegments !== []) {
            if ($cache === null) {
                $cache = ['reverse' => [], 'owners' => []];
                self::indexDatafile($cache, $previous);
            }
            self::addDependencyChanges($features, $variables, $changedSegments, $cache['reverse']);
            self::updateIndex($cache, $current, $touched, $previous);
            self::addDependencyChanges($features, $variables, $changedSegments, $cache['reverse']);
        }

        return [
            'revision' => $current['revision'],
            'previousRevision' => $previous['revision'],
            'revisionChanged' => $previous['revision'] !== $current['revision'],
            'features' => $features,
            'variables' => $variables,
            // The dependency changes add features and variables only, so these are the changed definitions.
            'segments' => $changedSegments,
            'replaced' => $replace,
        ];
    }

    /** How deep two context values are compared. A value nested deeper counts as changed. */
    private const ATTRIBUTE_VALUE_DEPTH = 64;

    /**
     * The top level keys whose values differ between two contexts, compared by value. A merge
     * can change only the keys it carries, given as $incoming, and a replace any key of either
     * context. null is a value, so a key set to null where it was absent has changed.
     *
     * @param array<string|int, mixed> $previous
     * @param array<string|int, mixed> $next
     * @param array<string|int, mixed>|null $incoming
     * @return array<int, string>
     */
    public static function getChangedContextKeys(array $previous, array $next, ?array $incoming = null): array
    {
        $keys = [];
        if ($incoming !== null) {
            foreach ($incoming as $key => $_) {
                if (!array_key_exists($key, $previous) || !self::sameAttributeValue($previous[$key], $next[$key] ?? null, 0)) {
                    $keys[] = (string) $key;
                }
            }
            return $keys;
        }
        foreach ($previous as $key => $value) {
            if (!array_key_exists($key, $next) || !self::sameAttributeValue($value, $next[$key], 0)) $keys[] = (string) $key;
        }
        foreach ($next as $key => $_) {
            if (!array_key_exists($key, $previous)) $keys[] = (string) $key;
        }
        return $keys;
    }

    /**
     * Whether an attribute keeps its value. Numbers compare by numeric value, though a bool is
     * never a number, lists item by item and other arrays key by key. An object given again as
     * the same instance counts as changed, since it may have been changed in place.
     *
     * @param mixed $before
     * @param mixed $after
     */
    private static function sameAttributeValue($before, $after, int $depth): bool
    {
        if ($depth > self::ATTRIBUTE_VALUE_DEPTH) return false;
        if (is_bool($before) || is_bool($after)) return $before === $after;
        if ((is_int($before) || is_float($before)) && (is_int($after) || is_float($after))) return $before == $after;
        if (is_array($before)) {
            if (!is_array($after) || count($before) !== count($after)) return false;
            $list = Internal\Normalize::isList($before);
            if ($list !== Internal\Normalize::isList($after)) return false;
            if ($list) {
                foreach ($before as $index => $item) {
                    if (!self::sameAttributeValue($item, $after[$index], $depth + 1)) return false;
                }
                return true;
            }
            foreach ($before as $key => $value) {
                if (!array_key_exists($key, $after) || !self::sameAttributeValue($value, $after[$key], $depth + 1)) return false;
            }
            return true;
        }
        if ($before instanceof \DateTimeInterface) return $after instanceof \DateTimeInterface && $before == $after;
        if (is_object($before)) {
            if ($before === $after || !is_object($after) || get_class($before) !== get_class($after)) return false;
            return self::sameAttributeValue(get_object_vars($before), get_object_vars($after), $depth + 1);
        }
        return $before === $after;
    }

    /**
     * The entries of each section whose hash changed, by section name, for packages that cache by entry.
     *
     * @param array<string, array<string|int, mixed>> $previous
     * @param array<string, array<string|int, mixed>> $current
     * @return array<string, array<int, string>>
     */
    public static function getChangedSections(array $previous, array $current): array
    {
        $changed = [];
        foreach (array_unique(array_merge(array_keys($previous), array_keys($current))) as $name) {
            $before = $previous[$name] ?? [];
            $after = $current[$name] ?? [];
            $keys = [];
            foreach ($before as $key => $entry) {
                $next = $after[$key] ?? null;
                if (!array_key_exists($key, $after) || self::entryHash($entry) === '' || self::entryHash($next) === ''
                    || self::entryHash($entry) !== self::entryHash($next)) {
                    $keys[] = (string) $key;
                }
            }
            foreach ($after as $key => $_) {
                if (!array_key_exists($key, $before)) $keys[] = (string) $key;
            }
            $changed[(string) $name] = $keys;
        }
        return $changed;
    }

    /** @param mixed $entry */
    private static function entryHash($entry): string
    {
        $hash = $entry instanceof \stdClass ? ($entry->hash ?? null) : (is_array($entry) ? ($entry['hash'] ?? null) : null);
        return is_string($hash) ? $hash : '';
    }

    /** @param array<string,array<string,mixed>> $previous @param array<string,array<string,mixed>> $current */
    private static function changedEntities(array $previous, array $current, ?array $incoming = null): array
    {
        $changed = [];
        $keys = array_unique(array_merge(array_keys($previous), array_keys($incoming ?? $current)));
        foreach ($keys as $key) {
            if (!isset($previous[$key]) || !isset($current[$key]) || empty($previous[$key]['hash']) || empty($current[$key]['hash']) || $previous[$key]['hash'] !== $current[$key]['hash']) $changed[] = $key;
        }
        return $changed;
    }

    private static function addEdge(array &$index, string $kind, string $key, string $dependent): void
    {
        $identity = json_encode([$kind, $key], JSON_THROW_ON_ERROR);
        $index[$identity][$dependent] = true;
    }

    private static function visitConditions(array &$index, $conditions, string $dependent): void
    {
        if (is_string($conditions)) {
            if (preg_match('/^\s*[\{\[\"]/', $conditions) === 1) {
                try { self::visitConditions($index, json_decode($conditions, true, 512, JSON_THROW_ON_ERROR), $dependent); }
                catch (\Throwable $error) {}
            } elseif ($conditions !== '*') self::addEdge($index, 'segment', $conditions, $dependent);
            return;
        }
        if (!is_array($conditions)) return;
        if (isset($conditions['variable'])) {
            self::addEdge($index, isset($conditions['feature']) ? 'feature' : 'variable', $conditions['feature'] ?? $conditions['variable'], $dependent);
        } elseif (isset($conditions['feature'])) self::addEdge($index, 'feature', $conditions['feature'], $dependent);
        elseif (!isset($conditions['attribute'])) {
            if (Internal\Normalize::isList($conditions)) {
                foreach ($conditions as $item) self::visitConditions($index, $item, $dependent);
            } else foreach (['and', 'or', 'not'] as $operator) {
                if (isset($conditions[$operator])) self::visitConditions($index, $conditions[$operator], $dependent);
            }
            return;
        }
        // What a comparison reads through valueFrom is a dependency too.
        $source = $conditions['valueFrom'] ?? null;
        if (is_array($source)) {
            if (is_string($source['feature'] ?? null)) self::addEdge($index, 'feature', $source['feature'], $dependent);
            elseif (is_string($source['variable'] ?? null)) self::addEdge($index, 'variable', $source['variable'], $dependent);
        }
    }

    private static function visitSelectors(array &$index, array $entry, string $dependent): void
    {
        if (array_key_exists('conditions', $entry)) self::visitConditions($index, $entry['conditions'], $dependent);
        foreach (['force', 'traffic', 'variations', 'overrides', 'overrideProgram'] as $field) {
            foreach ($entry[$field] ?? [] as $child) self::visitSelectors($index, $child, $dependent);
        }
        foreach ($entry['variableOverrides'] ?? [] as $overrides) {
            foreach ($overrides as $override) self::visitSelectors($index, $override, $dependent);
        }
    }

    private static function indexDatafile(array &$cache, array $datafile, array $reused = []): void
    {
        foreach (['segments' => 'segment', 'features' => 'feature', 'variables' => 'variable'] as $name => $kind) {
            foreach ($datafile[$name] ?? [] as $key => $entity) {
                $dependent = json_encode([$kind, (string) $key], JSON_THROW_ON_ERROR);
                if (isset($reused[$dependent])) {
                    $edges = $reused[$dependent];
                } else {
                    $index = [];
                    self::visitSelectors($index, $entity, $dependent);
                    $compose = $entity['compose'] ?? null;
                    if (is_string($compose)) self::addEdge($index, 'variable', $compose, $dependent);
                    elseif (is_array($compose)) foreach ($compose as $entry) {
                        if (isset($entry['feature'])) self::addEdge($index, 'feature', $entry['feature'], $dependent);
                        elseif (isset($entry['variable'])) self::addEdge($index, 'variable', $entry['variable'], $dependent);
                    }
                    $edges = array_keys($index);
                }
                $cache['owners'][$dependent] = $edges;
                foreach ($edges as $identity) $cache['reverse'][$identity][$dependent] = true;
            }
        }
    }

    private static function updateIndex(array &$cache, array $current, ?array $incoming, array $previous): void
    {
        $rebuild = $incoming === null;
        $incoming = $incoming ?? $current;
        $reused = [];
        foreach (['segments' => 'segment', 'features' => 'feature', 'variables' => 'variable'] as $name => $kind) {
            foreach ($incoming[$name] ?? [] as $key => $entity) {
                $owner = json_encode([$kind, (string) $key], JSON_THROW_ON_ERROR);
                // Hash equality alone cannot establish unchanged dependency edges.
                // Numeric keys retain array_merge's existing reindexing behaviour.
                if (($rebuild || is_string($key)) && isset($previous[$name][$key])) {
                    try {
                        if (self::isComparable($previous[$name][$key]) && $previous[$name][$key] === $entity) $reused[$owner] = $cache['owners'][$owner] ?? [];
                    } catch (\Error $error) {
                        // Recursive native metadata need not be comparable to index selectors.
                    }
                }
                if (!$rebuild) self::removeOwner($cache, $owner);
            }
        }
        if ($rebuild) $cache = ['reverse' => [], 'owners' => []];
        // Reinsert even reused edges in incoming order to retain traversal order.
        self::indexDatafile($cache, $incoming, $reused);
    }

    /**
     * Before PHP 8.4, comparing an array that contains itself is a fatal error no catch can stop.
     * Only the left operand needs checking. A conservative bound skips such host metadata.
     */
    private static function isComparable($value, int $depth = 0): bool
    {
        if (PHP_VERSION_ID >= 80400 || !is_array($value)) return true;
        if ($depth > 64) return false;
        foreach ($value as $item) {
            if (!self::isComparable($item, $depth + 1)) return false;
        }
        return true;
    }

    private static function removeOwner(array &$cache, string $owner): void
    {
        foreach ($cache['owners'][$owner] ?? [] as $identity) {
            unset($cache['reverse'][$identity][$owner]);
            if (empty($cache['reverse'][$identity])) unset($cache['reverse'][$identity]);
        }
        unset($cache['owners'][$owner]);
    }

    private static function addDependencyChanges(array &$features, array &$variables, array $changedSegments, array $index): void
    {
        $queue = [];
        $featureSet = [];
        $variableSet = [];
        // Only strings match the decoded identities strictly. Numeric array keys
        // must retain their existing integer and string notification entries.
        foreach ($features as $key) if (is_string($key)) $featureSet[$key] = true;
        foreach ($variables as $key) if (is_string($key)) $variableSet[$key] = true;
        $seeds = [];
        foreach (['feature' => $features, 'variable' => $variables, 'segment' => $changedSegments] as $kind => $keys) {
            foreach ($keys as $key) {
                $identity = json_encode([$kind, (string) $key], JSON_THROW_ON_ERROR);
                $queue[] = $identity;
                $seeds[$identity] = true;
                $key = (string) $key;
                if ($kind === 'feature' && !isset($featureSet[$key])) {
                    $features[] = $key;
                    $featureSet[$key] = true;
                }
                if ($kind === 'variable' && !isset($variableSet[$key])) {
                    $variables[] = $key;
                    $variableSet[$key] = true;
                }
            }
        }
        $seen = [];
        for ($cursor = 0; $cursor < count($queue); $cursor++) {
            $identity = $queue[$cursor];
            if (isset($seen[$identity])) continue;
            $seen[$identity] = true;
            if (!isset($seeds[$identity])) {
                [$kind, $key] = json_decode($identity, true, 512, JSON_THROW_ON_ERROR);
                if ($kind === 'feature' && !isset($featureSet[$key])) {
                    $features[] = $key;
                    $featureSet[$key] = true;
                }
                if ($kind === 'variable' && !isset($variableSet[$key])) {
                    $variables[] = $key;
                    $variableSet[$key] = true;
                }
            }
            foreach ($index[$identity] ?? [] as $dependent => $_) $queue[] = $dependent;
        }
    }
}
