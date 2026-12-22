<?php

namespace Featurevisor\Schemas\Internal;

use Closure;
use Featurevisor\Mutations;
use Featurevisor\Schemas\SchemaIssue;

/**
 * Compiles schema nodes, as the datafile holds them, into validators: the port
 * of the JavaScript package's engine. A validator is a closure of the value,
 * the Run and the Position.
 *
 * A validator never holds the node it is kept for, since the store keeps it by
 * that node and would then never let the node go. Where one needs its node, it
 * holds a weak reference to it.
 *
 * @internal
 */
final class Engine
{
    /**
     * References a walk follows inside one another. Only a schema that references itself
     * without reading deeper into the value gets this far, so the walk fails closed there.
     */
    public const MAX_REFERENCE_DEPTH = 128;

    /**
     * Where a reference keeps what mutations of the nodes around it change for this use of the
     * schema. A mutated node alone has it, never a datafile. PHP forbids a name that starts with NUL.
     */
    public const OVERRIDES = "\x01overrides";

    /** Stands for a branch of a oneOf in a rule's path, since a value says which one it is, and a path does not. */
    private const ANY_BRANCH = -1;

    /** The mutations a node keeps for each combination that matched, and the validators of each, before the oldest are let go. */
    private const MUTATION_VARIANTS_LIMIT = 256;

    /**
     * Issues after which an object's issues could not trust the values they compare, format among them,
     * since the operators that read timestamps and versions cannot compare a value that is neither.
     */
    private const SHAPE_CODES = ['type', 'required', 'enum', 'const', 'additionalProperties', 'oneOf', 'schemaNotFound', 'format'];
    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    /**
     * The keys a delivered node may hold in this release: the keywords this package reads, and what sits
     * beside them. Datafiles carry no authoring keys, so any other key is a keyword from a newer release.
     */
    private const KNOWN_SET = ['type' => true, 'schema' => true, 'oneOf' => true, 'format' => true, 'enum' => true, 'const' => true, 'minimum' => true, 'maximum' => true, 'exclusiveMinimum' => true, 'exclusiveMaximum' => true,
        'multipleOf' => true, 'minLength' => true, 'maxLength' => true, 'pattern' => true, 'items' => true, 'minItems' => true, 'maxItems' => true, 'uniqueItems' => true, 'properties' => true,
        'required' => true, 'dependentRequired' => true, 'additionalProperties' => true, 'excluded' => true, 'blank' => true, 'trim' => true, 'messages' => true, 'annotations' => true,
        'mutations' => true, 'issues' => true, 'hash' => true, self::OVERRIDES => true];
    /** The keywords that hold a list, so anything else in one is from a newer release, such as a read. */
    private const LIST_KEYWORDS = ['required', 'oneOf', 'mutations', 'issues'];
    /** The values each keyword that says how a field is read can hold. */
    private const READING_KEYWORDS = ['excluded' => [true, false], 'trim' => [true, false], 'blank' => ['absent', 'value']];
    /** What sits beside a reference and belongs to the use, so a path to it stays there. */
    private const BESIDE_REFERENCE = ['schema', 'messages', 'annotations', 'excluded'];

    /**
     * Each reference's schema with its overrides, kept until the reference leads to another schema.
     *
     * @var \WeakMap<\stdClass, array{0: \stdClass, 1: \stdClass}>|null
     */
    private static ?\WeakMap $uses = null;

    /**
     * The rules a node has under each combination of its mutations, kept so a view's nodes are the same
     * objects for the same matches, and so their validators are kept too.
     *
     * @var \WeakMap<\stdClass, array<string, \stdClass>>|null
     */
    private static ?\WeakMap $mutated = null;

    /**
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     */
    public static function lookup(array $mpath = [], array $scopes = [], ?string $title = null, ?string $own = null): Lookup
    {
        return new Lookup($mpath, $scopes, $title, $own);
    }

    /** Where a key an object has no field for sits, worded by the object's messages, without a title of its own. */
    private static function untitled(Position $at, string $key): Position
    {
        return new Position([...$at->path, $key], self::lookup($at->lookup->mpath, $at->lookup->scopes));
    }

    private static function nothing(): Closure
    {
        return static function ($value, Run $run, Position $at): void {
        };
    }

    /** A way to get a node back that does not keep it from being let go. */
    private static function weak(\stdClass $node): Closure
    {
        $reference = \WeakReference::create($node);
        return static function () use ($reference): \stdClass {
            $held = $reference->get();
            if ($held === null) throw new \LogicException('A schema node was let go while its validator was in use');
            return $held;
        };
    }

    /**
     * Reports an issue where the position says: its path, and the lookup that words it.
     *
     * @param array<string, mixed> $params
     */
    public static function report(Run $run, Position $at, string $code, array $params, ?string $own = null): void
    {
        $run->failed = true;
        if (in_array($code, self::SHAPE_CODES, true)) $run->shapes[] = $at->path;
        if ($run->trial) return;
        if ($run->entries !== null) {
            if ($code === 'refine') $run->entries->add($at->path);
            return;
        }

        // The field's title, so a message can say {title} is required.
        $title = $at->lookup->title ?? $at->listTitle;
        if ($title !== null) $params['title'] = $title;
        // An open object's value's key, so a message can name which, never over a key of the issue's own.
        $valueKey = $at->valueKey();
        if ($valueKey !== null && !array_key_exists('key', $params)) $params['key'] = $valueKey;
        $message = Messages::choose($code, $params, $at, $run->sources, $own);
        $run->issues[] = new SchemaIssue($message, $at->path, $code, Values::native($params), $run->schema);
    }

    /**
     * Hands each issue from an index on to the instance's translator, the last step of its
     * wording, once mutations have named theirs, so a translator sees the mutation too.
     */
    public static function translate(Run $run, int $from = 0): void
    {
        if ($run->translate === null) return;
        for ($index = $from; $index < count($run->issues); $index++) {
            $issue = $run->issues[$index];
            $translated = ($run->translate)($issue, $run->sources->info);
            if (is_string($translated)) $run->issues[$index] = $issue->withMessage($translated);
        }
    }

    /**
     * Where a missing field's issue sits: at the field, worded by the messages for that field, with its title.
     *
     * @param array<int, string|int> $path
     * @param array<int, string> $mpath
     * @param array<int, Scope> $scopes
     * @param mixed $field
     */
    public static function missingField(array $path, array $mpath, array $scopes, $field, Store $resolver): Position
    {
        return new Position($path, self::lookup($mpath, self::ownScopes($field, count($mpath), $resolver, $scopes), self::titleOf($field, $resolver)));
    }

    /**
     * The schema a reference leads to, as this use of it has it: after the schema's own mutations come
     * the changes that mutations around the reference make, so the use has the last word, and every
     * other use stays as it is.
     */
    public static function referenceOf(\stdClass $node, Store $resolver): ?\stdClass
    {
        $key = Values::get($node, 'schema');
        $target = is_string($key) ? $resolver->node($key) : null;
        $overrides = Values::get($node, self::OVERRIDES);
        if ($target === null || !is_array($overrides)) return $target;
        self::$uses ??= new \WeakMap();
        $use = self::$uses[$node] ?? null;
        if ($use === null || $use[0] !== $target) {
            $mutations = Values::get($target, 'mutations');
            $made = clone $target;
            $made->mutations = array_merge(Values::isList($mutations) ? $mutations : [], $overrides);
            $use = [$target, $made];
            self::$uses[$node] = $use;
        }
        return $use[1];
    }

    /**
     * How much of an operation's path leads to a reference that the rest goes on past, or null.
     *
     * @param mixed $rules
     * @param array<int, mixed> $path
     * @return array<int, mixed>|null
     */
    public static function pastReference($rules, array $path): ?array
    {
        $node = $rules;
        $index = 0;
        while ($index < count($path)) {
            $part = $path[$index];
            if ($node instanceof \stdClass && is_string(Values::get($node, 'schema')) && !in_array($part, self::BESIDE_REFERENCE, true)) {
                return array_slice($path, 0, $index);
            }
            $next = $path[$index + 1] ?? null;
            if ($part === 'properties') {
                $node = is_string($next) || is_int($next) ? Values::get(Values::get($node, 'properties'), (string) $next) : null;
            } elseif ($part === 'items' || $part === 'additionalProperties') {
                $node = Values::get($node, $part);
            } elseif ($part === 'oneOf') {
                $branches = Values::get($node, 'oneOf');
                $node = Values::isList($branches) && is_int($next) ? ($branches[$next] ?? null) : null;
            } else {
                return null;
            }
            $index += $part === 'properties' || $part === 'oneOf' ? 2 : 1;
        }
        return null;
    }

