<?php

namespace Featurevisor;

/** A request-local stack and completed prerequisite values. */
final class EvaluationSession
{
    /**
     * How many values a memo key reads at most, the context's and sticky values' together.
     * A key that would read more is not made, checked before each array or object is walked,
     * so a large context costs nothing to give up on: such a read is evaluated again rather
     * than remembered.
     */
    public const MEMO_VALUES_LIMIT = 10000;

    /** How many contexts one session names by position, past which a context's key reads it. */
    private const CONTEXTS_LIMIT = 64;

    private array $active = [];
    /**
     * The contexts this session's memo keys name by position, each with whether it can: an
     * array of plain values, with no object, which can change in place, and no float zero,
     * which === takes for its opposite sign, read within MEMO_VALUES_LIMIT. Arrays are values,
     * so such a context cannot change while it is held here, and === tells the same array at
     * once, so a dependency read costs nothing for the context's size.
     *
     * @var array<int, array{0: array<mixed>, 1: bool}>
     */
    private array $contexts = [];
    /**
     * The memo key memoizeGetter made for a read, handed to the evaluation of that read it
     * starts, which needs the same key: the identity, the depth, the state, the key and
     * whether it read an object that can change.
     *
     * @var array{0: array<string, mixed>, 1: int, 2: string, 3: string, 4: bool}|null
     */
    private ?array $handoff = null;
    /** How many more values the memo key being made may read. */
    private int $remaining = 0;
    /** Whether the memo key last made read an object that can change in place, such as a stdClass. */
    private bool $mutable = false;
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
        $handoff = $this->handoff;
        $this->handoff = null;
        $state = $prerequisite ? $this->state($options) : null;
        if ($state !== null && $handoff !== null && $handoff[1] === count($this->active) && $handoff[0] === $identity && $handoff[2] === $state) {
            // The getter that starts this read made its key already.
            [, , , $key, $mutable] = $handoff;
        } else {
            $key = $state !== null ? $this->fingerprint($identity, $requester, $options, $state) : null;
            $mutable = $this->mutable;
        }
        if ($key !== null && array_key_exists($key, $this->memo)) {
            return $borrowed ? $this->memo[$key] : Helpers::copyValue($this->memo[$key]);
        }

