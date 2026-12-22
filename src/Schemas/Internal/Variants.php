<?php

namespace Featurevisor\Schemas\Internal;

/**
 * A `oneOf` whose branches are objects told apart by one field, which holds another constant in each,
 * read as one object for a value: the fields they share and those of the branch the value says it is.
 *
 * @internal
 */
final class Variants
{
    /**
     * What each `oneOf` node led to, the variants found in it and the objects made from them, kept until
     * a reference leads to another schema.
     *
     * @var \WeakMap<\stdClass, array<string, mixed>>|null
     */
    private static ?\WeakMap $known = null;

    private static function fieldsOf(\stdClass $node): \stdClass
    {
        $properties = Values::get($node, 'properties');
        return $properties instanceof \stdClass ? $properties : new \stdClass();
    }

    /**
     * The constant a branch's field holds, or the absent marker for a field that holds no one text,
     * number or boolean.
     *
     * @return mixed
     */
    private static function constantAt(\stdClass $branch, string $key, Store $resolver)
    {
        $fields = self::fieldsOf($branch);
        $field = Values::has($fields, $key) ? Engine::followNode($fields->{$key}, $resolver) : null;
        $value = Values::has($field, 'const') ? $field->const : null;
        return is_string($value) || is_bool($value) || Values::isNumber($value) ? $value : Values::absent();
    }