    /**
     * A node's annotations, over those of the schema it references, so the reference's own win.
     *
     * @param mixed $node
     * @param array<int, string> $seen
     */
    public static function annotationsOf($node, Store $resolver, array $seen = []): ?\stdClass
    {
        if (!$node instanceof \stdClass) return null;
        $own = Values::get($node, 'annotations');
        $own = $own instanceof \stdClass ? $own : null;
        $key = Values::get($node, 'schema');
        if (!is_string($key) || in_array($key, $seen, true)) return $own;

        $referenced = self::annotationsOf(self::referenceOf($node, $resolver), $resolver, [...$seen, $key]);
        if ($referenced !== null && $own !== null) return Values::assign($referenced, $own);
        return $own ?? $referenced;
    }

    /** A node's title annotation, through the schema it references. @param mixed $node */
    public static function titleOf($node, Store $resolver): ?string
    {
        return self::ownTitle(self::annotationsOf($node, $resolver));
    }

    /** A title, which text that is empty or all white space is not. @param mixed $annotations */
    private static function ownTitle($annotations): ?string
    {
        $title = Values::get($annotations, 'title');
        return is_string($title) && !Values::isBlankText($title) ? $title : null;
    }

    /**
     * What an enum's options annotation says about one value, keyed by the value, or its JSON text.
     *
     * @param mixed $value
     */
    public static function optionEntry(\stdClass $node, $value): ?\stdClass
    {
        return self::entryOf(Values::get(Values::get($node, 'annotations'), 'options'), $value);
    }