        $this->active[] = ['identity' => $identity, 'current' => $identity];
        try {
            $result = $evaluate();
            if ($key !== null && $this->unchanged($key, $state, $mutable, $identity, $requester, $options)) {
                $minimal = $this->minimal($result, $borrowed);
                if ($minimal !== null) $this->memo[$key] = $borrowed ? $minimal : Helpers::copyValue($minimal);
            }
            return $result;
        } catch (\Throwable $error) {
            if (!($error instanceof RequirementError) && $key !== null && $this->unchanged($key, $state, $mutable, $identity, $requester, $options)) {
                $this->memo[$key] = array_merge($identity, ['reason' => Evaluation::ERROR]);
            }
            throw $error;
        } finally {
            array_pop($this->active);
            if ($this->active === []) {
                $this->memo = [];
                $this->contexts = [];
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
        $state = $this->state($options);
        $fingerprint = $this->fingerprint($identity, $requester, $options, $state);
        $mutable = $this->mutable;
        $key = $fingerprint === null ? null : 'getter:'.$fingerprint;
        $borrowed = ($options['dependencyPurpose'] ?? null) === 'composition';
        if ($key !== null && array_key_exists($key, $this->memo)) {
            return $borrowed ? $this->memo[$key]['variableValue'] : Helpers::copyValue($this->memo[$key]['variableValue']);
        }
        $this->handoff = $fingerprint === null ? null : [$identity, count($this->active), $state, $fingerprint, $mutable];
        try {
            $value = $evaluate();
        } finally {
            $this->handoff = null;
        }
        if ($fingerprint !== null && $this->unchanged($fingerprint, $state, $mutable, $identity, $requester, $options)) {
            // A variable with no value is kept too, so a second comparison reading it evaluates nothing.
            if ($borrowed || $value === Conditions::missingValue()) $this->memo[$key] = ['variableValue' => $value];
            else {
                // Unsupported host values keep ordinary getter behaviour without memoization.
                if (self::supported($value)) $this->memo[$key] = ['variableValue' => Helpers::copyValue($value)];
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

    /**
     * Whether what a memo key read is unchanged after its read was evaluated, so the answer
     * may be kept: no datafile, context or other state was set meanwhile. Arrays are values,
     * so a context of arrays cannot change and is not walked again. One holding an object that
     * can change in place, such as a stdClass, is.
     *
     * @param array<string, mixed> $identity
     * @param array<string, mixed>|null $requester
     * @param array<string, mixed> $options
     */
    private function unchanged(string $key, ?string $state, bool $mutable, array $identity, ?array $requester, array $options): bool
    {
        $now = $this->state($options);
        if (!$mutable) return $state === $now;
        return $key === $this->fingerprint($identity, $requester, $options, $now);
    }

    /**
     * The instance's and the child's state changes so far, such as a new datafile or context,
     * which the memo key holds and which must not change while a remembered read is evaluated.
     */
    private function state(array $options): string
    {
        $generation = isset($options['__featurevisorGeneration']) ? $options['__featurevisorGeneration']() : null;
        $childGeneration = isset($options['__featurevisorChildGeneration']) ? $options['__featurevisorChildGeneration']() : null;
        return $generation.'/'.$childGeneration;
    }

    private function fingerprint(array $identity, ?array $requester, array $options, string $state): ?string
    {
        try {
            foreach (['__featurevisorStickyFeaturesSource', '__featurevisorStickyVariablesSource'] as $field) {
                if (isset($options[$field])) {
                    $source = $options[$field];
                    $this->stickySources[spl_object_id($source)] = $source;
                }
            }
            // A context of plain values is named by its position in the session, any other is read.
            $context = $options['context'] ?? null;
            $position = is_array($context) ? $this->contextPosition($context) : null;
            $this->remaining = self::MEMO_VALUES_LIMIT;
            $this->mutable = false;
            return $state.($position !== null ? '#'.$position : '@').$this->key([
                $identity, $requester, $options['dependencyPurpose'] ?? 'condition', $position !== null ? null : $context,
                isset($options['__featurevisorStickyFeaturesSource'])
                    ? spl_object_id($options['__featurevisorStickyFeaturesSource']) : ($options['stickyFeatures'] ?? null),
                isset($options['__featurevisorStickyVariablesSource'])
                    ? spl_object_id($options['__featurevisorStickyVariablesSource']) : ($options['stickyVariables'] ?? null),
            ], 0, []);
        } catch (\Throwable $error) {
            return null;
        }
    }

    /**
     * The context's position among those the session names, or null for one it reads instead.
     *
     * @param array<mixed> $context
     */
    private function contextPosition(array $context): ?int
    {
        foreach ($this->contexts as $position => $seen) {
            if ($seen[0] === $context) return $seen[1] ? $position : null;
        }
        if (count($this->contexts) >= self::CONTEXTS_LIMIT) return null;
        $this->remaining = self::MEMO_VALUES_LIMIT;
        $plain = $this->plain($context, 0);
        $this->contexts[] = [$context, $plain];
        return $plain ? count($this->contexts) - 1 : null;
    }

    /**
     * Whether an array holds plain values only: no object, resource or float zero, read within
     * the bound and no deeper than 64.
     *
     * @param array<mixed> $value
     */
    private function plain(array $value, int $depth): bool
    {
        if ($depth > 64) return false;
        $this->remaining -= \count($value);
        if ($this->remaining < 0) return false;
        // Qualified, so each check compiles to one instruction rather than a call.
        foreach ($value as $item) {
            if (\is_string($item) || \is_int($item) || \is_bool($item) || $item === null || (\is_float($item) && $item != 0.0)) continue;
            if (!\is_array($item) || !$this->plain($item, $depth + 1)) return false;
        }
        return true;
    }

    /**
     * A value as text that tells apart every value the conditions tell apart: lists in order,
     * maps and objects by key in any order, strings by length and bytes, integers from floats,
     * floats exactly, -0.0, NaN and the infinities included, dates by what they hold, their
     * class and time zone, and enum cases as themselves. A key such as "1" is the integer 1 in
     * a PHP array, as the conditions read it too. Any other object bypasses the memo, never
     * colliding through its text, and so does a value past MEMO_VALUES_LIMIT or nested deeper
     * than 64.
     *
     * @param mixed $value
     * @param array<int, int> $ancestors The ids of the objects around the value.
     */
    private function key($value, int $depth, array $ancestors): string
    {
        if (is_string($value)) return 's'.strlen($value).':'.$value;
        if (is_int($value)) return 'i'.$value.';';
        if ($value === null) return 'n';
        if (is_bool($value)) return $value ? 't' : 'f';
        // Exactly, so 0.1 + 0.2 is not 0.3, and -0.0, NaN and the infinities are each their own.
        // Before PHP 8.4, sprintf writes -INF as INF, so the values that are not finite are named.
        if (is_float($value)) {
            // h rather than g, so the locale's decimal separator never reaches the key.
            if (is_finite($value)) return 'd'.sprintf('%.17h', $value).';';
            return is_nan($value) ? 'dNaN;' : ($value > 0 ? 'dINF;' : 'd-INF;');
        }
        // PHP arrays can contain references to themselves without an object id.
        // A conservative bound skips such host inputs rather than recursing forever.
        if ($depth > 64) throw new \RuntimeException('Unsupported recursive context');
        if (is_array($value)) {
            $this->remaining -= count($value);
            if ($this->remaining < 0) throw new \OverflowException('Context too large to remember');
            if (!Internal\Normalize::isList($value)) {
                ksort($value, SORT_STRING);
                $text = '{';
                foreach ($value as $name => $item) $text .= (is_int($name) ? 'i'.$name.';' : 's'.strlen($name).':'.$name).$this->key($item, $depth + 1, $ancestors);
                return $text.'}';
            }
            $text = '[';
            foreach ($value as $item) $text .= $this->key($item, $depth + 1, $ancestors);
            return $text.']';
        }
        if ($value instanceof \stdClass) {
            $id = spl_object_id($value);
            if (in_array($id, $ancestors, true)) throw new \RuntimeException('Circular context');
            $properties = get_object_vars($value);
            $this->remaining -= count($properties);
            if ($this->remaining < 0) throw new \OverflowException('Context too large to remember');
            ksort($properties, SORT_STRING);
            $ancestors[] = $id;
            $this->mutable = true;
            $text = '(';
            foreach ($properties as $name => $item) $text .= 's'.strlen((string) $name).':'.$name.$this->key($item, $depth + 1, $ancestors);
            return $text.')';
        }
        if ($value instanceof \DateTimeInterface) {
            if (!$value instanceof \DateTimeImmutable) $this->mutable = true;
            return 'D'.get_class($value).'|'.$value->format('Y-m-d\\TH:i:s.uP e').';';
        }
        // An enum's case is one object for the life of the process, so it is its own key.
        if (is_a($value, 'UnitEnum')) return 'E'.get_class($value).'#'.spl_object_id($value).';';
        throw new \RuntimeException('Unsupported context');
    }

    /**
     * Whether a result is plain JSON that can be kept and handed out again as a copy: no
     * object but stdClass, no resource, no float that is not finite, no loop, no deeper than 64.
     * It walks the value without building anything.
     *
     * @param mixed $value
     * @param array<int, int> $ancestors The ids of the objects around the value.
     */
    private static function supported($value, array $ancestors = [], int $depth = 0): bool
    {
        if (is_array($value)) {
            if ($depth > 64) return false;
            foreach ($value as $item) {
                if (!is_scalar($item) && $item !== null && !self::supported($item, $ancestors, $depth + 1)) return false;
            }
            return true;
        }
        if ($value instanceof \stdClass) {
            if ($depth > 64) return false;
            $id = spl_object_id($value);
            if (in_array($id, $ancestors, true)) return false;
            $ancestors[] = $id;
            foreach (get_object_vars($value) as $item) {
                if (!is_scalar($item) && $item !== null && !self::supported($item, $ancestors, $depth + 1)) return false;
            }
            return true;
        }
        return $value === null || (is_scalar($value) && (!is_float($value) || is_finite($value)));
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
        return self::supported($minimal) ? $minimal : null;
    }
}
