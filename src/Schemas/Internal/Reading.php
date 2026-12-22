<?php

namespace Featurevisor\Schemas\Internal;

use Closure;

/**
 * Reads a value as a schema's rules see it, which is also what a form sends:
 *
 * - a field that is `excluded` is not there,
 * - a field whose node says `blank: absent` is not there when it holds null, NaN, or text that is
 *   empty or all white space,
 * - text whose node says `trim: true` has no white space around it,
 * - a field of a variant that the value does not say it is is not there.
 *
 * Only a field can be absent, so the value itself and a list's items never are. What nothing changes
 * is shared with the value given, which is never changed. Under a `oneOf`, a value is read as the one
 * branch that takes its kind says, and is left as given where several take it, until judging it says
 * which one did, for `settled`.
 *
 * A node's mutations match the value as it is read, and can change how it is read, so the two are
 * settled together: each round reads the value given under the mutations that matched the round
 * before, until the same ones match. Lint refuses a field whose exclusion depends on itself, which is
 * all that could keep them from settling, and one round per mutation is then enough.
 *
 * One belongs to one validation or one view.
 *
 * @internal
 */
final class Reading
{
    /** @var Closure(mixed, mixed): mixed */
    private Closure $adjust;
    private Store $resolver;
    /**
     * A value that nests through references is read once for each schema it meets, however many rounds
     * the nodes around it take. By the object's id, holding the object so the id stays its own.
     *
     * @var array<int, array{0: object, 1: array<int, array{0: object, 1: mixed}>}>
     */
    private array $known = [];
    /**
     * By the `oneOf` and the value, the branch that took it and how that branch read it, and the value
     * itself, so the id that names it stays its own.
     *
     * @var array<int, array<string, array{0: mixed, 1: mixed, 2: mixed}>>
     */
    private array $taken = [];
    /** Whether excluded fields, and those of variants the value is not, stay, so what is left out is only what holds no value, as a saved record is judged. */
    private bool $keepExcluded;
    private bool $differs = false;
    private bool $settling = false;

    public function __construct(Closure $adjust, Store $resolver, bool $keepExcluded = false)
    {
        $this->adjust = $adjust;
        $this->resolver = $resolver;
        $this->keepExcluded = $keepExcluded;
    }

    /** Whether a node is left out of its object, whatever its value is. */
    private static function isExcluded($node): bool
    {
        return $node instanceof \stdClass && Values::get($node, 'excluded') === true;
    }

    /** Whether a node's own keywords change how a value is read. */
    private static function readsDifferently(\stdClass $node): bool
    {
        return Values::has($node, 'excluded') || Values::get($node, 'blank') === 'absent' || Values::get($node, 'trim') === true;
    }

    /** Whether two values are the same one, for what is read and what was given. */
    private static function identical($first, $second): bool
    {
        return $first === $second || (is_float($first) && is_float($second) && is_nan($first) && is_nan($second));
    }

    /**
     * Whether a value is read otherwise than as given anywhere under a node, or can be once a mutation
     * matches, so a schema that never does costs nothing more.
     *
     * @param mixed $node
     */
    public static function readsInput($node, Store $resolver): bool
    {
        $holds = static function ($value, int $depth = 0) use (&$holds): bool {
            if ($depth > Engine::MAX_REFERENCE_DEPTH) return false;
            if (is_array($value)) {
                foreach ($value as $item) {
                    if ($holds($item, $depth + 1)) return true;
                }
                return false;
            }
            if (!$value instanceof \stdClass) return false;
            if (self::readsDifferently($value)) return true;
            foreach (get_object_vars($value) as $item) {
                if ($holds($item, $depth + 1)) return true;
            }
            return false;
        };
        return Views::someNode($node, $resolver, static function (\stdClass $each) use ($holds, $resolver): bool {
            if (self::readsDifferently($each) || self::hasObjectField($each, $resolver) || Variants::of($each, $resolver) !== null) return true;
            foreach (Views::writesOf($each, $resolver) as $write) {
                if ($holds($write['written']['part'])) return true;
            }
            return false;
        });
    }

    /**
     * The value as a node's rules see it, sharing what it leaves unchanged.
     *
     * @param mixed $node
     * @param mixed $value
     * @return mixed
     */
    public function read($node, $value)
    {
        if ($value === [] && $node instanceof \stdClass) $value = $this->objectWhereWanted($node, $value);
        return $this->readAt($node, $value, 0, 0);
    }