    /**
     * @param mixed $options
     * @param mixed $value
     */
    private static function entryOf($options, $value): ?\stdClass
    {
        if (!$options instanceof \stdClass) return null;
        $entry = Values::get($options, is_string($value) ? $value : Values::stringify($value));
        return $entry instanceof \stdClass ? $entry : null;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<int, mixed> $entries
     */
    private static function putTitles(array &$params, array $entries): void
    {
        $titles = array_map(static fn($entry) => Values::get($entry, 'title'), $entries);
        if ($titles !== [] && count(array_filter($titles, 'is_string')) === count($titles)) $params['titles'] = $titles;
    }

    /**
     * Schema messages around a field: its own node's, and a referenced schema's root's.
     *
     * @param mixed $node
     * @param array<int, Scope> $scopes
     * @param array<int, string> $seen
     * @return array<int, Scope>
     */
    public static function ownScopes($node, int $base, Store $resolver, array $scopes, array $seen = []): array
    {
        if (!$node instanceof \stdClass) return $scopes;
        $messages = Values::get($node, 'messages');
        if ($messages instanceof \stdClass) $scopes[] = new Scope($messages, $base);
        $key = Values::get($node, 'schema');
        if (is_string($key) && !in_array($key, $seen, true)) {
            $scopes = self::ownScopes(self::referenceOf($node, $resolver), $base, $resolver, $scopes, [...$seen, $key]);
        }
        return $scopes;
    }

    /**
     * What a node says of a value: the node a reference leads to, and for one with variants, its shared
     * fields with those of the variant the value says it is. Without a value, the shared fields alone.
     *
     * @param mixed $node
     * @param mixed $value
     */
    public static function resolveNode($node, Store $resolver, $value = null): ?\stdClass
    {
        $resolved = self::followNode($node, $resolver);
        // A variant can have variants of its own, though never more than a value can nest.
        for ($depth = 0; $resolved !== null && $depth < self::MAX_REFERENCE_DEPTH; $depth++) {
            $variant = Variants::variantFor($resolved, $value ?? Values::absent(), $resolver);
            if ($variant === null) break;
            $resolved = $variant;
        }
        return $resolved;
    }

    /**
     * The node a reference leads to, through any chain of references.
     *
     * @param mixed $node
     */
    public static function followNode($node, Store $resolver): ?\stdClass
    {
        $seen = [];
        while ($node instanceof \stdClass) {
            $key = Values::get($node, 'schema');
            if (!is_string($key)) return $node;
            if (in_array($key, $seen, true)) return null;
            $seen[] = $key;
            $node = self::referenceOf($node, $resolver);
        }
        return null;
    }

    /** @return array<int, string>|null */
    private static function branchKinds(\stdClass $resolved): ?array
    {
        if (Values::isList(Values::get($resolved, 'oneOf'))) return null;
        $type = Values::get($resolved, 'type');
        if ($type !== null && $type !== '' && $type !== false) return [$type === 'integer' ? 'number' : (is_string($type) ? $type : Values::stringify($type))];
        if (Values::has($resolved, 'const')) return [Values::kindOf($resolved->const)];
        $enum = Values::get($resolved, 'enum');
        if (Values::isList($enum)) return array_values(array_unique(array_map([Values::class, 'kindOf'], $enum)));
        return null;
    }

    /** Whether a node is a oneOf whose every branch is a const, a list of choices like an enum. */
    public static function isConstList(\stdClass $node, Store $resolver): bool
    {
        $branches = Values::get($node, 'oneOf');
        if (!Values::isList($branches) || $branches === []) return false;
        foreach ($branches as $branch) {
            if (!Values::has(self::resolveNode($branch, $resolver), 'const')) return false;
        }
        return true;
    }

    /**
     * The one branch of a oneOf that takes a value's kind, or null when several do, none does, or a
     * branch cannot say what it takes.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function soleBranch(\stdClass $node, $value, Store $resolver)
    {
        $kind = Values::kindOf($value);
        $sole = null;
        foreach ($node->oneOf as $branch) {
            $resolved = self::resolveNode($branch, $resolver);
            $kinds = $resolved === null ? null : self::branchKinds($resolved);
            if ($kinds === null) return null;
            if (!in_array($kind, $kinds, true)) continue;
            if ($sole !== null) return null;
            $sole = $branch;
        }
        // Where no branch takes a list, an empty PHP array is an empty object.
        return $sole === null && $value === [] ? self::soleBranch($node, new \stdClass(), $resolver) : $sole;
    }

    private static function compileConstList(\stdClass $node, Store $resolver): Closure
    {
        $branches = $node->oneOf;
        return static function ($value, Run $run, Position $at) use ($branches, $resolver): void {
            $options = array_map(static fn($branch) => Values::get(self::resolveNode($branch, $resolver), 'const'), $branches);
            foreach ($options as $option) {
                if (Values::same($value, $option)) return;
            }
            $params = ['options' => $options];
            self::putTitles($params, array_map(static fn($branch) => self::annotationsOf($branch, $resolver), $branches));
            self::report($run, $at, 'enum', $params);
        };
    }

    /**
     * Whether a node's branches could be variants: each is a reference, or an object with fields. Only
     * those can be, so a nullable field's `oneOf` never asks.
     */
    private static function mayHaveVariants(\stdClass $node): bool
    {
        foreach ($node->oneOf as $branch) {
            if (!$branch instanceof \stdClass) return false;
            if (!is_string(Values::get($branch, 'schema')) && !Values::get($branch, 'properties') instanceof \stdClass) return false;
        }
        return count($node->oneOf) > 1;
    }

    private static function compileOneOf(\stdClass $node, Store $resolver): Closure
    {
        $self = self::weak($node);
        $viaReference = false;
        foreach ($node->oneOf as $branch) $viaReference = $viaReference || ($branch instanceof \stdClass && is_string(Values::get($branch, 'schema')));
        if (!$viaReference) return self::isConstList($node, $resolver) ? self::compileConstList($node, $resolver) : self::compileBranches($node, $resolver);
        // What a referenced schema says can change while this node stays, so whether these are choices is asked per call.
        $constants = self::compileConstList($node, $resolver);
        $branches = self::compileBranches($node, $resolver);
        return static function ($value, Run $run, Position $at) use ($self, $resolver, $constants, $branches): void {
            (self::isConstList($self(), $resolver) ? $constants : $branches)($value, $run, $at);
        };
    }

    private static function compileBranches(\stdClass $node, Store $resolver): Closure
    {
        $self = self::weak($node);
        $variants = self::mayHaveVariants($node);
        $branchNodes = $node->oneOf;
        $branches = array_map(static fn($branch) => self::compileNode($branch, $resolver), $branchNodes);
        // The branch that takes each kind of value, when no two take the same kind, with the datafile it was worked out
        // for, since a branch or a field of one can reference a schema that changes.
        $cached = null;
        return static function ($value, Run $run, Position $at) use ($self, $variants, $branchNodes, $branches, $resolver, &$cached): void {
            // Objects told apart by a field: the one the value names judges it, with the shared fields.
            if ($variants) {
                $variant = Variants::variantFor($self(), $value, $resolver);
                if ($variant !== null) {
                    // A variant can have variants of its own, and a schema that is a variant of itself has them without end.
                    if ($run->depth >= self::MAX_REFERENCE_DEPTH) {
                        $resolver->fail(['code' => 'schema_reference_depth', 'schema' => $run->schema]);
                        self::report($run, $at, 'refineError', []);
                        return;
                    }
                    $run->depth++;
                    try {
                        ($resolver->compile($variant))($value, $run, $at);
                    } finally {
                        $run->depth--;
                    }
                    return;
                }
            }
            $generation = $resolver->generation();
            if ($cached === null || $cached[0] !== $generation) {
                // Disjoint when every branch can say what it takes and no kind repeats across them.
                $select = [];
                foreach ($branchNodes as $index => $branch) {
                    $resolved = self::resolveNode($branch, $resolver);
                    $kinds = $resolved === null ? null : self::branchKinds($resolved);
                    if ($kinds === null) {
                        $select = null;
                        break;
                    }
                    foreach ($kinds as $kind) {
                        if (isset($select[$kind])) {
                            $select = null;
                            break 2;
                        }
                        $select[$kind] = $index;
                    }
                }
                $cached = [$generation, $select];
            }
            $select = $cached[1];
            if ($select !== null) {
                // The value's type selects a branch, whose own issues are the ones reported.
                $kind = Values::kindOf($value);
                if ($value === [] && !isset($select['array'])) {
                    // An empty PHP array is an empty object where no branch takes an array.
                    $kind = 'object';
                    $value = new \stdClass();
                }
                if (isset($select[$kind])) {
                    $branches[$select[$kind]]($value, $run, $at);
                } else {
                    self::report($run, $at, 'oneOf', ['matches' => 0]);
                }
                return;
            }
            $matches = 0;
            $taken = null;
            $reading = $run->reading;
            foreach ($branches as $index => $branch) {
                [$failed, $read] = self::tryBranch($branchNodes[$index], $branch, $value, $run, $at, $resolver);
                if ($failed) continue;
                $matches++;
                $taken = [$branchNodes[$index], $read];
            }
            if ($matches !== 1) {
                self::report($run, $at, 'oneOf', ['matches' => $matches]);
            } elseif ($reading !== null && $taken !== null) {
                $reading->took($self(), $value, $taken[0], $taken[1]);
            }
        };
    }

    /**
     * Whether a branch can read what is beside its value, as a limit looked up by a field there does.
     * A list's items sit beside what the list does.
     *
     * @param mixed $branch
     */
    private static function looksBeside($branch, Store $resolver, int $depth = 0): bool
    {
        $node = self::resolveNode($branch, $resolver);
        if ($node === null) return false;
        if (Values::has($node, 'oneOf') || Values::has($node, 'mutations') || Keywords::readKeywords($node) !== []) return true;
        return Values::has($node, 'items') && ($depth >= self::MAX_REFERENCE_DEPTH || self::looksBeside($node->items, $resolver, $depth + 1));
    }

    /**
     * Whether a branch fails a value, and the value as it read it. Branches that lead to the same schema
     * again, as a filter's or a tree's do, try what is inside the value once for each branch around it,
     * twice as often with every level, so an object or a list is tried once by each branch, and answers
     * the same from then on. PHP gives a list no identity, so a value is known by its path, where one
     * validation holds one value, or one a branch around it has read, which is compared.
     *
     * @param mixed $branch
     * @param mixed $value
     * @return array{0: bool, 1: mixed}
     */
    private static function tryBranch($branch, Closure $validate, $value, Run $run, Position $at, Store $resolver): array
    {
        $key = null;
        // A walk comes back into a branch only through a reference, so only inside one is what it said kept.
        if ($run->depth > 0 && (is_array($value) || is_object($value)) && $branch instanceof \stdClass) {
            $run->trials ??= new \ArrayObject();
            $level = count($at->path);
            // A reference followed at this very value is one the branch cannot come back to.
            $followed = [];
            for ($last = count($run->following) - 2; $last >= 0 && $run->following[$last + 1] === $level; $last -= 2) $followed[] = $run->following[$last];
            $around = self::looksBeside($branch, $resolver) ? $at->around : null;
            $key = spl_object_id($branch).' '.serialize($at->path);
            // Identical values are the same one wherever PHP can tell, which costs nothing for what is shared.
            foreach ($run->trials[$key] ?? [] as [$known, $beside, $depth, $before, $failed, $read]) {
                if ($known === $value && $beside === $around && $depth === $run->depth && $before === $followed) return [$failed, $read];
            }
        }
        $trial = $run->trialRun();
        // Each branch can exclude, trim or leave blank other fields than the next.
        $read = $run->reading !== null ? $run->reading->read($branch, $value) : $value;
        $validate($read, $trial, $at);
        if ($key !== null) {
            $kept = $run->trials[$key] ?? [];
            // The branch's node is held with its answers, so the id that names it stays its own.
            $kept[] = [$value, $around, $run->depth, $followed, $trial->failed, $read, $branch];
            $run->trials[$key] = $kept;
        }
        return [$trial->failed, $read];
    }

    /** @return int|float|null */
    private static function numberKeyword(\stdClass $node, string $key)
    {
        $value = Values::get($node, $key);
        return Values::isNumber($value) ? $value : null;
    }

    /**
     * What a type's rules take from a node, worked out once for the node itself. A copy that holds what it
     * read is taken from again, each time.
     *
     * @param callable(\stdClass): array<int, mixed> $take
     * @return array{0: array<int, mixed>, 1: callable(\stdClass): array<int, mixed>}
     */
    private static function ofRules(\stdClass $node, callable $take): array
    {
        return [$take($node), $take];
    }

    private static function compileString(\stdClass $node, Store $resolver): ?Closure
    {
        // Without a keyword of its own, read or written, text takes no rule beyond its type.
        if (!Values::has($node, 'minLength') && !Values::has($node, 'maxLength') && !Values::has($node, 'format') && !Values::has($node, 'pattern')) return null;
        [[$minLength, $maxLength], $take] = self::ofRules($node, static fn(\stdClass $rules): array => [self::numberKeyword($rules, 'minLength'), self::numberKeyword($rules, 'maxLength')]);
        $hasFormat = Values::has($node, 'format');
        $format = Values::get($node, 'format');
        $source = Values::get($node, 'pattern');
        $source = is_string($source) ? $source : null;
        $pattern = $source === null ? null : Patterns::compile($source);
        return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($minLength, $maxLength, $take, $hasFormat, $format, $source, $pattern, $resolver): void {
            if ($rules !== null) [$minLength, $maxLength] = $take($rules);
            if ($hasFormat && !Formats::matches($format, $value)) self::report($run, $at, 'format', ['format' => $format]);
            // Characters number between a quarter of the bytes, rounded up, and all of them, so they are
            // counted only when those bounds do not settle both limits.
            if ($minLength !== null || $maxLength !== null) {
                $bytes = strlen($value);
                if (($minLength !== null && (($bytes + 3) >> 2) < $minLength) || ($maxLength !== null && $bytes > $maxLength)) {
                    $length = Values::length($value);
                    if ($minLength !== null && $length < $minLength) self::report($run, $at, 'minLength', ['minLength' => $minLength, 'length' => $length]);
                    if ($maxLength !== null && $length > $maxLength) self::report($run, $at, 'maxLength', ['maxLength' => $maxLength, 'length' => $length]);
                }
            }
            if ($source === null) return;
            // A pattern PCRE cannot compile fails closed, since no value can be shown to match it.
            if ($pattern === null) $resolver->fail(['code' => 'schema_pattern_unsupported', 'pattern' => $source]);
            if ($pattern === null || !Patterns::matches($pattern, $value)) self::report($run, $at, 'pattern', ['pattern' => $source]);
        };
    }

    /**
     * The keywords a number's rules hold, each only when it is a number.
     *
     * @return array{0: int|float|null, 1: int|float|null, 2: int|float|null, 3: int|float|null, 4: int|float|null}
     */
    public static function numbersOf(\stdClass $node): array
    {
        return [
            self::numberKeyword($node, 'minimum'), self::numberKeyword($node, 'maximum'),
            self::numberKeyword($node, 'exclusiveMinimum'), self::numberKeyword($node, 'exclusiveMaximum'),
            self::numberKeyword($node, 'multipleOf'),
        ];
    }

    private static function compileNumber(\stdClass $node): ?Closure
    {
        // Without a keyword of its own, read or written, a number takes no rule beyond its type.
        $keywords = false;
        foreach (['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf'] as $keyword) $keywords = $keywords || Values::has($node, $keyword);
        if (!$keywords) return null;
        [[$minimum, $maximum, $exclusiveMinimum, $exclusiveMaximum, $multipleOf], $take] = self::ofRules($node, [self::class, 'numbersOf']);
        return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($minimum, $maximum, $exclusiveMinimum, $exclusiveMaximum, $multipleOf, $take): void {
            if ($rules !== null) [$minimum, $maximum, $exclusiveMinimum, $exclusiveMaximum, $multipleOf] = $take($rules);
            $number = (float) $value;
            if ($minimum !== null && $number < (float) $minimum) self::report($run, $at, 'minimum', ['minimum' => $minimum, 'value' => $value]);
            if ($maximum !== null && $number > (float) $maximum) self::report($run, $at, 'maximum', ['maximum' => $maximum, 'value' => $value]);
            if ($exclusiveMinimum !== null && $number <= (float) $exclusiveMinimum) self::report($run, $at, 'exclusiveMinimum', ['exclusiveMinimum' => $exclusiveMinimum, 'value' => $value]);
            if ($exclusiveMaximum !== null && $number >= (float) $exclusiveMaximum) self::report($run, $at, 'exclusiveMaximum', ['exclusiveMaximum' => $exclusiveMaximum, 'value' => $value]);
            if ($multipleOf !== null && fmod($number, (float) $multipleOf) != 0.0) self::report($run, $at, 'multipleOf', ['multipleOf' => $multipleOf, 'value' => $value]);
        };
    }

    /**
     * The index of the first item that repeats an earlier one, or -1, in one pass over the list.
     *
     * @param array<int, mixed> $list
     */
    private static function repeatedAt(array $list): int
    {
        $seen = [];
        foreach ($list as $index => $item) {
            $text = Values::textOf($item);
            if (isset($seen[$text])) return $index;
            $seen[$text] = true;
        }
        return -1;
    }

    private static function compileArray(\stdClass $node, Store $resolver): Closure
    {
        [[$minItems, $maxItems], $take] = self::ofRules($node, static fn(\stdClass $rules): array => [self::numberKeyword($rules, 'minItems'), self::numberKeyword($rules, 'maxItems')]);
        $items = Values::has($node, 'items') ? self::compileNode($node->items, $resolver) : null;
        $unique = Values::get($node, 'uniqueItems') === true;
        return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($minItems, $maxItems, $take, $items, $unique): void {
            if ($rules !== null) [$minItems, $maxItems] = $take($rules);
            $count = count($value);
            if ($minItems !== null && $count < $minItems) self::report($run, $at, 'minItems', ['minItems' => $minItems, 'count' => $count]);
            if ($maxItems !== null && $count > $maxItems) self::report($run, $at, 'maxItems', ['maxItems' => $maxItems, 'count' => $count]);
            $repeated = $unique ? self::repeatedAt($value) : -1;
            if ($repeated !== -1) self::report($run, $at, 'uniqueItems', ['index' => $repeated]);
            $position = null;
            foreach ($value as $index => $item) {
                // An item without a title of its own is about the list, so it takes the list's.
                if ($position === null) $position = Position::under($at, $index, '[]', $at->around, $at->lookup->title ?? $at->listTitle);
                else $position->move($index, '[]');
                if ($items !== null) {
                    $items($item, $run, $position);
                } elseif (!is_string($item)) {
                    // An array without items holds strings only.
                    self::report($run, $position, 'type', ['type' => 'string', 'received' => Values::kindOf($item)]);
                }
            }
        };
    }

    /**
     * The keys an object requires for a value, in order, each with the key that asks for it, or null for
     * one `required` lists: those, then for each key of `dependentRequired` the value has, the ones it
     * brings. Each comes once.
     *
     * @param mixed $value
     * @return array<string, string|null>
     */
    public static function requiredKeys(\stdClass $node, $value): array
    {
        $keys = [];
        $required = Values::get($node, 'required');
        if (Values::isList($required)) {
            foreach ($required as $key) {
                if (is_string($key)) $keys[$key] = null;
            }
        }
        $dependent = Values::get($node, 'dependentRequired');
        if ($dependent instanceof \stdClass) {
            // In name order, so a key two others bring names the same one in every SDK.
            $triggers = Values::keys($dependent);
            sort($triggers, SORT_STRING);
            foreach ($triggers as $trigger) {
                $brings = $dependent->{$trigger};
                if (!Values::isList($brings) || Values::child($value, $trigger) === Values::absent()) continue;
                foreach ($brings as $key) {
                    if (is_string($key) && !array_key_exists($key, $keys)) $keys[$key] = $trigger;
                }
            }
        }
        return $keys;
    }

    /**
     * The params of a missing key's issue, naming the key that asks for it when another does.
     *
     * @return array<string, string>
     */
    public static function missingParams(string $key, ?string $dependentOn = null): array
    {
        return $dependentOn === null ? ['key' => $key] : ['key' => $key, 'dependentOn' => $dependentOn];
    }

    private static function compileObject(\stdClass $node, Store $resolver): Closure
    {
        $properties = Values::get($node, 'properties');
        $properties = $properties instanceof \stdClass ? $properties : null;
        // Fields by their names as strings, the keys of the values validated.
        $fields = Values::entries($properties);
        $compiled = array_map(static fn($property) => self::compileNode($property, $resolver), $fields);
        // Without dependentRequired, what an object requires is the same for every value, less what does not apply.
        $dependent = Values::has($node, 'dependentRequired');
        $listed = $dependent ? null : self::requiredKeys($node, new \stdClass());
        $required = null;
        if ($listed !== null) {
            $required = [];
            $direct = true;
            foreach ($listed as $key => $unused) {
                $key = (string) $key;
                if (Values::get($fields[$key] ?? null, 'excluded') === true) continue;
                $required[] = $key;
                // PHP refuses to read a property that starts with NUL, which no value has.
                $direct = $direct && ($key === '' || $key[0] !== "\0");
            }
            if (!$direct) $required = null;
        }
        $copy = $dependent ? clone $node : null;
        $hasAdditional = Values::has($node, 'additionalProperties');
        $additional = $hasAdditional ? $node->additionalProperties : null;
        $compiledAdditional = $additional instanceof \stdClass ? self::compileNode($additional, $resolver) : null;
        // Anything but true or a schema, false included, takes no key beyond properties.
        $closed = $hasAdditional && $additional !== true && $compiledAdditional === null;
        return static function ($value, Run $run, Position $at) use ($properties, $fields, $compiled, $listed, $required, $copy, $additional, $compiledAdditional, $closed, $resolver): void {
            // Each key the object requires must be there, whatever properties holds.
            if ($required !== null) {
                foreach ($required as $key) {
                    if (isset($value->{$key}) || property_exists($value, $key)) continue;
                    $missing = self::missingField([...$at->path, $key], [...$at->lookup->mpath, $key], $at->lookup->scopes, $fields[$key] ?? null, $resolver);
                    self::report($run, $missing, 'required', self::missingParams($key));
                }
            } else {
                foreach ($listed ?? self::requiredKeys($copy, $value) as $key => $dependentOn) {
                    $key = (string) $key;
                    if (property_exists($value, $key)) continue;
                    $field = $fields[$key] ?? null;
                    // What does not apply is never asked for.
                    if (Values::get($field, 'excluded') === true) continue;
                    // A missing key's issue is at the key, worded by the messages for that field, with its title.
                    $missing = self::missingField([...$at->path, $key], [...$at->lookup->mpath, $key], $at->lookup->scopes, $field, $resolver);
                    self::report($run, $missing, 'required', self::missingParams($key, $dependentOn));
                }
            }
            // One place is moved from field to field, since nothing keeps it once its walk returns.
            $place = null;
            foreach (get_object_vars($value) as $key => $child) {
                if (isset($compiled[$key])) {
                    $key = (string) $key;
                    if ($place === null) $place = Position::under($at, $key, $key, $value);
                    else $place->move($key, $key);
                    $compiled[$key]($child, $run, $place);
                    continue;
                }
                $key = (string) $key;
                if ($additional === true) {
                    continue;
                } elseif ($compiledAdditional !== null) {
                    if ($place === null) $place = Position::under($at, $key, '*', $value);
                    else $place->move($key, '*');
                    $compiledAdditional($child, $run, $place);
                } elseif ($properties !== null || $closed) {
                    // An extra key has no field of its own, so the object that rejects it words its issue, without a title.
                    self::report($run, self::untitled($at, $key), 'additionalProperties', ['key' => $key]);
                } elseif (!Values::isPrimitive($child)) {
                    // Without properties or additionalProperties, an object is flat.
                    self::report($run, self::untitled($at, $key), 'type', ['type' => 'primitive', 'received' => Values::kindOf($child)]);
                }
            }
        };
    }

    /** @param mixed $value */
    private static function typeMatches(string $type, $value): bool
    {
        switch ($type) {
            case 'string': return is_string($value);
            case 'integer': return Values::isInteger($value);
            case 'number': return Values::isFiniteNumber($value);
            case 'boolean': return is_bool($value);
            case 'array': return Values::isList($value);
            // An empty PHP array is an empty object where a schema wants one, as PHP decodes {} with arrays.
            case 'object': return $value instanceof \stdClass || $value === [];
            default: return true;
        }
    }

    private static function compileRules(\stdClass $node, Store $resolver): Closure
    {
        $reference = Values::get($node, 'schema');
        if (is_string($reference)) {
            $self = self::weak($node);
            return static function ($value, Run $run, Position $at) use ($self, $reference, $resolver): void {
                $level = count($at->path);
                $loops = $run->depth >= self::MAX_REFERENCE_DEPTH;
                // A walk only goes deeper into the value, so the same key at the same depth is the same value.
                for ($index = count($run->following) - 2; !$loops && $index >= 0; $index -= 2) {
                    $loops = $run->following[$index] === $reference && $run->following[$index + 1] === $level;
                }
                if ($loops) {
                    $resolver->fail(['code' => 'schema_reference_depth', 'schema' => $run->schema]);
                    self::report($run, $at, 'refineError', []);
                    return;
                }
                $target = self::referenceOf($self(), $resolver);
                if ($target === null) {
                    self::report($run, $at, 'schemaNotFound', ['schema' => $reference]);
                    return;
                }
                $run->depth++;
                array_push($run->following, $reference, $level);
                try {
                    ($resolver->compile($target))($value, $run, $at);
                } finally {
                    $run->depth--;
                    array_pop($run->following);
                    array_pop($run->following);
                }
            };
        }
        if (Values::isList(Values::get($node, 'oneOf'))) return self::compileOneOf($node, $resolver);

        $own = $ofType = self::compileTyped($node, $resolver);
        // A listed date, timestamp or version must still be one, so its typed rules run after the value matches.
        $typed = Values::has($node, 'format') ? $own : null;

        if (Values::has($node, 'const')) {
            $constant = $node->const;
            return static function ($value, Run $run, Position $at) use ($constant, $typed): void {
                if (!Values::same($value, $constant)) {
                    self::report($run, $at, 'const', ['const' => $constant]);
                } elseif ($typed !== null) {
                    $typed($value, $run, $at);
                }
            };
        }

        // Only the options annotation is kept, never the node, which its validator is cached by.
        $options = Values::get(Values::get($node, 'annotations'), 'options');
        $refuse = static function (array $choices, Run $run, Position $at) use ($options): void {
            $params = ['options' => $choices];
            self::putTitles($params, array_map(static fn($option) => self::entryOf($options, $option), $choices));
            self::report($run, $at, 'enum', $params);
        };
        $listed = static function (array $choices, $value, Run $run, Position $at) use ($refuse, $typed): void {
            foreach ($choices as $option) {
                if (Values::same($value, $option)) {
                    if ($typed !== null) $typed($value, $run, $at);
                    return;
                }
            }
            $refuse($choices, $run, $at);
        };

        $names = Keywords::readKeywords($node);
        if ($names !== []) {
            $copy = clone $node;
            return static function ($value, Run $run, Position $at) use ($copy, $names, $listed, $ofType, $resolver): void {
                // An SDK whose evaluations read nothing for a package cannot say what a source holds,
                // while a table written in place, with a key from a field beside it, needs none of it.
                $unread = false;
                $read = $run->read ?? static function () use (&$unread) {
                    $unread = true;
                    return Values::absent();
                };
                $found = Keywords::resolve($copy, $names, $read, $at->around);
                if ($unread || isset($found['problem'])) {
                    $resolver->fail(isset($found['problem']) && !$unread
                        ? $found['problem'] + ['schema' => $run->schema]
                        : ['code' => 'schema_keyword_unsupported', 'schema' => $run->schema, 'keyword' => $names[0]]);
                    self::report($run, $at, 'refineError', []);
                    return;
                }
                foreach ($found['skipped'] ?? [] as $skipped) {
                    $resolver->fail(['code' => 'schema_read_skipped', 'schema' => $run->schema] + $skipped);
                }
                $rules = $found['rules'];
                $enum = Values::get($rules, 'enum');
                if (Values::isList($enum)) $listed($enum, $value, $run, $at);
                else $ofType($value, $run, $at, $rules);
            };
        }

        $enum = Values::get($node, 'enum');
        if (Values::isList($enum)) {
            // Choices that are all text are a set, and a value not found in it is worded by the deep comparison.
            $texts = $enum !== [];
            foreach ($enum as $option) $texts = $texts && is_string($option);
            if ($texts) {
                $known = array_fill_keys($enum, true);
                return static function ($value, Run $run, Position $at) use ($refuse, $typed, $enum, $known): void {
                    if (is_string($value) && isset($known[$value])) {
                        if ($typed !== null) $typed($value, $run, $at);
                        return;
                    }
                    foreach ($enum as $option) {
                        if (Values::same($value, $option)) {
                            if ($typed !== null) $typed($value, $run, $at);
                            return;
                        }
                    }
                    $refuse($enum, $run, $at);
                };
            }
            return static function ($value, Run $run, Position $at) use ($refuse, $typed, $enum): void {
                foreach ($enum as $option) {
                    if (Values::same($value, $option)) {
                        if ($typed !== null) $typed($value, $run, $at);
                        return;
                    }
                }
                $refuse($enum, $run, $at);
            };
        }
        return $own;
    }

    /** A node's rules by its type: the type itself, then the keywords that type takes. */
    private static function compileTyped(\stdClass $node, Store $resolver): Closure
    {
        $declared = Values::get($node, 'type');
        $type = is_string($declared) ? $declared : null;
        // A type it does not know, such as null or an inherited name like constructor, fails every value.
        $unknown = Values::has($node, 'type') && !in_array($declared, self::TYPES, true);
        // With a type, only its own keywords can apply, so only they are compiled.
        $string = $type === null || $type === 'string' ? self::compileString($node, $resolver) : null;
        $number = $type === null || $type === 'integer' || $type === 'number' ? self::compileNumber($node) : null;
        $array = $type === null || $type === 'array' ? self::compileArray($node, $resolver) : null;
        $object = $type === null || $type === 'object' ? self::compileObject($node, $resolver) : null;
        $wrong = static function ($value, Run $run, Position $at) use ($declared): void {
            self::report($run, $at, 'type', ['type' => $declared, 'received' => Values::kindOf($value)]);
        };
        // A known type checks the value's kind once, then runs only its own keywords.
        switch ($unknown ? null : $type) {
            case 'string':
                return $string !== null
                    ? static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($string, $wrong): void {
                        if (is_string($value)) $string($value, $run, $at, $rules);
                        else $wrong($value, $run, $at);
                    }
                    : static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($wrong): void {
                        if (!is_string($value)) $wrong($value, $run, $at);
                    };
            case 'integer':
                return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($number, $wrong): void {
                    if (is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value)) {
                        if ($number !== null) $number($value, $run, $at, $rules);
                    } else {
                        $wrong($value, $run, $at);
                    }
                };
            case 'number':
                return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($number, $wrong): void {
                    if (is_int($value) || (is_float($value) && is_finite($value))) {
                        if ($number !== null) $number($value, $run, $at, $rules);
                    } else {
                        $wrong($value, $run, $at);
                    }
                };
            case 'boolean':
                return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($wrong): void {
                    if (!is_bool($value)) $wrong($value, $run, $at);
                };
            case 'array':
                return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($array, $wrong): void {
                    if (is_array($value) && Values::isList($value)) $array($value, $run, $at, $rules);
                    else $wrong($value, $run, $at);
                };
            case 'object':
                return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($object, $wrong): void {
                    if ($value instanceof \stdClass) $object($value, $run, $at);
                    // An empty PHP array is an empty object where a schema wants one, as PHP decodes {} with arrays.
                    elseif ($value === []) $object(new \stdClass(), $run, $at);
                    else $wrong($value, $run, $at);
                };
        }
        return static function ($value, Run $run, Position $at, ?\stdClass $rules = null) use ($declared, $type, $unknown, $string, $number, $array, $object): void {
            if ($unknown || ($type !== null && !self::typeMatches($type, $value))) {
                self::report($run, $at, 'type', ['type' => $declared, 'received' => Values::kindOf($value)]);
                return;
            }
            if ($value === [] && $type === 'object') {
                if ($object !== null) $object(new \stdClass(), $run, $at);
            } elseif (is_string($value)) {
                if ($string !== null) $string($value, $run, $at, $rules);
            } elseif (Values::isNumber($value)) {
                if ($number !== null) $number($value, $run, $at, $rules);
            } elseif (Values::isList($value)) {
                if ($array !== null) $array($value, $run, $at, $rules);
            } elseif ($value instanceof \stdClass) {
                if ($object !== null) $object($value, $run, $at);
            }
        };
    }