    /**
     * @param array<int, \stdClass|null> $nodes
     * @return array{key: string, branches: array<int, array{node: \stdClass, value: mixed}>}|null
     */
    private static function find(array $nodes, Store $resolver): ?array
    {
        $branches = [];
        foreach ($nodes as $node) {
            if (!$node instanceof \stdClass || !Values::get($node, 'properties') instanceof \stdClass) continue;
            if (Values::has($node, 'type') && $node->type !== 'object') continue;
            $branches[] = $node;
        }
        if (count($branches) < 2 || count($branches) !== count($nodes)) return null;
        // In name order, so every SDK finds the same one. Lint refuses a second.
        $names = Values::keys(self::fieldsOf($branches[0]));
        sort($names, SORT_STRING);
        foreach ($names as $key) {
            $values = array_map(fn(\stdClass $branch) => self::constantAt($branch, $key, $resolver), $branches);
            $distinct = true;
            foreach ($values as $index => $value) {
                if ($value === Values::absent()) $distinct = false;
                for ($earlier = 0; $distinct && $earlier < $index; $earlier++) {
                    if (Values::sameScalar($values[$earlier], $value)) $distinct = false;
                }
                if (!$distinct) break;
            }
            if ($distinct) {
                $found = [];
                foreach ($branches as $index => $node) $found[] = ['node' => $node, 'value' => $values[$index]];
                return ['key' => $key, 'branches' => $found];
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    private static function knownOf(\stdClass $node, Store $resolver): ?array
    {
        $branches = Values::get($node, 'oneOf');
        if (!Values::isList($branches)) return null;
        self::$known ??= new \WeakMap();
        $entry = self::$known[$node] ?? null;
        // Asked on every validation of the node, so branches written in place are followed once.
        if ($entry !== null && $entry['fixed']) return $entry;
        $nodes = array_map(static fn($branch): ?\stdClass => Engine::followNode($branch, $resolver), $branches);
        // A branch that is the node itself would be a variant of itself without end, which lint refuses.
        if (in_array($node, $nodes, true)) return null;
        // A field's reference can lead elsewhere under the same branches, once another datafile is in.
        $at = [spl_object_id($resolver), $resolver->generation()];
        if ($entry === null || $entry['nodes'] !== $nodes || $entry['at'] !== $at) {
            $fixed = true;
            foreach ($branches as $branch) {
                $fixed = $fixed && !is_string(Values::get($branch, 'schema'));
                foreach (get_object_vars(self::fieldsOf($branch instanceof \stdClass ? $branch : new \stdClass())) as $field) {
                    $fixed = $fixed && !is_string(Values::get($field, 'schema'));
                }
            }
            $entry = ['nodes' => $nodes, 'at' => $at, 'found' => self::find($nodes, $resolver), 'settled' => [], 'fixed' => $fixed];
            self::$known[$node] = $entry;
        }
        return $entry;
    }

    /**
     * The variants a node has, or null for one that has none.
     *
     * @return array{key: string, branches: array<int, array{node: \stdClass, value: mixed}>}|null
     */
    public static function of(\stdClass $node, Store $resolver): ?array
    {
        $entry = self::knownOf($node, $resolver);
        return $entry === null ? null : $entry['found'];
    }

    /**
     * The branch a value says it is, or -1 while its field is missing or holds no branch's constant.
     *
     * @param array{key: string, branches: array<int, array{node: \stdClass, value: mixed}>} $variants
     * @param mixed $value
     */
    private static function chosen(array $variants, $value): int
    {
        $given = Values::child($value, $variants['key']);
        foreach ($variants['branches'] as $index => $branch) {
            if (Values::same($branch['value'], $given)) return $index;
        }
        return -1;
    }

    /**
     * The field that tells the variants apart, as a form offers it: a choice of every variant, with what
     * each branch's annotations say about it, under what the node itself says of the field beside its `oneOf`.
     *
     * @param array{key: string, branches: array<int, array{node: \stdClass, value: mixed}>} $variants
     * @return mixed
     */
    private static function choiceOf(\stdClass $node, array $variants, Store $resolver)
    {
        $key = $variants['key'];
        $shared = Values::get(Values::get($node, 'properties'), $key);
        if ($shared instanceof \stdClass && (Values::has($shared, 'schema') || Values::has($shared, 'enum'))) return $shared;
        $options = new \stdClass();
        foreach ($variants['branches'] as $index => $branch) {
            $said = Values::assign(Engine::annotationsOf($node->oneOf[$index], $resolver));
            unset($said->order);
            $value = $branch['value'];
            if (get_object_vars($said) !== []) $options->{is_string($value) ? $value : Values::stringify($value)} = $said;
        }
        $own = $shared instanceof \stdClass ? $shared : new \stdClass();
        // Followed, since a reference left in would lead to the first branch's constant for every branch.
        $first = Values::get(self::fieldsOf($variants['branches'][0]['node']), $key);
        $rules = Engine::followNode($first, $resolver);
        $messages = Values::assign(Values::get($rules, 'messages'), Values::get($first, 'messages'));
        $choice = Values::assign($rules, (object) ['messages' => $messages], $own, (object) [
            'enum' => array_map(static fn(array $branch) => $branch['value'], $variants['branches']),
            'annotations' => Values::assign((object) ['options' => $options], Values::get($own, 'annotations')),
        ]);
        unset($choice->const);
        return $choice;
    }

    /**
     * Two lists as one.
     *
     * @param mixed $first
     * @param mixed $second
     * @return array<int, mixed>
     */
    private static function listed($first, $second): array
    {
        return array_merge(Values::isList($first) ? $first : [], Values::isList($second) ? $second : []);
    }

    /**
     * A node with one of its branches, or none, as one object: the shared fields, then the branch's own.
     *
     * @param array{key: string, branches: array<int, array{node: \stdClass, value: mixed}>} $variants
     */
    private static function settle(\stdClass $node, array $variants, int $index, Store $resolver): \stdClass
    {
        $key = $variants['key'];
        $branch = $index === -1 ? new \stdClass() : $variants['branches'][$index]['node'];
        $maps = static fn(string $keyword): \stdClass => Values::assign(Values::get($node, $keyword), Values::get($branch, $keyword));
        $order = self::listed(Values::get(Values::get($node, 'annotations'), 'order'), Values::get(Values::get($branch, 'annotations'), 'order'));
        $required = self::listed([$key], self::listed(Values::get($node, 'required'), Values::get($branch, 'required')));
        $settled = new \stdClass();
        $settled->type = 'object';
        $settled->properties = Values::assign($maps('properties'), (object) [$key => self::choiceOf($node, $variants, $resolver)]);
        $settled->required = self::unique($required);
        $settled->annotations = Values::assign(Values::get($node, 'annotations'), $order !== [] ? (object) ['order' => $order] : null);
        // Nobody can say which keys are extra before a variant is chosen.
        $additional = $index === -1 ? true : (Values::get($branch, 'additionalProperties') ?? Values::get($node, 'additionalProperties'));
        if ($additional !== null) $settled->additionalProperties = $additional;
        if (Values::get($node, 'dependentRequired') !== null || Values::get($branch, 'dependentRequired') !== null) {
            $settled->dependentRequired = $maps('dependentRequired');
        }
        // The node's own messages, mutations and issues apply around its variants, and a branch's inside it.
        foreach (['oneOf', 'messages', 'issues'] as $keyword) {
            if (Values::has($branch, $keyword)) $settled->{$keyword} = $branch->{$keyword};
        }
        $mutations = Values::get($branch, 'mutations');
        if (Values::isList($mutations)) {
            $shared = self::listed([$key], Values::get($node, 'required'));
            $settled->mutations = array_map(static function ($mutation) use ($node, $shared) {
                if (!$mutation instanceof \stdClass) return $mutation;
                $copy = clone $mutation;
                $operations = Values::get($mutation, 'operations');
                if (Values::isList($operations)) {
                    $copy->operations = array_map(static fn($each) => self::beside($each, $node, $shared), $operations);
                }
                return $copy;
            }, $mutations);
        }
        return $settled;
    }

    /**
     * A list without repeats, the first of each kept.
     *
     * @param array<int, mixed> $list
     * @return array<int, mixed>
     */
    private static function unique(array $list): array
    {
        $kept = [];
        foreach ($list as $item) {
            if (!in_array($item, $kept, true)) $kept[] = $item;
        }
        return $kept;
    }

    /**
     * A branch's operation on the variant it is part of. One that sets or removes a whole list or map of
     * the branch's, such as its `required`, leaves what the node shares in place, and says which keys are its own.
     *
     * @param mixed $operation
     * @param array<int, mixed> $required
     * @return mixed
     */
    private static function beside($operation, \stdClass $node, array $required)
    {
        if (!$operation instanceof \stdClass) return $operation;
        $op = Values::get($operation, 'op');
        $path = Values::get($operation, 'path');
        $value = Values::get($operation, 'value');
        if (!Values::isList($path) || count($path) !== 1 || ($op !== 'set' && $op !== 'remove')) return $operation;
        $keyword = $path[0];
        if ($keyword === 'required') {
            return (object) ['op' => 'set', 'path' => $path, 'value' => array_merge($required, Values::isList($value) ? $value : []), 'own' => Values::isList($value) ? $value : []];
        }
        if ($keyword === 'properties' || $keyword === 'dependentRequired') {
            return (object) ['op' => 'set', 'path' => $path, 'value' => Values::assign(Values::get($node, $keyword), $value), 'own' => Values::keys($value)];
        }
        return $operation;
    }

    /**
     * A node with variants as one object for a value: its shared fields with those of the variant the
     * value says it is, and with none of any variant before it says. Null for a node without variants.
     * The same object each time, so what is compiled from it is kept.
     *
     * @param mixed $value
     */
    public static function variantFor(\stdClass $node, $value, Store $resolver): ?\stdClass
    {
        $entry = self::knownOf($node, $resolver);
        if ($entry === null || $entry['found'] === null) return null;
        return self::settledAt($node, $entry, self::chosen($entry['found'], $value), $resolver);
    }

    /** The first variant that has a field the variants do not share, for a path no value has chosen one for. */
    public static function variantWith(\stdClass $node, string $key, Store $resolver): ?\stdClass
    {
        $entry = self::knownOf($node, $resolver);
        if ($entry === null || $entry['found'] === null) return null;
        $index = -1;
        foreach ($entry['found']['branches'] as $at => $branch) {
            if (Values::has(self::fieldsOf($branch['node']), $key)) {
                $index = $at;
                break;
            }
        }
        return self::settledAt($node, $entry, $index, $resolver);
    }

    /** @var \WeakMap<\stdClass, true>|null The nodes of variants no value has chosen yet, which take any key only until one is chosen. */
    private static ?\WeakMap $unchosen = null;

    /**
     * Whether a node is a variant no value has chosen, whose `additionalProperties` says only that nobody can tell an
     * extra key yet, not that any key is a field.
     */
    public static function isUnchosen(\stdClass $node): bool
    {
        return self::$unchosen !== null && isset(self::$unchosen[$node]);
    }

    /** @param array<string, mixed> $entry */
    private static function settledAt(\stdClass $node, array $entry, int $index, Store $resolver): \stdClass
    {
        if (!isset($entry['settled'][$index])) {
            $entry['settled'][$index] = self::settle($node, $entry['found'], $index, $resolver);
            self::$known[$node] = $entry;
            if ($index === -1) {
                self::$unchosen ??= new \WeakMap();
                self::$unchosen[$entry['settled'][$index]] = true;
            }
        }
        return $entry['settled'][$index];
    }

    /** Whether a field belongs to one of a node's variants, rather than to them all. */
    public static function ofVariant(\stdClass $node, string $key, Store $resolver): bool
    {
        $variants = self::of($node, $resolver);
        if ($variants === null) return false;
        foreach ($variants['branches'] as $branch) {
            if (Values::has(self::fieldsOf($branch['node']), $key)) return true;
        }
        return false;
    }

    /**
     * The fields a value holds that belong only to variants it is not, such as a card's on a bank transfer.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    public static function strayFields(\stdClass $node, $value, Store $resolver): array
    {
        if (!$value instanceof \stdClass || self::of($node, $resolver) === null) return [];
        $own = self::fieldsOf(self::variantFor($node, $value, $resolver));
        $stray = [];
        foreach (Values::keys($value) as $key) {
            if (!Values::has($own, $key) && self::ofVariant($node, $key, $resolver)) $stray[] = $key;
        }
        return $stray;
    }
}