    /**
     * Reads a value at a node. `depth` counts the references followed, and `hops` the steps taken since the
     * walk last went into the value, which a schema that is a variant of itself would take without end,
     * so past the same limit a value is left as it is.
     *
     * @param mixed $node
     * @param mixed $value
     * @return mixed
     */
    private function readAt($node, $value, int $depth, int $hops)
    {
        if ($value === null || $value === Values::absent() || $hops > Engine::MAX_REFERENCE_DEPTH) return $value;
        $mutations = $node instanceof \stdClass ? ($node->mutations ?? null) : null;
        $rounds = is_array($mutations) && Values::isList($mutations) ? count($mutations) : 0;
        // Without mutations, a node is the rules it holds.
        if ($rounds === 0) return $this->under($node, $value, $depth, $hops);
        $adjust = $this->adjust;
        // It was read before it was judged, so the mutations that match it now are those that did.
        if ($this->settling) return $this->under($adjust($node, $value), $value, $depth, $hops);
        $rules = $adjust($node, $value);
        for ($round = 0; $round < $rounds; $round++) {
            $found = $this->under($rules, $value, $depth, $hops);
            if ($found === $value || self::identical($found, $value)) return $found;
            $next = $adjust($node, $found);
            if ($next === $rules) return $found;
            $rules = $next;
        }
        return $this->under($rules, $value, $depth, $hops);
    }

    private function follow(\stdClass $reference, $value, int $depth, int $hops)
    {
        $target = Engine::referenceOf($reference, $this->resolver);
        // Validating fails closed at the same depth, so nothing past it needs reading.
        if ($target === null || $depth >= Engine::MAX_REFERENCE_DEPTH) return $value;
        if (!$value instanceof \stdClass) return $this->readAt($target, $value, $depth + 1, $hops + 1);
        $id = spl_object_id($value);
        $targetId = spl_object_id($target);
        if (isset($this->known[$id][1][$targetId])) return $this->known[$id][1][$targetId][1];
        $found = $this->readAt($target, $value, $depth + 1, $hops + 1);
        $this->known[$id] ??= [$value, []];
        $this->known[$id][1][$targetId] = [$target, $found];
        return $found;
    }

    /** Whether a node has a field that holds an object, which is absent when it is left with no values. */
    private static function hasObjectField(\stdClass $node, Store $resolver): bool
    {
        $properties = $node->properties ?? null;
        if (!$properties instanceof \stdClass) return false;
        foreach (get_object_vars($properties) as $field) {
            if (Derived::holdsObject($field, $resolver)) return true;
        }
        return false;
    }

    /**
     * An empty PHP array as an empty object where a node wants one, since associative JSON decoding gives `{}` as
     * `[]`. A list stays a list.
     *
     * @return mixed
     */
    private function objectWhereWanted(\stdClass $node, array $empty)
    {
        return Derived::wantsObject($node, $this->resolver) ? new \stdClass() : $empty;
    }

    private function fieldsOf(\stdClass $node, \stdClass $value, int $depth)
    {
        $properties = $node->properties ?? null;
        $additional = $node->additionalProperties ?? null;
        $copy = null;
        $empty = null;
        foreach (get_object_vars($value) as $key => $given) {
            $key = (string) $key;
            if ($properties instanceof \stdClass) {
                $field = $properties->{$key} ?? null;
                if ($field === null && !property_exists($properties, $key)) $field = $additional;
            } else {
                $field = $additional;
            }
            if (!$field instanceof \stdClass) continue;
            $absent = (!$this->keepExcluded && ($field->excluded ?? null) === true)
                || (Values::isBlank($given) && Values::get(Engine::resolveNode($field, $this->resolver), 'blank') === 'absent');
            if (!$absent && ($given === null || is_scalar($given))
                && ((!isset($field->schema) && !isset($field->oneOf) && !isset($field->mutations)) || !$this->resolver->readsBehind($field))) {
                // Text, a number or a boolean with nothing behind its node that reads otherwise is read as given, or trimmed.
                if (!is_string($given) || ($field->trim ?? null) !== true) continue;
                $found = Values::trim($given);
            } else {
                $found = $absent ? null : $this->readAt($field, $given, $depth, 0);
            }
            if (!$absent && $found === []) $found = $this->objectWhereWanted($field, $found);
            // An optional object left with no values, as a form's untouched group is, is not there.
            if (!$absent && $properties instanceof \stdClass && property_exists($properties, $key) && $found instanceof \stdClass && get_object_vars($found) === [] && Derived::holdsObject($field, $this->resolver)) {
                $empty[] = $key;
            }
            if (!$absent && ($found === $given || self::identical($found, $given))) continue;
            $copy ??= clone $value;
            if ($absent) unset($copy->{$key});
            else $copy->{$key} = $found;
        }
        $untouched = $empty === null ? [] : self::notAskedFor($node, $copy ?? $value, $empty);
        if ($untouched !== []) {
            $copy ??= clone $value;
            foreach ($untouched as $key) unset($copy->{$key});
        }
        return $copy ?? $value;
    }