    /**
     * The value at a dot path inside a value, for input leaves, or the absent marker.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function readInput($value, string $path)
    {
        return Keywords::readInput($value, $path);
    }

    /** @param mixed $value */
    public static function inputReader($value): Closure
    {
        return static fn(string $path) => Keywords::readInput($value, $path);
    }

    /** The first branch of a node's oneOf written in place that passes a test. */
    private static function branchWith(\stdClass $node, Closure $test): ?\stdClass
    {
        $branches = Values::get($node, 'oneOf');
        if (!Values::isList($branches)) return null;
        foreach ($branches as $branch) {
            if ($test($branch)) return $branch;
        }
        return null;
    }

    /**
     * Where the rule an issue reports sits in a node's rules, such as properties.taxId.pattern, and
     * whether the walk reached it, which it does not through a reference or a oneOf.
     *
     * @param mixed $rules
     * @param array<int, string|int> $path
     * @param array<string, mixed> $params
     * @return array{0: array<int, string|int>, 1: bool}
     */
    private static function ruleOf($rules, array $path, string $code, array $params, Store $resolver): array
    {
        // A missing or an extra key is a rule of the object around it.
        $steps = in_array($code, ['required', 'additionalProperties'], true) ? array_slice($path, 0, -1) : $path;
        $at = [];
        $current = $rules;
        foreach ($steps as $step) {
            $node = $current instanceof \stdClass ? $current : new \stdClass();
            $properties = Values::get($node, 'properties');
            if (is_string($step) && Values::has($properties, $step)) {
                array_push($at, 'properties', $step);
                $current = $properties->{$step};
            } elseif (is_int($step) && Values::get($node, 'items') instanceof \stdClass) {
                $at[] = 'items';
                $current = $node->items;
            } elseif (Values::get($node, 'additionalProperties') instanceof \stdClass) {
                $at[] = 'additionalProperties';
                $current = $node->additionalProperties;
            } else {
                $branch = self::branchWith($node, static fn($each): bool => Values::get(Values::get($each, 'properties'), (string) $step) !== null);
                if ($branch === null) return [$at, false];
                array_push($at, 'oneOf', self::ANY_BRANCH, 'properties', $step);
                $current = $branch->properties->{$step};
            }
        }
        // A reference's rules are the schema's it leads to, where a change to this use names itself.
        if ($current instanceof \stdClass && is_string(Values::get($current, 'schema'))) return [$at, false];
        if ($code === 'required') {
            $key = $params['key'] ?? null;
            $trigger = $params['dependentOn'] ?? null;
            $list = $trigger === null ? ['required'] : ['dependentRequired', $trigger];
            $asks = static function ($node) use ($list, $key): bool {
                $keys = $node;
                foreach ($list as $part) $keys = Values::get($keys, $part);
                return Values::isList($keys) && in_array($key, $keys, true);
            };
            $node = $current instanceof \stdClass ? $current : new \stdClass();
            // Which variant it is, is always asked for, and a variant can ask for its own fields.
            $variants = Variants::of($node, $resolver);
            // Which variant it is, is always asked for while there are variants, so only a change to which branches there are
            // is about it, never one inside a branch. A variant can ask for its own fields.
            if ($variants !== null && $variants['key'] === $key) return [[...$at, 'oneOf', self::ANY_BRANCH], false];
            if (!$asks($node) && self::branchWith($node, $asks) !== null) array_push($at, 'oneOf', self::ANY_BRANCH, ...$list);
            else array_push($at, ...$list);
        } elseif ($code === 'additionalProperties') {
            array_push($at, 'properties', $path[count($path) - 1]);
        } elseif ($code === 'enum' && $current instanceof \stdClass && self::isConstList($current, $resolver)) {
            // A list of consts reports enum for itself, so its rule is its oneOf, branches and all.
            $at[] = 'oneOf';
        } else {
            $at[] = $code;
        }
        return [$at, true];
    }

