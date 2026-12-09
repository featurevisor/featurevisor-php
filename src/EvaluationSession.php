<?php

namespace Featurevisor;

/** A request-local stack and completed prerequisite values. */
final class EvaluationSession
{
    private array $active = [];
    private array $memo = [];
    private array $segments = [];
    /** Keep source closures alive so PHP cannot reuse their object ids mid request. */
    // @phpstan-ignore property.onlyWritten (Retaining closures prevents identity reuse until this request ends.)
    private array $stickySources = [];

    public function dependencyOf(): ?array
    {
        return $this->active === [] ? null : $this->active[count($this->active) - 1]['current'];
    }

    public function updateCurrent(array $options): void
    {
        $current = $this->identity($options);
        $this->active[count($this->active) - 1]['current'] = $current;
    }

    public function run(array $options, bool $prerequisite, callable $evaluate): array
    {
        $identity = $this->identity($options);
        $this->assertCanEvaluate($identity);
        $borrowed = ($options['dependencyPurpose'] ?? null) === 'composition';

        $requester = $this->dependencyOf();
        $key = $prerequisite ? $this->fingerprint($identity, $requester, $options) : null;
        if ($key !== null && array_key_exists($key, $this->memo)) {
            return $borrowed ? $this->memo[$key] : Helpers::copyValue($this->memo[$key]);
        }

        $this->active[] = ['identity' => $identity, 'current' => $identity];
        try {
            $result = $evaluate();
            if ($key !== null && $key === $this->fingerprint($identity, $requester, $options)) {
                $minimal = $this->minimal($result, $borrowed);
                if ($minimal !== null) $this->memo[$key] = $borrowed ? $minimal : Helpers::copyValue($minimal);
            }
            return $result;
        } catch (\Throwable $error) {
            if (!($error instanceof RequirementError) && $key !== null
                && $key === $this->fingerprint($identity, $requester, $options)) {
                $this->memo[$key] = array_merge($identity, ['reason' => Evaluation::ERROR]);
            }
            throw $error;
        } finally {
            array_pop($this->active);
            if ($this->active === []) {
                $this->memo = [];
                $this->stickySources = [];
            }
        }
    }

    /** Memoize the completed ordinary getter, including JSON decoding and null fallbacks. */
    public function memoizeGetter(array $options, callable $evaluate)
    {
        $identity = $this->identity($options);
        $this->assertCanEvaluate($identity);
        $requester = $this->dependencyOf();
        $fingerprint = $this->fingerprint($identity, $requester, $options);
        $key = $fingerprint === null ? null : 'getter:'.$fingerprint;
        $borrowed = ($options['dependencyPurpose'] ?? null) === 'composition';
        if ($key !== null && array_key_exists($key, $this->memo)) {
            return $borrowed ? $this->memo[$key]['variableValue'] : Helpers::copyValue($this->memo[$key]['variableValue']);
        }
        $value = $evaluate();
        if ($key !== null && $fingerprint === $this->fingerprint($identity, $requester, $options)) {
            // A variable with no value is kept too, so a second comparison reading it evaluates nothing.
            if ($borrowed || $value === Conditions::missingValue()) $this->memo[$key] = ['variableValue' => $value];
            else {
                try {
                    self::canonical($value);
                    $this->memo[$key] = ['variableValue' => Helpers::copyValue($value)];
                } catch (\Throwable $error) {
                    // Unsupported host values keep ordinary getter behaviour without memoization.
                }
            }
        }
        return $value;
    }

    private function assertCanEvaluate(array $identity): void
    {
        if (count($this->active) + count($this->segments) > 256) throw new RequirementError('Evaluation dependency depth exceeded');
        foreach ($this->active as $frame) {
            if ($frame['identity'] === $identity || $frame['current'] === $identity) {
                throw new RequirementError('Circular evaluation requirement');
            }
        }
    }