    /**
     * Of an object's keys whose own object holds nothing, as a form's untouched group does, those that nothing asks
     * for, which are not there. One that is asked for is there, and so can bring others in turn.
     *
     * @param array<int, string> $empty
     * @return array<int, string>
     */
    private static function notAskedFor(\stdClass $node, \stdClass $value, array $empty): array
    {
        $held = clone $value;
        foreach ($empty as $key) unset($held->{$key});
        $left = $empty;
        do {
            $before = count($left);
            $required = Engine::requiredKeys($node, $held);
            $rest = [];
            foreach ($left as $key) {
                if (array_key_exists($key, $required)) $held->{$key} = $value->{$key};
                else $rest[] = $key;
            }
            $left = $rest;
        } while ($left !== [] && count($left) < $before);
        return $left;
    }

    /**
     * @param mixed $rules
     * @param mixed $value
     * @return mixed
     */
    private function under($rules, $value, int $depth, int $hops)
    {
        if (!$rules instanceof \stdClass) return $value;
        if (is_string($rules->schema ?? null)) return $this->follow($rules, $value, $depth, $hops);
        $branches = $rules->oneOf ?? null;
        if (is_array($branches) && Values::isList($branches)) {
            $variant = Variants::variantFor($rules, $value, $this->resolver);
            if ($variant !== null) {
                // Fields of a variant the value is not are left over from another choice, as an excluded one is.
                $stray = $this->keepExcluded ? [] : Variants::strayFields($rules, $value, $this->resolver);
                $own = $value;
                if ($stray !== []) {
                    $own = clone $value;
                    foreach ($stray as $key) unset($own->{$key});
                }
                return $this->readAt($variant, $own, $depth, $hops + 1);
            }
            $branch = Engine::soleBranch($rules, $value, $this->resolver);
            if ($branch !== null) return $this->readAt($branch, $value, $depth, $hops + 1);
            $took = $this->settling ? ($this->taken[spl_object_id($rules)][Values::nameOf($value)] ?? null) : null;
            return $took !== null ? $this->readAt($took[0], $took[1], $depth, $hops + 1) : $value;
        }
        if (is_string($value)) return ($rules->trim ?? null) === true ? Values::trim($value) : $value;
        if (is_array($value)) {
            $items = Values::get($rules, 'items');
            if (!$items instanceof \stdClass || !Values::isList($value)) return $value;
            $read = [];
            $changed = false;
            foreach ($value as $item) {
                $found = $this->readAt($items, $item, $depth, 0);
                if ($found === []) $found = $this->objectWhereWanted($items, $found);
                $changed = $changed || !self::identical($found, $item);
                $read[] = $found;
            }
            return $changed ? $read : $value;
        }
        return $value instanceof \stdClass ? $this->fieldsOf($rules, $value, $depth) : $value;
    }

    /**
     * Whether the field at a path from a node, or one it sits in, is excluded, for a value already read.
     *
     * @param mixed $node
     * @param array<int, string> $path
     * @param mixed $value
     */
    public function excludes($node, array $path, $value): bool
    {
        $adjust = $this->adjust;
        $current = $node;
        $at = $value;
        foreach ($path as $part) {
            $rules = $adjust($current, $at);
            for ($depth = 0; $depth < Engine::MAX_REFERENCE_DEPTH && $rules instanceof \stdClass && is_string(Values::get($rules, 'schema')); $depth++) {
                $rules = $adjust(Engine::referenceOf($rules, $this->resolver), $at);
            }
            $properties = Values::get(Engine::resolveNode($rules, $this->resolver, $at), 'properties');
            $current = Values::get($properties, $part);
            // Neither an excluded field applies, nor one of a variant the value does not say it is.
            if (self::isExcluded($current)) return true;
            if ($current === null && $rules instanceof \stdClass && Variants::ofVariant($rules, $part, $this->resolver)) return true;
            $at = Values::child($at, $part);
        }
        return false;
    }

    /**
     * Notes the branch that took a value under a `oneOf` its kind could not choose from, and the value
     * as that branch read it.
     *
     * @param mixed $value
     * @param mixed $branch
     * @param mixed $read
     */
    public function took(\stdClass $node, $value, $branch, $read): void
    {
        $this->differs = $this->differs || !self::identical($read, $value);
        $this->taken[spl_object_id($node)][Values::nameOf($value)] = [$branch, $read, $value];
    }

    /**
     * What validating answers with: a value already read and judged, with each branch noted reading its part.
     *
     * @param mixed $node
     * @param mixed $value
     * @return mixed
     */
    public function settled($node, $value)
    {
        if (!$this->differs) return $value;
        $this->known = [];
        $this->settling = true;
        $found = $this->readAt($node, $value, 0, 0);
        $this->settling = false;
        $this->known = [];
        return $found;
    }
}