    /**
     * Whether an operation that reaches what an object requires has to do with the key an issue is
     * about: one that adds a key to the list, or takes one out, is about that key alone, while one
     * that sets the list is about all of it.
     *
     * @param array<int, string|int> $rule
     * @param array<string, mixed> $params
     */
    private static function asksFor(\stdClass $operation, array $rule, string $code, array $params): bool
    {
        if ($code !== 'required') return true;
        // A change to which branches there are is about the field that tells them apart, whatever it does.
        if ($rule !== [] && $rule[count($rule) - 1] === self::ANY_BRANCH) return true;
        if (Values::has($operation, 'own')) {
            $own = $operation->own;
            return Values::isList($own) && in_array($params['dependentOn'] ?? $params['key'] ?? null, $own, true);
        }
        $path = Values::get($operation, 'path');
        return (is_array($path) ? count($path) : 0) < count($rule) || Values::get($operation, 'op') === 'set' || Values::get($operation, 'value') === ($params['key'] ?? null);
    }

    /**
     * Whether an operation's path reaches a rule, as a prefix of it or, when the rule was reached, beyond it.
     *
     * @param array<int, mixed> $operation
     * @param array<int, string|int> $rule
     */
    private static function reaches(array $operation, array $rule, bool $whole): bool
    {
        $shared = min(count($operation), count($rule));
        for ($index = 0; $index < $shared; $index++) {
            $part = $operation[$index];
            // A selector picks an item by its fields, as any item can.
            if (!$part instanceof \stdClass && !is_array($part) && $rule[$index] !== self::ANY_BRANCH && $part !== $rule[$index]) return false;
        }
        return count($operation) <= count($rule) || $whole;
    }

