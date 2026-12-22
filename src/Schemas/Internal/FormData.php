<?php

namespace Featurevisor\Schemas\Internal;

use Closure;
use Featurevisor\Schemas\RenderAs;

/**
 * Reads form data by a schema's types: names such as `address.city` or `items[0].name` nest, a name given
 * several times fills an array field, an empty string is absent, or null for a nullable field, numbers
 * and booleans are read from their text, and names the schema does not describe are left out. So is a
 * name with an index no smaller than the number of entries, and one that would leave the lists more gaps
 * than that number, since no form sends either.
 *
 * @internal
 */
final class FormData
{
    /** How many steps a name can have. */
    private const MAX_STEPS = 256;
    private const INTEGER = '/\A[+-]?\d+\z/';
    private const NUMBER = '/\A[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?\z/';

    /**
     * The names and texts of a urlencoded body, as a browser posts them, in order and as posted. PHP's
     * `$_POST` would turn `a.b` into `a_b` and `a[0][b]` into nested arrays before anyone saw them.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function parseBody(string $body): array
    {
        $entries = [];
        foreach (explode('&', $body) as $pair) {
            if ($pair === '') continue;
            $at = strpos($pair, '=');
            $entries[] = $at === false
                ? [self::clean(urldecode($pair)), '']
                : [self::clean(urldecode(substr($pair, 0, $at))), self::clean(urldecode(substr($pair, $at + 1)))];
        }
        return $entries;
    }

    /**
     * The names and texts of the array a framework hands over, such as `$_POST`: a name holds text, or a list of
     * texts for a name given several times, and a map inside it is names under it, so `['a' => ['b' => '1']]` is
     * `a.b`. Numbers and booleans are read as their text, and null as an empty text.
     *
     * @param array<int|string, mixed> $data
     * @return array<int, array{0: string, 1: string}>
     */
    public static function fromMap(array $data, string $prefix = '', int $depth = 0): array
    {
        $entries = [];
        if ($depth > 32) return $entries;
        foreach ($data as $name => $value) {
            $name = $prefix === '' ? (string) $name : $prefix.'.'.$name;
            if (is_array($value) && Values::isList($value) && count(array_filter($value, 'is_array')) === 0) {
                foreach ($value as $item) $entries[] = [self::clean($name), self::clean(self::text($item))];
            } elseif (is_array($value)) {
                array_push($entries, ...self::fromMap($value, $name, $depth + 1));
            } else {
                $entries[] = [self::clean($name), self::clean(self::text($value))];
            }
        }
        return $entries;
    }