    public function segment(string $key, callable $evaluate): bool
    {
        if (isset($this->segments[$key])) throw new RequirementError('Circular dependency');
        if (count($this->active) - 1 + count($this->segments) >= 256) throw new RequirementError('Evaluation dependency depth exceeded');
        $this->segments[$key] = true;
        try { return $evaluate(); }
        finally { unset($this->segments[$key]); }
    }

    private function identity(array $options): array
    {
        $identity = ['type' => $options['type']];
        if (isset($options['featureKey'])) $identity['featureKey'] = $options['featureKey'];
        if (isset($options['variableKey'])) $identity['variableKey'] = $options['variableKey'];
        // A package's entry, such as a schema, is the requester of the leaves its conditions read.
        if (isset($options['__featurevisorEntryKey'])) $identity['key'] = $options['__featurevisorEntryKey'];
        return $identity;
    }

    private function fingerprint(array $identity, ?array $requester, array $options): ?string
    {
        try {
            foreach (['__featurevisorStickyFeaturesSource', '__featurevisorStickyVariablesSource'] as $field) {
                if (isset($options[$field])) {
                    $source = $options[$field];
                    $this->stickySources[spl_object_id($source)] = $source;
                }
            }
            $generation = isset($options['__featurevisorGeneration'])
                ? $options['__featurevisorGeneration']() : null;
            $childGeneration = isset($options['__featurevisorChildGeneration'])
                ? $options['__featurevisorChildGeneration']() : null;
            return json_encode(self::canonical([
                $identity, $requester, $options['dependencyPurpose'] ?? 'condition', $options['context'] ?? null,
                isset($options['__featurevisorStickyFeaturesSource'])
                    ? spl_object_id($options['__featurevisorStickyFeaturesSource']) : ($options['stickyFeatures'] ?? null),
                isset($options['__featurevisorStickyVariablesSource'])
                    ? spl_object_id($options['__featurevisorStickyVariablesSource']) : ($options['stickyVariables'] ?? null),
                $generation, $childGeneration
            ]), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\Throwable $error) {
            return null;
        }
    }

    private static function canonical($value, array $ancestors = [], int $depth = 0)
    {
        // PHP arrays can contain references to themselves without an object id.
        // A conservative bound skips such host inputs rather than recursing forever.
        if ($depth > 64) throw new \RuntimeException('Unsupported recursive context');
        if (is_array($value)) {
            if ($value === [] || array_keys($value) === range(0, count($value) - 1)) {
                return ['array', array_map(fn($item) => self::canonical($item, $ancestors, $depth + 1), $value)];
            }
            ksort($value);
            $entries = [];
            foreach ($value as $key => $item) $entries[] = [(string) $key, self::canonical($item, $ancestors, $depth + 1)];
            return ['map', $entries];
        }
        if ($value instanceof \stdClass) {
            $id = spl_object_id($value);
            if (in_array($id, $ancestors, true)) throw new \RuntimeException('Circular context');
            $properties = get_object_vars($value);
            ksort($properties);
            $entries = [];
            foreach ($properties as $key => $item) $entries[] = [(string) $key, self::canonical($item, [...$ancestors, $id], $depth + 1)];
            return ['object', $entries];
        }
        if (is_object($value) || is_resource($value) || (is_float($value) && !is_finite($value))) {
            throw new \RuntimeException('Unsupported context');
        }
        return $value;
    }

    private function minimal(array $result, bool $borrowed = false): ?array
    {
        $keys = ['type', 'featureKey', 'variableKey', 'reason', 'enabled', 'variationValue', 'variableValue'];
        $minimal = array_intersect_key($result, array_flip($keys));
        if (isset($result['variation']['value'])) $minimal['variation'] = ['value' => $result['variation']['value']];
        if (isset($result['variableSchema']['type'])) $minimal['variableSchema'] = ['type' => $result['variableSchema']['type']];
        if (isset($result['variable']['type'])) $minimal['variable'] = ['type' => $result['variable']['type']];
        if (isset($result['variable']['compose'])) $minimal['variable']['compose'] = true;
        if ($borrowed) return $minimal;
        try {
            self::canonical($minimal);
        } catch (\Throwable $error) {
            return null;
        }
        return $minimal;
    }
}