    /** @param mixed $node */
    public static function hasMutations($node): bool
    {
        $mutations = Values::get($node, 'mutations');
        return Values::isList($mutations) && $mutations !== [];
    }

    /**
     * Which of a node's mutations match the value at it, as an id such as "0,2,".
     *
     * @param mixed $value
     */
    public static function matchingMutations(array $mutations, $value, Closure $match, ?Run $run = null, ?\stdClass $node = null): string
    {
        if ($run !== null) {
            $matched = $run->matched;
            for ($at = 0, $count = count($matched); $at < $count; $at += 3) {
                if ($matched[$at] === $node && $matched[$at + 1] === $value) return $matched[$at + 2];
            }
            $id = self::matchingMutations($mutations, $value, $match);
            if (count($matched) >= 96) $run->matched = [];
            array_push($run->matched, $node, $value, $id);
            return $id;
        }
        // input reads the value at this node, so a mutation in address reads the address's own fields.
        $reader = self::inputReader($value);
        $id = '';
        foreach ($mutations as $index => $mutation) {
            if ($match(Values::get($mutation, 'conditions'), $reader)) $id .= $index.',';
        }
        return $id;
    }

    /**
     * Operations as the SDK's interpreter takes them: a path as a list of keys, indexes and selectors as
     * arrays, a value as it is, and nothing of what only the package reads, such as `own`.
     *
     * @param mixed $operations
     * @return mixed
     */
    private static function operations($operations)
    {
        if (!Values::isList($operations)) return $operations;
        return array_map(static function ($operation) {
            if (!$operation instanceof \stdClass) return $operation;
            $converted = [];
            foreach (get_object_vars($operation) as $key => $item) {
                if ($key === 'own') continue;
                $converted[$key] = $key === 'path' ? Values::native($item) : $item;
            }
            return $converted;
        }, $operations);
    }

    /**
     * The indexes of the mutations an id such as "0,2," names.
     *
     * @return array<int, int>
     */
    private static function matched(string $id): array
    {
        return $id === '' ? [] : array_map('intval', explode(',', rtrim($id, ',')));
    }

    /**
     * The value a path of keys and indexes leads to in a node's rules, or null.
     *
     * @param mixed $rules
     * @param array<int, mixed> $path
     * @return mixed
     */
    private static function valueAt($rules, array $path)
    {
        $current = $rules;
        foreach ($path as $part) {
            if (is_array($current) && (is_int($part) || is_float($part))) $current = $current[(int) $part] ?? null;
            elseif (is_string($part)) $current = Values::get($current, $part);
            else return null;
        }
        return $current;
    }

    /**
     * Applies one mutation's operations, as the SDK does. A change past a reference stays with the
     * reference instead, since the schema it leads to belongs to every other use too, and can change
     * on its own.
     */
    private static function applyMutation(\stdClass $rules, \stdClass $mutation): \stdClass
    {
        $operations = Values::get($mutation, 'operations');
        $operations = Values::isList($operations) ? $operations : [];
        foreach ($operations as $operation) {
            $applied = $operation;
            $path = Values::get($operation, 'path');
            $owner = is_array($path) ? self::pastReference($rules, $path) : null;
            // An operation the SDK refuses, or one with no list for a path, says why when the SDK applies it.
            if ($owner === null && $operation instanceof \stdClass && in_array($operation->op ?? null, self::OPERATIONS, true) && is_array($path) && !self::operationReaches($rules, $operation->op, $path)) {
                throw new \UnexpectedValueException('Mutation "'.Values::stringify(Values::get($mutation, 'key')).'" cannot apply '.$operation->op.' at '.Values::stringify($path).', which reaches nothing');
            }
            if ($owner !== null) {
                $reference = self::valueAt($rules, $owner);
                $change = clone $operation;
                $change->path = array_slice($path, count($owner));
                $before = Values::get($reference, self::OVERRIDES);
                $value = Values::assign($reference, (object) [self::OVERRIDES => [
                    ...(is_array($before) ? $before : []),
                    (object) ['key' => Values::get($mutation, 'key'), 'conditions' => '*', 'operations' => [$change]],
                ]]);
                if ($owner === []) {
                    $rules = $value;
                    continue;
                }
                $applied = (object) ['op' => 'set', 'path' => $owner, 'value' => $value];
            }
            $rules = self::applied($rules, [$applied]);
        }
        return $rules;
    }