    /** @param mixed $value */
    private static function text($value): string
    {
        if (is_bool($value)) return $value ? 'true' : 'false';
        if ($value === null) return '';
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Text with each invalid UTF-8 sequence read as U+FFFD, one for each maximal bad part, as URLSearchParams reads
     * it in JavaScript, so what is read can always be written as JSON.
     */
    public static function clean(string $text): string
    {
        if (preg_match('//u', $text) === 1) return $text;
        return (string) preg_replace_callback(
            '/([\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|\xE0[\xA0-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]|\xED[\x80-\x9F]|\xF0[\x90-\xBF][\x80-\xBF]?|[\xF1-\xF3][\x80-\xBF]{1,2}|\xF4[\x80-\x8F][\x80-\xBF]?|[\x80-\xFF]/',
            static fn(array $match): string => ($match[1] ?? '') !== '' ? $match[1] : "\u{FFFD}",
            $text
        );
    }

    /** @param mixed $value */
    private static function kind($value): string
    {
        return is_bool($value) ? 'boolean' : (Values::isNumber($value) ? 'number' : (is_string($value) ? 'string' : 'object'));
    }

    /**
     * The one kind every listed value has, so `enum: [1, 2]` reads as a number, or null.
     *
     * @param array<int, mixed> $values
     */
    private static function listedType(array $values): ?string
    {
        $kinds = [];
        foreach ($values as $value) {
            if ($value !== null) $kinds[self::kind($value)] = true;
        }
        if (count($kinds) !== 1) return null;
        $kind = array_key_first($kinds);
        return $kind === 'number' || $kind === 'boolean' ? $kind : null;
    }

    /**
     * The kind several branches' texts are read as: the one they all have, or null where they differ.
     *
     * @param array<int, ?string> $kinds
     */
    private static function agreedKind(array $kinds): ?string
    {
        $first = $kinds[0];
        $same = true;
        $numbers = true;
        foreach ($kinds as $kind) {
            $same = $same && $kind === $first;
            $numbers = $numbers && ($kind === 'integer' || $kind === 'number');
        }
        if ($same) return $first === 'object' || $first === 'array' ? null : $first;
        return $numbers ? 'number' : null;
    }

    /**
     * The kind of value a field's text fills. A nullable field's is its other branch's, and that of a
     * `oneOf` of several, such as choices written as constants, is the kind they all have.
     *
     * @param mixed $node
     * @param array<int, \stdClass> $seen The nodes on the way, so a schema that comes back to itself stops.
     */
    private static function fieldType($node, Store $resolver, array $seen = []): ?string
    {
        $resolved = Engine::resolveNode($node, $resolver);
        if ($resolved === null || in_array($resolved, $seen, true)) return null;
        $type = Values::get($resolved, 'type');
        if (is_string($type)) return $type;
        $enum = Values::get($resolved, 'enum');
        if (Values::isList($enum)) return self::listedType($enum);
        if (Values::has($resolved, 'const')) return self::listedType([$resolved->const]);
        $branches = Values::get($resolved, 'oneOf');
        if (!Values::isList($branches)) return null;
        $inside = array_merge($seen, [$resolved]);
        $kinds = [];
        foreach ($branches as $branch) {
            $held = Engine::resolveNode($branch, $resolver);
            if ($held === null || (Values::has($held, 'const') && $held->const === null)) continue;
            $kinds[] = self::fieldType($held, $resolver, $inside);
        }
        if ($kinds === []) return null;
        return count($kinds) === 1 ? $kinds[0] : self::agreedKind($kinds);
    }

    /**
     * Text from a form, read by the type it fills. A number that a double cannot hold exactly, an
     * integer beyond a safe one included, stays the text it was, which its rules refuse, rather than
     * becoming another number.
     *
     * @return mixed
     */
    private static function readText(string $raw, ?string $type)
    {
        if ($type === 'integer' || $type === 'number') {
            $trimmed = Values::trim($raw);
            // An integer reads a sign and digits alone, so 55.000 or 1e3 stay text its type refuses.
            if (preg_match($type === 'integer' ? self::INTEGER : self::NUMBER, $trimmed) !== 1) return $raw;
            $number = (float) $trimmed;
            $whole = is_finite($number) && floor($number) === $number;
            $held = $type === 'integer' && $whole ? abs($number) <= 9007199254740991.0 : is_finite($number);
            if (!$held) return $raw;
            return $whole && abs($number) <= 9007199254740991.0 ? (int) $number : $number;
        }
        if ($type === 'boolean') {
            if ($raw === 'on' || $raw === 'true') return true;
            if ($raw === 'false') return false;
        }
        return $raw;
    }

    /**
     * Sets a value at a path, making the objects and lists on the way. With `$keep`, an existing value stays. A path
     * whose steps do not fit what is there, such as an index into an object, sets nothing.
     *
     * @param array<int, PathStep> $steps
     * @param mixed $value
     */
    private static function setAt(\stdClass $root, array $steps, $value, bool $keep = false): void
    {
        $absent = Values::absent();
        $holder = $root;
        $count = count($steps);
        foreach ($steps as $index => $step) {
            $last = $index === $count - 1;
            $next = $steps[$index + 1] ?? null;
            $make = static fn($existing) => $existing instanceof \stdClass || $existing instanceof Rows
                ? $existing
                : ($next !== null && ($next->kind === PathStep::INDEX || $next->kind === PathStep::ITEMS) ? new Rows() : new \stdClass());
            if ($holder instanceof Rows) {
                if ($step->kind === PathStep::ITEMS) {
                    $made = $last ? $value : $make(null);
                    $holder->added[] = $made;
                    if ($last) return;
                    $holder = $made;
                    continue;
                }
                if ($step->kind !== PathStep::INDEX) return;
                $at = (int) $step->index;
                $existing = array_key_exists($at, $holder->byIndex) ? $holder->byIndex[$at] : $absent;
                if ($last) {
                    if (!$keep || $existing === $absent) $holder->byIndex[$at] = $value;
                    return;
                }
                $holder = $holder->byIndex[$at] = $make($existing === $absent ? null : $existing);
                continue;
            }
            if ($step->kind !== PathStep::KEY) return;
            $name = (string) $step->key;
            $existing = Values::child($holder, $name);
            if ($last) {
                if (!$keep || $existing === $absent) $holder->{$name} = $value;
                return;
            }
            $made = $make($existing === $absent ? null : $existing);
            $holder->{$name} = $made;
            $holder = $made;
        }
    }

    /**
     * A value as it was read, with each list's rows numbered from 0 in index order, then those added.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function finish($value)
    {
        if ($value instanceof Rows) {
            $rows = [];
            ksort($value->byIndex);
            foreach ($value->byIndex as $row) $rows[] = self::finish($row);
            foreach ($value->added as $row) $rows[] = self::finish($row);
            return $rows;
        }
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $key => $item) $value->{(string) $key} = self::finish($item);
        }
        return $value;
    }

    /**
     * Keeps the row of objects an empty input sits in, so a row whose inputs were all empty is still posted.
     *
     * @param array<int, PathStep> $steps
     * @param Closure(array<int, PathStep>): ?object $find
     */
    private static function keepRow(\stdClass $root, array $steps, Closure $find, Store $resolver): void
    {
        for ($end = count($steps) - 1; $end >= 0; $end--) {
            if ($steps[$end]->kind !== PathStep::INDEX) continue;
            $row = array_slice($steps, 0, $end + 1);
            $located = $find($row);
            $rules = $located !== null ? Engine::resolveNode($located->node, $resolver) : null;
            // A row that can be null is the object of its other branch.
            if ($rules !== null && Derived::isObjectNode(Derived::nonNullBranch($rules, $resolver))) {
                self::setAt($root, $row, new \stdClass(), true);
                return;
            }
        }
    }

    /**
     * The rules a node has for a value: with the mutations that match it applied, through references, the variant the
     * value chooses and a nullable one's other branch, as validating walks them.
     *
     * @param mixed $node
     * @param mixed $value
     */
    private static function rulesFor($node, $value, Store $resolver, Closure $adjust): ?\stdClass
    {
        $current = $adjust($node, $value);
        for ($depth = 0; $depth <= Engine::MAX_REFERENCE_DEPTH; $depth++) {
            if (!$current instanceof \stdClass) return null;
            $next = is_string($current->schema ?? null)
                ? Engine::referenceOf($current, $resolver)
                : (Variants::variantFor($current, $value, $resolver) ?? Derived::nullableOf($current, $resolver, $value));
            if ($next === null) return $current;
            $current = $adjust($next, $value);
        }
        return null;
    }

    /**
     * Settles a value read from a form by its schema. An unchecked box reads as `false`, and a required list with
     * nothing chosen as `[]`, since neither sends anything. That holds at every depth, so a required object nothing
     * was sent for holds them too, unless it is one of the objects around it, as in a schema that references itself.
     * An optional object nothing was sent for stays absent, whatever it requires, as a form that never touched it
     * leaves it. `$above` names those objects: a schema by its hash, which a view's copies keep, and any other object
     * by itself.
     *
     * @param mixed $node
     * @param mixed $value
     * @param array<int, mixed> $above
     * @return mixed
     */
    private static function settle($node, $value, Store $resolver, Closure $adjust, array $above = [], bool $filling = false)
    {
        $rules = self::rulesFor($node, $value, $resolver, $adjust);
        if (is_array($value)) {
            $items = $rules !== null && Values::get($rules, 'type') === 'array' ? Values::get($rules, 'items') : null;
            return array_map(fn($row) => self::settle($items, $row, $resolver, $adjust, $above), $value);
        }
        $self = $rules === null ? null : (Values::get($rules, 'hash') ?? $rules);
        if (!$value instanceof \stdClass || $rules === null || ($filling && in_array($self, $above, true))) return $value;
        $inside = [...$above, $self];
        $properties = Values::get($rules, 'properties');
        $properties = $properties instanceof \stdClass ? $properties : new \stdClass();
        $required = Values::get($rules, 'required');
        $required = Values::isList($required) ? $required : [];
        foreach (Values::keys($value) as $key) {
            $child = Values::has($properties, $key) ? $properties->{$key} : Values::get($rules, 'additionalProperties');
            $value->{$key} = self::settle($child, $value->{$key}, $resolver, $adjust, $inside);
        }
        foreach (get_object_vars($properties) as $key => $field) {
            $key = (string) $key;
            if (Values::has($value, $key)) continue;
            $type = self::fieldType($field, $resolver);
            // Only a box reads unticked as false. A yes or no question nobody answered is missing.
            if (Derived::renderAs($field, $resolver) === RenderAs::BOOLEAN) {
                $value->{$key} = false;
            } elseif ($type === 'array' && in_array($key, $required, true)) {
                $value->{$key} = [];
            } elseif ($type === 'object' && in_array($key, $required, true)) {
                $filled = self::settle($field, new \stdClass(), $resolver, $adjust, $inside, true);
                if ($filled instanceof \stdClass && get_object_vars($filled) !== []) $value->{$key} = $filled;
            }
        }
        return $value;
    }

    /**
     * Where each row a reading kept sits once its list is numbered from 0, by the index it was posted under, so the
     * next reading finds each row's value.
     *
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    private static function placesOf($value): ?array
    {
        if ($value instanceof Rows) {
            $place = [];
            $at = [];
            ksort($value->byIndex);
            foreach ($value->byIndex as $index => $row) {
                $place[$index] = count($place);
                $inner = self::placesOf($row);
                if ($inner !== null) $at[$index] = $inner;
            }
            return ['rows' => ['place' => $place, 'at' => $at]];
        }
        if (!$value instanceof \stdClass) return null;
        $keys = [];
        foreach (get_object_vars($value) as $key => $item) {
            $inner = self::placesOf($item);
            if ($inner !== null) $keys[(string) $key] = $inner;
        }
        return $keys === [] ? null : ['keys' => $keys];
    }

    /**
     * A name's steps with each index as the place its row has in the last reading, whose rows are numbered from 0, so
     * the row's value is found. A row the last reading did not keep has no value, and reads as any row does.
     *
     * @param array<int, PathStep> $steps
     * @param array<string, mixed>|null $places
     * @return array<int, PathStep>
     */
    private static function placedSteps(array $steps, ?array $places): array
    {
        $at = $places;
        $placed = [];
        foreach ($steps as $step) {
            if ($step->kind === PathStep::KEY) {
                $at = $at !== null && isset($at['keys']) ? ($at['keys'][(string) $step->key] ?? null) : null;
                $placed[] = $step;
                continue;
            }
            if ($step->kind !== PathStep::INDEX) {
                $at = null;
                $placed[] = $step;
                continue;
            }
            $rows = $at['rows'] ?? null;
            $position = $rows['place'][$step->index] ?? null;
            $at = $rows !== null ? ($rows['at'][$step->index] ?? null) : null;
            if ($position === null) $placed[] = new PathStep(PathStep::ITEMS);
            else $placed[] = $position === $step->index ? $step : new PathStep(PathStep::INDEX, null, $position);
        }
        return $placed;
    }

    /**
     * Reads names and texts, in the order a browser posts them, by the types of the schema. Each name is found as
     * validating walks to it: every row and open value under the mutations its own value brings, and a variant's field
     * by the variant the value chooses.
     *
     * @param mixed $node
     * @param array<int, array{0: string, 1: string}> $entries
     * @param array{value: mixed, adjust: Closure, rows?: array<string, mixed>|null, read?: callable|null} $walk The last reading and how to find fields under it.
     * @return array{value: mixed, rows: array<string, mixed>|null}
     */
    public static function read($node, array $entries, Store $resolver, array $walk)
    {
        $result = new \stdClass();
        $adjust = $walk['adjust'];
        $rows = $walk['rows'] ?? null;
        $read = $walk['read'] ?? null;
        $follow = new Walk($walk['value'], 0, $adjust);
        $find = static function (array $steps) use ($resolver, $node, $rows, $follow, $read): ?object {
            $found = Store::locate($resolver, $node, self::placedSteps($steps, $rows), [], [], $follow);
            if ($found !== null && $read !== null && $found->node instanceof \stdClass && Keywords::readKeywords($found->node) !== []) {
                $found->node = Keywords::describeNode($found->node, $read, $found->around);
            }
            return $found;
        };
        foreach ($entries as [$name, $raw]) {
            $steps = Paths::parse($name);
            // A name takes at most 256 steps, a key that starts with NUL is one nothing can hold, and none reaches a prototype.
            if ($steps === [] || count($steps) > self::MAX_STEPS) continue;
            foreach ($steps as $step) {
                if ($step->kind === PathStep::KEY && ($step->key === '__proto__' || $step->key === 'prototype' || $step->key === 'constructor' || ($step->key !== '' && $step->key[0] === "\0"))) continue 2;
            }
            $field = $find($steps);
            if ($field === null) continue;

            if ($raw === '') {
                $last = $steps[count($steps) - 1];
                // Clearing a nullable field is how a form sets it to null.
                if (Derived::takesNull($field->node, $resolver) && self::fieldType($field->node, $resolver) !== 'array') self::setAt($result, $steps, null);
                // A list's item is a value, so an empty one keeps its place.
                elseif ($last->kind === PathStep::INDEX && !Derived::isObjectNode(Engine::resolveNode($field->node, $resolver))) self::setAt($result, $steps, '');
                else self::keepRow($result, $steps, $find, $resolver);
                continue;
            }

            $kind = self::fieldType($field->node, $resolver);
            // A name given several times, or written tags[], fills an array field.
            if ($kind === 'array' && $steps[count($steps) - 1]->kind !== PathStep::ITEMS) {
                $steps[] = new PathStep(PathStep::ITEMS);
                $field = $find($steps);
                if ($field === null) continue;
                $kind = self::fieldType($field->node, $resolver);
            }
            self::setAt($result, $steps, self::readText($raw, $kind));
        }
        $places = self::placesOf($result);
        return ['value' => self::settle($node, self::finish($result), $resolver, $adjust), 'rows' => $places];
    }
}