    /** The operations the SDK knows, whose paths must reach what they change. The SDK refuses any other. */
    private const OPERATIONS = ['set', 'append', 'appendUnique', 'removeValue', 'prepend', 'before', 'after', 'remove'];

    /**
     * What one part of an operation's path reaches in a node's rules, or the absent marker when it reaches nothing.
     *
     * @param mixed $current
     * @param mixed $part
     * @return mixed
     */
    private static function reachedBy($current, $part)
    {
        $absent = Values::absent();
        if (is_array($current)) {
            if (is_int($part)) return array_key_exists($part, $current) ? $current[$part] : $absent;
            $select = $part instanceof \stdClass ? Values::get($part, 'select') : null;
            if (!$select instanceof \stdClass) return $absent;
            $property = Values::get($select, 'property');
            $values = Values::get($select, 'values');
            if (!is_string($property) || !Values::isList($values)) return $absent;
            // An item a selector picks, as the SDK picks it.
            foreach ($current as $item) {
                if (!$item instanceof \stdClass || !property_exists($item, $property)) continue;
                foreach ($values as $wanted) {
                    if (Values::same($item->{$property}, $wanted)) return $item;
                }
            }
            return $absent;
        }
        return $current instanceof \stdClass && is_string($part) && property_exists($current, $part) ? $current->{$part} : $absent;
    }

    /**
     * Whether an operation's path reaches what it changes, as lint requires: every part must be there, but for a `set`
     * that adds a key to an object, or an item at a list's end. The SDK applies variables' operations that reach
     * nothing as if they did, and a schema's mutation that does is from a datafile lint never checked, which fails closed.
     *
     * @param array<int, mixed> $path
     */
    private static function operationReaches(\stdClass $rules, string $op, array $path): bool
    {
        $absent = Values::absent();
        $current = $rules;
        $last = count($path) - 1;
        foreach ($path as $index => $part) {
            $next = self::reachedBy($current, $part);
            if ($next === $absent) {
                if ($index !== $last || $op !== 'set') return false;
                return is_array($current) ? $part === count($current) : ($current instanceof \stdClass && is_string($part));
            }
            $current = $next;
        }
        return true;
    }

    /**
     * @param array<int, mixed> $operations
     */
    private static function applied(\stdClass $rules, array $operations): \stdClass
    {
        $result = Mutations::apply($rules, self::operations($operations));
        if (!$result instanceof \stdClass) throw new \UnexpectedValueException('Mutations of a schema node must keep it an object');
        return $result;
    }

    /** A node's rules with the mutations an id names applied in order, without mutations, the same object for the same id. */
    public static function mutatedRules(\stdClass $node, string $id): \stdClass
    {
        self::$mutated ??= new \WeakMap();
        $byId = self::$mutated[$node] ?? [];
        if (isset($byId[$id])) return $byId[$id];
        $rules = clone $node;
        unset($rules->mutations);
        foreach (self::matched($id) as $index) $rules = self::applyMutation($rules, $node->mutations[$index]);
        if (count($byId) >= self::MUTATION_VARIANTS_LIMIT) $byId = [];
        $byId[$id] = $rules;
        self::$mutated[$node] = $byId;
        return $rules;
    }

    /**
     * A node whose rules change under conditions: each value is validated against the node with every
     * mutation whose conditions match applied, in order. Each combination of matches compiles once and
     * is kept for the node. An issue whose rule a matching mutation set or changed names the last such
     * mutation.
     */
    private static function compileMutations(\stdClass $node, Store $resolver): Closure
    {
        $self = self::weak($node);
        $mutations = $node->mutations;
        $variants = [];
        return static function ($value, Run $run, Position $at) use ($self, $mutations, &$variants, $resolver): void {
            $id = self::matchingMutations($mutations, $value, $run->match, $run, $self());
            if (!isset($variants[$id])) {
                if (count($variants) >= self::MUTATION_VARIANTS_LIMIT) $variants = [];
                try {
                    $node = $self();
                    $rules = self::mutatedRules($node, $id);
                    $variants[$id] = [self::compileNode($rules, $resolver), $rules, self::matched($id), null];
                } catch (\Throwable $error) {
                    $variants[$id] = [null, new \stdClass(), [], $error];
                }
            }
            [$validate, $rules, $matched, $failure] = $variants[$id];
            if ($validate === null) {
                // Operations the interpreter refuses fail closed: no value can be shown to meet rules nobody can read.
                $resolver->fail(['code' => 'schema_mutation_error', 'schema' => $run->schema, 'error' => $failure]);
                self::report($run, $at, 'refineError', []);
                return;
            }
            $start = count($run->issues);
            $validate($value, $run, $at);
            // Without a matching mutation, no issue names one.
            if ($matched === []) return;

            for ($position = $start; $position < count($run->issues); $position++) {
                $issue = $run->issues[$position];
                // A mutation inside the node applies last, so its claim stands.
                if ($issue->mutation !== null) continue;
                [$rule, $whole] = self::ruleOf($rules, array_slice($issue->path, count($at->path)), $issue->code, $issue->params, $resolver);
                // An issue entry's issue sits at its own path, so the mutation is one that changed issues.
                $sets = $issue->code === 'refine'
                    ? static fn(array $path): bool => in_array('issues', $path, true)
                    : static fn(array $path): bool => self::reaches($path, $rule, $whole);
                foreach (array_reverse($matched) as $index) {
                    $mutation = $mutations[$index];
                    $operations = Values::get($mutation, 'operations');
                    foreach (Values::isList($operations) ? $operations : [] as $operation) {
                        $path = Values::get($operation, 'path');
                        if (!is_array($path) || !$sets($path) || !self::asksFor($operation, $rule, $issue->code, $issue->params)) continue;
                        $key = Values::get($mutation, 'key');
                        $run->issues[$position] = $issue->withMutation(is_string($key) ? $key : null);
                        break 2;
                    }
                }
            }
        };
    }

    /**
     * Conditions as a tree, since datafiles can carry them as JSON text, as features' are.
     *
     * @param mixed $conditions
     * @return mixed
     */
    private static function conditionTree($conditions)
    {
        // As the SDK reads it, white space may come first.
        if (!is_string($conditions) || preg_match('/\A[\x{9}-\x{D}\x{20}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]*[{["]/u', $conditions) !== 1) return $conditions;
        try {
            return json_decode(Values::trim($conditions), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return null;
        }
    }

    /**
     * Whether conditions read anything but the value validated: a segment, an attribute, a variable or a feature.
     *
     * @param mixed $conditions
     */
    public static function readsOutside($conditions): bool
    {
        $tree = self::conditionTree($conditions);
        if (is_array($tree)) {
            foreach ($tree as $item) {
                if (self::readsOutside($item)) return true;
            }
            return false;
        }
        if (!$tree instanceof \stdClass) return is_string($tree) && $tree !== '*';
        $found = false;
        foreach (['and', 'or', 'not'] as $group) {
            if (!Values::has($tree, $group)) continue;
            $found = true;
            if (self::readsOutside($tree->{$group})) return true;
        }
        if ($found) return false;
        $source = Values::get($tree, 'valueFrom');
        return !Values::has($tree, 'input') || ($source instanceof \stdClass && !Values::has($source, 'input'));
    }

    /**
     * Calls back with the input paths conditions read, in input and valueFrom, through every group.
     *
     * @param mixed $conditions
     */
    public static function inputsOf($conditions, Closure $found, int $depth = 0): void
    {
        if ($depth > self::MAX_REFERENCE_DEPTH) return;
        $conditions = self::conditionTree($conditions);
        if (is_array($conditions)) {
            foreach ($conditions as $item) self::inputsOf($item, $found, $depth + 1);
            return;
        }
        if (!$conditions instanceof \stdClass) return;
        $input = Values::get($conditions, 'input');
        if (is_string($input)) $found($input);
        $source = Values::get($conditions, 'valueFrom');
        $fromInput = Values::get($source, 'input');
        if (is_string($fromInput)) $found($fromInput);
        foreach (['and', 'or', 'not'] as $group) self::inputsOf(Values::get($conditions, $group), $found, $depth + 1);
    }

    /**
     * An entry's params for its message: each literal as written, and each read answered, an
     * `{ input }` from the value at the entry's node. One with no value is left out, so the message
     * fills it with nothing.
     *
     * @param mixed $value
     * @return array<string, mixed>
     */
    private static function entryParams(\stdClass $params, $value, ?callable $read): array
    {
        $read ??= static fn() => Values::absent();
        $resolved = [];
        foreach (get_object_vars($params) as $name => $param) {
            $name = (string) $name;
            if ($name === 'refine' || $name === 'title') continue;
            $found = $param instanceof \stdClass ? Keywords::readSource($param, $read, $value) : $param;
            if ($found !== Values::absent()) $resolved[$name] = $found;
        }
        return $resolved;
    }

    /**
     * An object's issues: after its own rules, each entry whose conditions match reports its issue at
     * its path, with that field's title and the messages around it. An entry waits while an issue of
     * shape sits at or inside its path, or anywhere in the object for an entry without one, as a check
     * in code does, or at or inside a field its conditions read, whose value it could not trust.
     */
    private static function compileIssues(\stdClass $node, Closure $rules, Store $resolver): Closure
    {
        $self = self::weak($node);
        $entries = $node->issues;
        // Each entry's own path, then the fields its conditions read, as steps.
        $waits = [];
        foreach ($entries as $index => $entry) {
            $path = $entry instanceof \stdClass ? Values::get($entry, 'path') : null;
            $own = [is_string($path) && $path !== '' ? explode('.', $path) : []];
            if ($entry instanceof \stdClass) {
                self::inputsOf(Values::get($entry, 'conditions'), static function (string $read) use (&$own): void {
                    $own[] = explode('.', $read);
                });
            }
            $waits[$index] = $own;
        }
        return static function ($value, Run $run, Position $at) use ($self, $entries, $rules, $resolver, $waits): void {
            $before = count($run->shapes);
            $rules($value, $run, $at);
            // An empty PHP array is an empty object where a schema wants one.
            if ($value === []) $value = new \stdClass();
            if (!$value instanceof \stdClass) return;
            if ($run->entriesAbove !== null && count($at->path) >= $run->entriesAbove) return;

            $found = array_map(static fn (array $path): array => array_slice($path, count($at->path)), array_slice($run->shapes, $before));
            $reader = self::inputReader($value);
            foreach ($entries as $index => $entry) {
                if (self::waitsFor($found, $waits[$index])) continue;
                if (!$entry instanceof \stdClass || !($run->match)(Values::get($entry, 'conditions'), $reader)) continue;
                // The entry's own path, read once with the fields it waits for.
                $parts = $waits[$index][0];
                $node = $self();
                if ($run->reading !== null && $run->reading->excludes($node, $parts, $value)) continue;
                $scopes = $at->lookup->scopes;
                $field = $node;
                $held = $value;
                foreach ($parts as $depth => $part) {
                    $field = Values::get(Values::get(self::resolveNode($field, $resolver, $held), 'properties'), $part);
                    $held = Values::get($held, $part);
                    $scopes = self::ownScopes($field, count($at->lookup->mpath) + $depth + 1, $resolver, $scopes);
                }
                // An entry about the node itself is titled, and names its key, as the node's rules are.
                $title = $parts === [] ? $at->lookup->title : self::titleOf($field, $resolver);
                $message = Values::get($entry, 'message');
                $target = new Position([...$at->path, ...$parts], self::lookup([...$at->lookup->mpath, ...$parts], $scopes, $title, is_string($message) ? $message : null));
                if ($parts === []) {
                    $target->listTitle = $at->listTitle;
                    $target->openKey = $at->valueKey();
                }
                // The entry's own params, read only now that it reports, never over refine or title.
                $params = Values::get($entry, 'params');
                $params = $params instanceof \stdClass ? self::entryParams($params, $value, $run->read) : [];
                self::report($run, $target, 'refine', $params + ['refine' => Values::get($entry, 'key')]);
            }
        };
    }

    /**
     * Whether an issue of shape sits at or inside one of the paths an entry waits on.
     *
     * @param array<int, array<int, string|int>> $found
     * @param array<int, array<int, string>> $waits
     */
    private static function waitsFor(array $found, array $waits): bool
    {
        foreach ($found as $path) {
            foreach ($waits as $wait) {
                if (count($path) < count($wait)) continue;
                $inside = true;
                foreach ($wait as $index => $part) {
                    if ((string) $path[$index] !== $part) {
                        $inside = false;
                        break;
                    }
                }
                if ($inside) return true;
            }
        }
        return false;
    }

    /**
     * The shape of a node's lists and reading keywords, when one holds anything else.
     */
    private static function unknownShape(array $vars): ?string
    {
        foreach (self::LIST_KEYWORDS as $keyword) {
            if (array_key_exists($keyword, $vars) && !Values::isList($vars[$keyword])) return $keyword;
        }
        foreach (self::READING_KEYWORDS as $keyword => $allowed) {
            if (array_key_exists($keyword, $vars) && !in_array($vars[$keyword], $allowed, true)) return $keyword;
        }
        if (!array_key_exists('dependentRequired', $vars)) return null;
        $dependent = $vars['dependentRequired'];
        if (!$dependent instanceof \stdClass) return 'dependentRequired';
        foreach (Values::entries($dependent) as $key => $brings) {
            if (!Values::isList($brings)) return 'dependentRequired.'.$key;
        }
        return null;
    }

    /**
     * What a node holds that this release cannot read, a key or a format, or null. Keys under
     * annotations and messages are not keywords, so a newer annotation never fails a schema.
     *
     * @return array{code: string, keyword: string, format?: string}|null
     */
    private static function unsupportedKeyword(\stdClass $node): ?array
    {
        $reads = false;
        $vars = get_object_vars($node);
        foreach ($vars as $key => $value) {
            if (!isset(self::KNOWN_SET[$key])) return ['code' => 'schema_keyword_unsupported', 'keyword' => (string) $key];
            $reads = $reads || ($value instanceof \stdClass && isset(Keywords::READABLE[$key]));
        }
        $read = self::unknownShape($vars) ?? ($reads ? Keywords::unsupportedRead($node) : null);
        if ($read !== null) return ['code' => 'schema_keyword_unsupported', 'keyword' => $read];
        if (array_key_exists('format', $vars) && !Formats::knows($node->format)) {
            return ['code' => 'schema_keyword_unsupported', 'keyword' => 'format', 'format' => is_string($node->format) ? $node->format : Values::stringify($node->format)];
        }
        return null;
    }

    /**
     * Compiles a schema node into a validator, with its messages and title in scope.
     *
     * @param mixed $node
     */
    public static function compileNode($node, Store $resolver): Closure
    {
        $validate = self::compileKnownNode($node, $resolver);
        if (!$node instanceof \stdClass || !(self::isFilled($node->mutations ?? null) || self::isFilled($node->issues ?? null))) return $validate;
        $self = self::weak($node);
        return static function ($value, Run $run, Position $at) use ($validate, $self, $resolver): void {
            $construct = self::unsupportedConditions($self(), $resolver);
            if ($construct === null) {
                $validate($value, $run, $at);
                return;
            }
            $resolver->fail(['code' => 'schema_keyword_unsupported', 'schema' => $run->schema, 'keyword' => 'conditions', 'construct' => $construct]);
            self::report($run, $at, 'refineError', []);
        };
    }

    /** @param mixed $list */
    private static function isFilled($list): bool
    {
        return is_array($list) && $list !== [] && Values::isList($list);
    }

    /** What each node's mutations and issue entries hold that the SDK does not know, once asked, null for nothing. @var \WeakMap<\stdClass, string|null>|null */
    private static ?\WeakMap $unknownConditions = null;

    /**
     * The first construct in a node's mutations' and issue entries' conditions that the SDK does not know, or null. Such
     * conditions would not match, so a rule that tightens what the node accepts would let through what it refuses: the
     * node fails closed instead.
     */
    private static function unsupportedConditions(\stdClass $node, Store $resolver): ?string
    {
        self::$unknownConditions ??= new \WeakMap();
        if (isset(self::$unknownConditions[$node])) return self::$unknownConditions[$node] === false ? null : self::$unknownConditions[$node];
        $found = null;
        foreach ([$node->mutations ?? null, $node->issues ?? null] as $list) {
            if (!is_array($list)) continue;
            foreach ($list as $entry) {
                $construct = $entry instanceof \stdClass ? $resolver->unsupported($entry->conditions ?? null) : null;
                if ($construct !== null) {
                    $found = $construct;
                    break 2;
                }
            }
        }
        self::$unknownConditions[$node] = $found ?? false;
        return $found;
    }

    private static function compileKnownNode($node, Store $resolver): Closure
    {
        if (!$node instanceof \stdClass) return self::nothing();
        // A keyword from a newer release fails the node closed, rather than letting through what its rule would refuse.
        $unsupported = self::unsupportedKeyword($node);
        if ($unsupported !== null) {
            return static function ($value, Run $run, Position $at) use ($unsupported, $resolver): void {
                $resolver->fail($unsupported + ['schema' => $run->schema]);
                self::report($run, $at, 'refineError', []);
            };
        }
        if (self::hasMutations($node)) return self::compileMutations($node, $resolver);

        $rules = self::compileRules($node, $resolver);
        $issues = Values::get($node, 'issues');
        if (Values::isList($issues) && $issues !== []) $rules = self::compileIssues($node, $rules, $resolver);
        $messages = Values::get($node, 'messages');
        $messages = $messages instanceof \stdClass ? $messages : null;
        $title = self::ownTitle(Values::get($node, 'annotations'));
        if ($messages === null && $title === null) return $rules;

        return static function ($value, Run $run, Position $at) use ($rules, $messages, $title): void {
            $rules($value, $run, $at->within($messages, $title));
        };
    }
}
