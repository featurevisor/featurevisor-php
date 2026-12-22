<?php

namespace Featurevisor\Schemas;

use Closure;
use Featurevisor\Schemas\Internal\Check;
use Featurevisor\Schemas\Internal\Dependents;
use Featurevisor\Schemas\Internal\Derived;
use Featurevisor\Schemas\Internal\Engine;
use Featurevisor\Schemas\Internal\FormData;
use Featurevisor\Schemas\Internal\Judged;
use Featurevisor\Schemas\Internal\Located;
use Featurevisor\Schemas\Internal\Messages;
use Featurevisor\Schemas\Internal\Paths;
use Featurevisor\Schemas\Internal\PathTree;
use Featurevisor\Schemas\Internal\PathStep;
use Featurevisor\Schemas\Internal\Position;
use Featurevisor\Schemas\Internal\Reading;
use Featurevisor\Schemas\Internal\Run;
use Featurevisor\Schemas\Internal\Sources;
use Featurevisor\Schemas\Internal\Store;
use Featurevisor\Schemas\Internal\Values;
use Featurevisor\Schemas\Internal\View;
use Featurevisor\Schemas\Internal\ViewShared;
use Featurevisor\Schemas\Internal\Views;
use Featurevisor\Schemas\Internal\Walk;

/**
 * A schema's handle, or a field's. Everything it does reads the current
 * datafile when it is used, so one handle stays right for the life of an
 * application or a worker.
 */
final class SchemaHandle
{
    /** How often defaults are read again under what they gave. Two that depend on each other never settle. */
    private const MAX_STARTING_ROUNDS = 10;
    /** How many field handles a handle keeps. */
    private const HANDLES_LIMIT = 1024;

    private Schemas $schemas;
    private string $key;
    /** @var array{messages?: array<string, mixed>, refine?: array<int, Refinement>, optionSources?: array<int, OptionSource>} */
    private array $options;
    /** @var array<string, array<string, mixed>>|null The form's messages, made when an issue first needs them. */
    private ?array $form = null;
    /** @var array<int, PathStep> */
    private array $steps;
    /** The dotted path, made when first read. */
    private ?string $path = null;
    private ?View $view;
    /** @var array<string, SchemaHandle> */
    private array $handles = [];
    /** @var array{version: string|null, revision: int, context: int|null, made: array<string, mixed>, described?: array<string, mixed>|null}|null */
    private ?array $memo = null;

    /**
     * @internal Get handles from Schemas and from other handles.
     * @param array{messages?: array<string, mixed>, refine?: array<int, Refinement>, optionSources?: array<int, OptionSource>} $options
     * @param array<int, PathStep> $steps
     */
    public function __construct(Schemas $schemas, string $key, array $options = [], array $steps = [], ?View $view = null)
    {
        $this->schemas = $schemas;
        $this->key = $key;
        $this->options = $options;
        $this->steps = $steps;
        $this->view = $view;
    }

    /** The schema's key, such as "signUp". */
    public function key(): string
    {
        return $this->key;
    }

    /** The field's path in its schema, such as "address.city" or "items[].name", or empty for the schema. */
    public function path(): string
    {
        return $this->path ??= Paths::format($this->steps);
    }

    /** Its own key in the object it sits in, such as "city", or empty for the schema itself. */
    public function name(): string
    {
        return $this->steps === [] ? '' : $this->steps[count($this->steps) - 1]->part();
    }

    /**
     * Validates a value: arrays, objects with public properties, JsonSerializable objects and
     * primitives. Checks in code run in order, after the rules. The result's value is the value as
     * the rules read it: the value given when they read it as it is, and otherwise the arrays and
     * lists they changed it to, without what is excluded or blank, with text trimmed where the
     * rules say. The value given is never changed.
     *
     * @param mixed $value
     * @param array<string, mixed> $context Merged over the instance's context.
     */
    public function validate($value, array $context = []): SchemaResult
    {
        $input = Values::plain($value);
        // The rules run in the schema's evaluation, and checks in code after it.
        [$run, $located, $read] = $this->answered($context, $input);
        $checks = $located !== null ? $this->checks() : [];
        $issues = $checks === [] ? $run->issues : $this->runChecks($run, $located, $checks, $context);
        if ($issues !== []) return new SchemaResult($value, $issues);
        // Most values are read as given, so the value given goes back as it is.
        if ($read === $input) return new SchemaResult($value, []);
        return new SchemaResult($read === Values::absent() ? null : Values::result($read), []);
    }

    /**
     * Whether a value passes, checks in code included.
     *
     * @param mixed $value
     * @param array<string, mixed> $context
     */
    public function isValid($value, array $context = []): bool
    {
        return $this->validate($value, $context)->isValid();
    }

    /**
     * The value as the rules read it, or a SchemaException with the issues found.
     *
     * @param mixed $value
     * @param array<string, mixed> $context
     * @return mixed
     */
    public function parse($value, array $context = [])
    {
        $result = $this->validate($value, $context);
        if (!$result->isValid()) throw new SchemaException($this->key, $result->issues);
        return $result->value;
    }

    /**
     * The handle for a field at a path, such as "address.city", "items[].name" or "labels.*", or a row's index as a whole
     * number.
     *
     * @param string|int $path
     */
    public function field($path): self
    {
        // A row's index, as a path writes it, which every SDK holds in a 32 bit integer.
        if (is_int($path)) {
            if ($path < 0 || $path > 999999999) throw new \TypeError("field takes a path as text, or a row's index as a whole number from 0 to 999999999, not ".$path.'.');
            $path = (string) $path;
        } elseif (!is_string($path)) {
            throw new \TypeError("field takes a path as text, or a row's index as a whole number, not ".(is_object($path) ? get_class($path) : gettype($path)).'.');
        }
        return $this->handle($path, static fn(): array => Paths::parse($path));
    }

    /**
     * The handle for one of an object's fields by its key, the same handle `field`
     * gives when the key reads as itself, and its own for a key such as "a.b",
     * "*" or "2024", which a path would read otherwise.
     */
    private function child(string $key): self
    {
        if (Paths::readsAsKey($key)) return $this->field($key);
        return $this->handle("\0".$key, static fn(): array => [new PathStep(PathStep::KEY, $key)]);
    }

    /**
     * The same handle with an input, such as the values a form has so far: its
     * members describe the rules with every mutation whose conditions match that
     * input, and the context, applied at every depth. A view made from a view keeps
     * that view's context, under the one given here.
     *
     * @param mixed $input
     * @param array<string, mixed> $context
     */
    public function withInput($input, array $context = []): self
    {
        return $this->viewing(Values::plain($input), $context);
    }

    /**
     * The same handle with values already in the package's JSON model. A field of a view keeps the view's whole input,
     * with this field's value replaced, so the mutations around it still see the rest. One that names no single place
     * starts at itself.
     *
     * @param mixed $values
     * @param array<string, mixed> $context
     */
    private function viewing($values, array $context): self
    {
        $view = $this->view;
        $inside = $view !== null ? array_slice($this->steps, $view->start) : [];
        $placed = $view !== null && Views::placeable($view->values, $inside)
            && array_reduce($inside, static fn(bool $all, PathStep $step): bool => $all && ($step->kind === PathStep::KEY || $step->kind === PathStep::INDEX), true);
        $own = $view !== null ? array_merge($view->context, $context) : $context;
        return new self($this->schemas, $this->key, $this->options, $this->steps, $placed
            ? new View(Views::place($view->values, $inside, $values), $own, $view->start)
            : new View($values, $own, count($this->steps)));
    }

    /**
     * The fields, relative to this handle, that its mutations' and issues' conditions read.
     *
     * @return array<int, string>
     */
    public function reads(): array
    {
        $own = $this->derive('reads', fn(): array => Views::readsOf($this->written(), $this->store()), false) ?? [];
        $extra = [];
        foreach ($this->checkPaths() as ['reads' => $reads]) {
            foreach ($reads as $steps) {
                $read = Dependents::canonicalRead($steps);
                if (!in_array($read, $own, true) && !in_array($read, $extra, true)) $extra[] = $read;
            }
        }
        return $extra === [] ? $own : [...$own, ...$extra];
    }

    /**
     * The field each check of the schema's handle is on, as steps and as they are written, and what it says it reads.
     * A handle's checks never change, so their paths are read once.
     *
     * @return array<int, array{steps: array<int, PathStep>, target: string, reads: array<int, array<int, PathStep>>, heads: array<string, bool>|null}>
     */
    private function checkPaths(): array
    {
        if ($this->steps !== []) return [];
        if ($this->checkPaths !== null) return $this->checkPaths;
        $found = [];
        foreach ([...($this->options['optionSources'] ?? []), ...($this->options['refine'] ?? [])] as $owner) {
            $steps = Paths::parse($owner->path);
            $reads = array_map(static fn(string $read): array => Paths::parse($read), $owner->reads);
            $found[] = ['steps' => $steps, 'target' => Paths::format($steps), 'reads' => $reads, 'heads' => self::headsOf([$steps, ...$reads])];
        }
        return $this->checkPaths = $found;
    }

    /** @var array<int, array{steps: array<int, PathStep>, target: string, reads: array<int, array<int, PathStep>>, heads: array<string, bool>|null}>|null */
    private ?array $checkPaths = null;

    /**
     * The keys paths start with, or null where one is empty or starts with anything else.
     *
     * @param array<int, array<int, PathStep>> $paths
     * @return array<string, bool>|null
     */
    private static function headsOf(array $paths): ?array
    {
        $heads = [];
        foreach ($paths as $steps) {
            $first = $steps[0] ?? null;
            if ($first === null || $first->kind !== PathStep::KEY) return null;
            $heads[$first->key] = true;
        }
        return $heads;
    }

    /**
     * The hash the build wrote for the schema, which names the rules that answer, or null when the
     * datafile has no such schema. A field's handle gives its schema's.
     */
    public function hash(): ?string
    {
        $hash = Values::get($this->store()->node($this->key), 'hash');
        return is_string($hash) ? $hash : null;
    }

    /** Text that changes whenever the same value could validate otherwise. */
    public function version(): string
    {
        $store = $this->store();
        $version = $store->contextualVersion($this->key, $this->view !== null ? $this->view->context : []);
        return $version ?? (string) ($store->api['getRevision'])();
    }

    /**
     * The fields, relative to this handle, whose rules read the field at a path, so a form validates
     * them again when it changes: where a mutation's or an issue entry's conditions read it, the
     * fields that mutation changes and the field that entry reports at, matching now or not. A field
     * told of what is inside it, such as a list whose items may not repeat, is one of what is inside.
     * A row's path, such as "items.2.room", gives that row's fields, "items.2.price", and a key of an
     * open object that key's.
     *
     * @return array<int, string>
     */
    public function dependents(string $path): array
    {
        $own = Paths::parse($path);
        // No form holds a field so deep, so a path a request makes up costs nothing.
        if (count($own) > Paths::MAX_STEPS) return [];
        $known = $this->derive('dependents', fn(): array => Dependents::dependentsOf($this->written(), $this->store()), false);
        $general = Store::withOpenKeys($own, $this->written(), $this->store());
        $read = Dependents::canonicalRead($general);
        $canonical = Paths::parse($read);
        $within = static fn(string $inner): bool => strlen($inner) > strlen($read)
            && str_starts_with($inner, $read)
            && ($inner[strlen($read)] === '.' || $inner[strlen($read)] === '[')
            && Paths::startsWith(Paths::parse($inner), $canonical);
        $outside = static fn(string $dependent): bool => !Paths::startsWith(Paths::parse($dependent), $own);
        $named = static function (array $index) use ($own, $general, $read, $within, $outside): array {
            $at = static fn(string $key): array => array_map(static fn(string $dependent): string => Dependents::placeDependent($dependent, $key, $own), $index[$key] ?? []);
            // A change inside what a rule reads changes what it reads, so what reads around this field is a dependent
            // too, the nearest first and never the whole value. Only the prefixes are looked up, not the whole index.
            $around = [];
            for ($length = count($own) - 1; $length > 0; $length--) {
                foreach ($at(Dependents::canonicalRead(array_slice($general, 0, $length))) as $dependent) $around[] = $dependent;
            }
            // A change here changes everything inside it, so what reads a field inside is a dependent too, except the
            // fields at or inside this one, which validating it covers.
            $inner = [];
            foreach ($index as $key => $unused) {
                if ($within((string) $key)) {
                    foreach ($at((string) $key) as $dependent) $inner[] = $dependent;
                }
            }
            $self = Paths::format($own);
            return array_values(array_unique([
                ...array_filter($at($read), static fn(string $dependent): bool => $dependent !== $self),
                ...array_filter([...$around, ...$inner], $outside),
            ]));
        };
        $list = $known !== null ? $named($known['index']) : [];
        // What a check in code or an option source reads makes its field one to validate again, named as the check names
        // it. One that reads its own field across rows or keys, such as a unique email, makes the fields of the others
        // dependents. A check can name any one row or key, which a schema's rules cannot, so its paths are compared by
        // step.
        $checks = $this->checkPaths();
        if ($checks === []) return $list;
        $changed = array_map(static fn(string $field): array => Paths::parse($field), $list);
        $reached = $known !== null ? array_map(static fn(string $field): array => Paths::parse($field), $named($known['reaching'])) : [];
        // A check also waits while a field it reads, or its own, is malformed, so what changes the rules there changes
        // its answer.
        $waitsFor = static function (array $steps) use ($changed, $reached): bool {
            foreach ($changed as $field) {
                if (count($field) >= count($steps) && self::meets($steps, $field)) return true;
            }
            foreach ($reached as $field) {
                if (self::meets($steps, $field)) return true;
            }
            return false;
        };
        // Asked for every row or key at once, the field of the others is the field itself.
        $others = null;
        foreach ($own as $step) {
            if ($step->kind === PathStep::ITEMS || $step->kind === PathStep::VALUES) $others = $read;
        }
        $heads = self::headsOf([$own, ...$changed, ...$reached]);
        foreach ($checks as ['steps' => $steps, 'target' => $target, 'reads' => $reads, 'heads' => $starts]) {
            // Paths that start with other keys never meet, so most checks of a large form are passed over.
            if ($heads !== null && $starts !== null && array_intersect_key($heads, $starts) === []) continue;
            if (in_array($target, $list, true) || (Paths::startsWith($steps, $own) && $target !== $others)) continue;
            $asked = (count($steps) < count($own) && self::meets($steps, $own)) || $waitsFor($steps);
            foreach ($reads as $at) {
                if ($asked) break;
                $asked = self::meets($at, $own) || $waitsFor($at);
            }
            if ($asked) $list[] = $target;
        }
        return $list;
    }

    /**
     * Every field required now, relative to this handle, under the mutations that match its input and
     * context, inside the objects and rows the input holds, by dots with each row's index, and those
     * of them without a value. It describes, and validates nothing. Without an input, the fields the
     * value itself requires, all missing.
     */
    public function progress(): SchemaProgress
    {
        $made = $this->derive('progress', function (): SchemaProgress {
            $store = $this->store();
            $root = $store->resolve($this->key);
            if ($root === null) return new SchemaProgress();
            $view = $this->view;
            return $store->read($this->key, $view !== null ? $view->context : [], function (array $context, Closure $match, callable $read) use ($store, $root, $view): SchemaProgress {
                $matching = Views::adjuster($match);
                $adjust = $view !== null ? Views::adjustOnce($matching, $this->sharedOf($view)->adjusted) : $matching;
                $walk = $view !== null ? new Walk($this->valuesOf($view, $root[0], $adjust), $view->start, $adjust) : null;
                $field = Store::locate($store, $root[0], $this->steps, [], [], $walk);
                if ($field === null) return new SchemaProgress();
                $result = Views::progressOf($field->node, $view !== null ? $field->value : new \stdClass(), $adjust, $store, $read);
                return new SchemaProgress($result['required'], $result['missing']);
            });
        }, false);
        return $made ?? new SchemaProgress();
    }

    /** Whether the field does not apply now, itself or with one it sits in: not judged, and not sent. */
    public function excluded(): bool
    {
        return $this->derive('excluded', static fn($node, bool $required, ?array $described): bool => (bool) ($described['excluded'] ?? false)) ?? false;
    }

    /**
     * In a view, its input as the rules read it: without what is excluded or blank, with text trimmed
     * where the rules say, and null outside a view, which has nothing to send. A field's is its part
     * of that, or null for one that is not there.
     *
     * @return mixed
     */
    public function payload()
    {
        $value = $this->derive('payload', static fn($node, bool $required, ?array $described) => $described['value'] ?? Values::absent());
        return $value === null || $value === Values::absent() ? null : Values::result($value);
    }

    /**
     * The values a form starts with: what a saved record holds, then each field's default for the keys
     * it lacks. A default can follow what another field starts with, as its mutation says, so they are
     * read again under the values they gave until they give the same. No record, and a record saved as
     * null, both start from the defaults.
     *
     * @param mixed $saved
     * @param array<string, mixed> $context
     * @return mixed
     */
    public function startingValues($saved = null, array $context = [])
    {
        // Nothing says which of a record's keys are the schema's before a datafile has it.
        if ($this->store()->entry($this->key) === null) return new \stdClass();
        $given = $saved === null ? Values::absent() : Values::plain($saved);
        $above = $this->steps === [] ? [$this->key] : [];
        $start = fn($values) => $this->viewing($values, $context)->start($given, $above);
        $values = $start($given);
        for ($round = 1; $round < self::MAX_STARTING_ROUNDS; $round++) {
            $next = $start($values);
            if ($next === $values || Values::same($next, $values)) break;
            $values = $next;
        }
        if ($values === Values::absent()) return $this->renderAs() === 'object' ? new \stdClass() : null;
        return Values::result($values);
    }

    /**
     * What this field starts with, from its saved value or its default, or the absent marker for neither.
     * `$above` holds the schemas it sits in, by key. One that comes back to itself, such as a tree,
     * starts one level deep where nothing is saved, with what a default `$written` in it holds left as
     * it is, and goes no deeper than validating does where it is saved.
     *
     * @param mixed $saved
     * @param array<int, string> $above
     * @return mixed
     */
    private function start($saved, array $above, bool $written = false, bool $optional = false)
    {
        $absent = Values::absent();
        // What it takes to start the field, worked out together, since each field is asked once for every round,
        // and once for every row of a schema whose rules cannot differ between rows.
        $store = $this->store();
        $static = $store->isStatic($this->key);
        $canonical = $static ? Dependents::canonicalRead($this->steps) : '';
        $store->sync();
        $field = $static ? ($store->starts[$this->key][$canonical] ?? null) : null;
        if ($field === null) {
            $field = $this->derive('start', function ($node): array {
                $store = $this->store();
                $renderAs = Derived::renderAs($node, $store);
                $object = $renderAs === 'object';
                return [
                    'references' => Views::referencesOf($node, $store),
                    'default' => Values::child(Engine::annotationsOf($node, $store), 'default'),
                    'renderAs' => $renderAs,
                    'wantsObject' => $object || Derived::wantsObject($node, $store),
                    'keys' => $object ? Derived::fieldKeys($node, $store) : [],
                    'open' => $object && Derived::allowsOtherKeys($node, $store),
                ];
            }) ?? ['references' => [], 'default' => $absent, 'renderAs' => null, 'wantsObject' => false, 'keys' => [], 'open' => false];
            if ($static && $store->entry($this->key) !== null) {
                if (count($store->starts[$this->key] ?? []) >= 1024) $store->starts[$this->key] = [];
                $store->starts[$this->key][$canonical] = $field;
            }
        }
        $references = $field['references'];
        if (($written || $saved === $absent) && array_intersect($references, $above) !== []) return $saved;
        if (count($above) >= Engine::MAX_REFERENCE_DEPTH) return $saved;
        $above = array_merge($above, $references);
        $given = $saved === $absent ? self::copied($field['default']) : $saved;
        $written = $written || $saved === $absent;
        // Saved as nothing, which a form shows as an empty input, and never as the default.
        if ($given === null) return $absent;
        $renderAs = $field['renderAs'];
        if ($renderAs === 'list' && is_array($given) && Values::isList($given)) {
            $rows = [];
            foreach ($given as $index => $row) {
                $rows[] = $row === null ? $row : $this->field((string) $index)->start($row, $above, $written);
            }
            return $rows;
        }
        // An empty PHP array is an empty object where a schema wants one, as `$request->all()` gives for an empty form.
        if ($given === [] && $field['wantsObject']) $given = new \stdClass();
        if ($renderAs !== 'object' || ($given !== $absent && !$given instanceof \stdClass)) return $given;

        $values = new \stdClass();
        // An object nothing was saved for starts only where the object around it requires it.
        $constraints = $this->fieldConstraints();
        $keep = function (string $key, $value, bool $listed = true) use ($values, $above, $written, $absent, $constraints): void {
            $optional = $listed && !(isset($constraints[$key]) && $constraints[$key]->required);
            $child = $this->child($key);
            // An optional object saved with no value, as a form keeps an untouched group, starts as one nothing was saved for.
            $saved = $optional && $child->readsAsNothing($value) ? $absent : $value;
            $own = $saved === null ? $absent : $child->start($saved, $above, $written, $optional);
            if ($own !== $absent) $values->{$key} = $own;
        };
        $keys = $field['keys'];
        foreach ($keys as $key) $keep($key, Values::child($given, $key));
        // Any other key is one the schema allows, or one it would refuse the whole form for. Somebody added it, so it
        // stays whatever it holds.
        if ($given instanceof \stdClass && $field['open']) {
            foreach (Values::keys($given) as $key) {
                if (!in_array($key, $keys, true)) $keep($key, $given->{$key}, false);
            }
        }
        return $given instanceof \stdClass || (!$optional && get_object_vars($values) !== []) ? $values : $absent;
    }

    /**
     * Whether a saved value is an object that holds no value, as an untouched group does: empty, or with every value
     * blank as reading reads it. An excluded field's value is a value, since it starts with it for when it applies.
     *
     * @param mixed $saved
     */
    private function readsAsNothing($saved): bool
    {
        if ($saved === []) return (bool) $this->derive('wantsObject', fn($node): bool => Derived::wantsObject($node, $this->store()));
        if (!$saved instanceof \stdClass) return false;
        if (get_object_vars($saved) === []) return true;
        $store = $this->store();
        if (!$store->readsInput($this->key)) return false;
        $node = $this->derive('node', static fn($described) => $described);
        $read = (new Reading(static fn($node) => $node, $store, true))->read($node, $saved);
        return $read instanceof \stdClass && get_object_vars($read) === [];
    }

    /**
     * A copy of a value from the datafile, which every handle shares, for a form to change.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function copied($value, int $depth = 0)
    {
        if ($depth > Values::MAX_TEXT_DEPTH) return $value;
        if (is_array($value)) return array_map(static fn($item) => self::copied($item, $depth + 1), $value);
        if (!$value instanceof \stdClass) return $value;
        $copy = new \stdClass();
        foreach (get_object_vars($value) as $key => $item) $copy->{(string) $key} = self::copied($item, $depth + 1);
        return $copy;
    }

    /**
     * Its annotations, over those of a schema its field references.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        // With `readOnly` where an object it sits in is read only.
        return $this->derive('annotations', function ($node, bool $required, ?array $described): array {
            $own = Derived::annotations($node, $this->store());
            return $described !== null && ($described['readOnly'] ?? false) && ($own['readOnly'] ?? null) !== true ? $own + ['readOnly' => true] : $own;
        }) ?? [];
    }

    /**
     * The keys of an object's fields, in its order.
     *
     * @return array<int, string>
     */
    private function fieldKeys(): array
    {
        return $this->derive('fieldKeys', fn($node): array => Derived::fieldKeys($node, $this->store())) ?? [];
    }

    /**
     * An object's fields' handles, in its order, or none for any other value.
     *
     * @return array<int, SchemaHandle>
     */
    public function fields(): array
    {
        return array_map(fn(string $field): self => $this->child($field), $this->fieldKeys());
    }

    /** The HTML validation attributes its rules imply, with required from the object it sits in. */
    public function constraints(): FieldConstraints
    {
        return $this->derive('constraints', fn($node, bool $required): FieldConstraints => Derived::constraints($node, $required, $this->store())) ?? new FieldConstraints();
    }

    /**
     * An object's fields' constraints by dot path, such as "address.city".
     *
     * @return array<string, FieldConstraints>
     */
    public function fieldConstraints(): array
    {
        return $this->derive('fieldConstraints', fn($node): array => Derived::fieldConstraints($node, $this->store())) ?? [];
    }

    /**
     * The choices the field allows, in the order its rules list them, empty when it lists none.
     *
     * @return array<int, SchemaOption>
     */
    public function options(): array
    {
        return $this->derive('options', fn($node): array => Derived::options($node, $this->store())) ?? [];
    }

    /**
     * An object's fields' choices by dot path, for the fields that list some.
     *
     * @return array<string, array<int, SchemaOption>>
     */
    public function fieldOptions(): array
    {
        return $this->derive('fieldOptions', fn($node): array => Derived::fieldOptions($node, $this->store())) ?? [];
    }

    /**
     * The schema's own choice for a value, or null.
     *
     * @param mixed $value
     */
    public function option($value): ?SchemaOption
    {
        $value = Values::plain($value);
        foreach ($this->options() as $option) {
            if (Values::same($option->schemaValue(), $value)) return $option;
        }
        return null;
    }

    /** What the rules say the field renders as, such as "text", "select" or "date", or null for a oneOf of shapes. */
    public function renderAs(): ?string
    {
        return $this->derive('renderAs', fn($node): ?string => Derived::renderAs($node, $this->store()));
    }

    /**
     * What a form posts, read by this schema's types: names as `address.city`, `items.0.name` or
     * `items[0].name` nest, and `tags[]` adds an item. Give it the raw body of the request, such as
     * `file_get_contents('php://input')`, since PHP's `$_POST` has already turned `a.b` into `a_b` and
     * `a[0][b]` into nested arrays. A list of [name, value] pairs works too, for names that come from
     * somewhere else. Names the schema has no field for are left out.
     *
     * @param string|array<mixed> $data A body, an array of names with texts as a framework hands one over, or a list of [name, value] pairs, which anything else throws on.
     * @return mixed
     */
    public function fromFormData($data, array $context = [])
    {
        if (is_string($data)) {
            $entries = FormData::parseBody($data);
        } elseif (is_array($data) && !Values::isList($data)) {
            // The array a framework hands over, such as $_POST or $request->all(): a name holds text, or a list of texts.
            $entries = FormData::fromMap($data);
        } else {
            // A list of [name, value] pairs.
            $entries = [];
            $list = Values::isList($data);
            foreach ($list ? $data : [] as $pair) {
                if (!is_array($pair) || !Values::isList($pair) || count($pair) !== 2 || !is_string($pair[0]) || !is_string($pair[1])) {
                    $list = false;
                    break;
                }
                $entries[] = [FormData::clean($pair[0]), FormData::clean($pair[1])];
            }
            if (!$list) throw new \InvalidArgumentException('Form data is the raw body as a string, an array of names with texts, or a list of [name, value] pairs of strings');
        }
        // It starts from no input at its own place, whatever a view holds there, so a body reads the same however it is
        // reached. Around a field of a view, the view's input stays.
        $reading = $this->viewing(Values::absent(), $context)->readForm($entries);
        // Mutations can bring fields a form posts, such as a variant for business accounts, and the variant a value chooses
        // says how a field several share reads, so it is read again under a view of what it read, until a reading comes
        // back. Readings that go round stop at the first one seen again.
        if (!$this->store()->readsFormAgain($this->key)) return Values::result($reading['value']);
        $seen = [Values::textOf($reading['value'])];
        for ($round = 1; $round < self::MAX_STARTING_ROUNDS; $round++) {
            $reading = $this->viewing($reading['value'], $context)->readForm($entries, $reading['rows']);
            $text = Values::textOf($reading['value']);
            if (in_array($text, $seen, true)) break;
            $seen[] = $text;
        }
        return Values::result($reading['value']);
    }

    /**
     * What a form posted, read in this handle's view, whose input is the last reading: each name is found as validating
     * walks to it, under the mutations that match the last reading and the context, in the variant it chooses. `$rows`
     * says where the last reading's rows sit.
     *
     * @param array<int, array{0: string, 1: string}> $entries
     * @param array<string, mixed>|null $rows
     * @return array{value: mixed, rows: array<string, mixed>|null}
     */
    private function readForm(array $entries, ?array $rows = null): array
    {
        $store = $this->store();
        $root = $store->resolve($this->key);
        $view = $this->view;
        if ($root === null || $view === null) return ['value' => new \stdClass(), 'rows' => null];
        return $store->read($this->key, $view->context, function (array $context, Closure $match, callable $read) use ($store, $root, $view, $entries, $rows): array {
            $adjust = Views::adjustOnce(Views::adjuster($match), $this->sharedOf($view)->adjusted);
            $field = Store::locate($store, $root[0], $this->steps, [], [], new Walk($this->valuesOf($view, $root[0], $adjust), $view->start, $adjust));
            if ($field === null) return ['value' => new \stdClass(), 'rows' => null];
            return FormData::read($field->node, $entries, $store, ['value' => $field->value, 'adjust' => $adjust, 'rows' => $rows, 'read' => $store->readsValues($this->key) ? $read : null]);
        });
    }

    /** Whether an option source suggests choices for this field. */
    public function canSearch(): bool
    {
        return $this->source('search') !== null;
    }

    /**
     * Suggestions from the field's option source for a query, empty without a source that searches.
     *
     * @param array<string, mixed> $context
     * @return array<int, SchemaOption>
     */
    public function search(string $query, array $context = []): array
    {
        $source = $this->source('search');
        if ($source === null || $source->search === null) return [];
        $answer = ($source->search)($query, $this->checkInfo($context));
        if (!is_array($answer)) throw new \UnexpectedValueException('The search of option source "'.$source->key.'" must return a list');
        $options = [];
        foreach ($answer as $item) {
            if ($item instanceof SchemaOption) {
                $options[] = $item;
                continue;
            }
            $item = Values::native(Values::plain($item));
            if (!is_array($item) || Values::isList($item)) {
                $options[] = new SchemaOption($item);
                continue;
            }
            // An array without a value, such as ['id' => 1, 'name' => 'Utrecht'], would vanish from the list unseen.
            if (!array_key_exists('value', $item)) {
                throw new \UnexpectedValueException('The search of option source "'.$source->key.'" must return values, or arrays with a value');
            }
            $options[] = new SchemaOption($item['value'], $item);
        }
        return $options;
    }

    /**
     * The choice for a value: the schema's own, or else the one the field's option source finds, or null.
     *
     * @param mixed $value
     * @param array<string, mixed> $context
     */
    public function lookup($value, array $context = []): ?SchemaOption
    {
        $own = $this->option($value);
        if ($own !== null) return $own;
        $source = $this->source('lookup');
        if ($source === null || $source->lookup === null) return null;
        $value = Values::native(Values::plain($value));
        $answer = ($source->lookup)($value, $this->checkInfo($context));
        if (!self::isFound($answer)) return null;
        $answer = Values::native(Values::plain($answer));
        return new SchemaOption($value, is_array($answer) && !Values::isList($answer) ? $answer : []);
    }

    /**
     * Calls back when the handle's version changes, with a datafile that changes the schema or a change of the context
     * or sticky values its rules read, until the returned callable is called.
     *
     * @param callable(): void $listener
     * @return callable(): void
     */
    public function subscribe(callable $listener): callable
    {
        $version = $this->version();
        return $this->schemas->listen(function () use (&$version, $listener): void {
            $current = $this->version();
            if ($current === $version) return;
            $version = $current;
            $listener();
        });
    }

    private function store(): Store
    {
        return $this->schemas->store();
    }

    /**
     * Runs the callback with a run in a read of the schema, so modules' beforeEvaluation
     * sees it and its conditions read the context they leave, for what answers nothing on
     * its own. A view's context comes first, with one given to the call merged over it.
     *
     * @param array<string, mixed> $given
     * @return mixed
     */
    private function evaluated(array $given, Closure $callback)
    {
        return $this->store()->read($this->key, $this->contextFor($given), fn(array $context, Closure $match, callable $read) => $callback($this->run($context, $match, $read)));
    }

    /**
     * Validates a value against the schema's rules in the schema's evaluation, as an answer,
     * so modules see the validation through every phase and observers count it, and answers
     * from what comes back: valid drops the rules' issues, and an evaluation that failed, or
     * any other answer with no issue to show, fails the value closed, since no value can be
     * shown to meet rules that could not be read. The value read is what the rules judged, which
     * is what a valid one answers with: a field that does not apply is never judged, so it is
     * never handed on either.
     *
     * @param mixed $value
     * @param array<string, mixed> $given
     * @return array{0: Run, 1: Located|null, 2: mixed}
     */
    private function answered(array $given, $value): array
    {
        $store = $this->store();
        $context = $this->contextFor($given);
        $run = null;
        $located = null;
        $read = $value;
        $evaluation = $store->evaluate($this->key, $context, function (array $context, Closure $match, callable $reads) use ($store, $value, &$run, &$located, &$read): array {
            // Resolved once, for the rules and the hash.
            $root = $store->resolve($this->key);
            $run = $this->run($context, $match, $reads, $store);
            $located = $this->applyRules($value, $run, $root);
            if ($located !== null && $run->reading !== null) $read = $run->reading->settled($located->node, $located->value);
            return $this->validationAnswer($run, $root);
        });
        if ($run === null) $run = $this->run($context, static fn(): bool => false, null);
        // An evaluation a module left without a reason answers nothing, so it fails as error does.
        $reason = $evaluation['reason'] ?? null;
        if ($reason === 'valid') {
            if ($run->issues !== []) $run->issues = [];
        } elseif ($reason === 'error' || !is_string($reason) || $run->issues === []) {
            $run->issues = [];
            $located = null;
            Engine::report($run, new Position([], Engine::lookup()), 'refineError', []);
            // Worded through the application's translator, as every other issue is.
            Engine::translate($run);
        }
        return [$run, $located, $read];
    }

    /**
     * What a validation of the schema's rules answers for modules: its reason, and each issue
     * by its path, its code and its mutation, never a value or a message. Every valid
     * validation of an entry shares one answer.
     *
     * @param array{0: \stdClass, 1: Closure, 2: array{reason: string, details: array<string, mixed>}}|null $root
     * @return array{reason: string, details: array<string, mixed>}
     */
    private function validationAnswer(Run $run, ?array $root): array
    {
        // A value passes only rules it found, so a valid run has a root.
        if (!$run->failed) return $root !== null ? $root[2] : ['reason' => 'schema_not_found', 'details' => ['valid' => true, 'issues' => []]];
        $issues = [];
        foreach ($run->issues as $issue) {
            $item = ['path' => $issue->path, 'code' => $issue->code];
            // An entry's key tells apart entries that report at one path. It is authored text, never a value.
            if ($issue->code === 'refine' && is_string($issue->params['refine'] ?? null)) $item['refine'] = $issue->params['refine'];
            if ($issue->mutation !== null) $item['mutation'] = $issue->mutation;
            $issues[] = $item;
        }
        if ($root === null) return ['reason' => 'schema_not_found', 'details' => ['valid' => false, 'issues' => $issues]];
        $hash = Values::get($root[0], 'hash');
        return ['reason' => 'invalid', 'details' => is_string($hash)
            ? ['valid' => false, 'hash' => $hash, 'issues' => $issues]
            : ['valid' => false, 'issues' => $issues]];
    }

    /**
     * A run of the schema's rules with the context its evaluation reads and its matcher.
     *
     * @param array<string, mixed> $context
     */
    private function run(array $context, Closure $match, ?callable $read, ?Store $store = null): Run
    {
        $store ??= $this->store();
        $run = new Run($this->key, new Sources($this->form ??= Messages::formMessages($this->options['messages'] ?? []), $this->schemas->appMessages(), MessageInfo::of($context)), $this->schemas->translator(), $match);
        $run->read = $read;
        [$reads, $run->always] = $store->shape($this->key);
        $run->reading = $reads ? new Reading(Views::adjuster($match, true, $run), $store) : null;
        return $run;
    }

    /**
     * The context a call evaluates with: a view's, with one given to the call merged over it.
     *
     * @param array<string, mixed> $given
     * @return array<string, mixed>
     */
    private function contextFor(array $given): array
    {
        return $this->view !== null ? array_merge($this->view->context, $given) : $given;
    }

    /**
     * What a source's functions get: the view's input as the rules read it, and the context.
     *
     * @param array<string, mixed> $context
     */
    private function checkInfo(array $context): CheckInfo
    {
        $store = $this->store();
        $view = $this->view;
        $root = $store->resolve($this->key);
        return $store->read($this->key, $this->contextFor($context), function (array $found, Closure $match) use ($view, $root, $context): CheckInfo {
            $input = null;
            if ($view !== null && $root !== null) {
                // A context of this call's own reads the input for this call alone.
                $own = $context !== [] ? $this->copyOf($view) : $view;
                $input = $this->valuesOf($own, $root[0], Views::adjuster($match));
            }
            return new CheckInfo(Values::native($input), $found);
        });
    }

    private function copyOf(View $view): View
    {
        return new View($view->values, $view->context, $view->start);
    }

    /**
     * A value read outside a view: as a field, which can be absent, or as a schema's own value or a list's item.
     *
     * @param mixed $node
     * @param mixed $value
     * @return mixed
     */
    private function readAlone($node, $value, Reading $reading)
    {
        $last = $this->steps === [] ? null : $this->steps[count($this->steps) - 1];
        if ($last === null || $last->kind === PathStep::INDEX || $last->kind === PathStep::ITEMS) return $reading->read($node, $value);
        $read = $reading->read((object) ['properties' => (object) ['field' => $node]], (object) ['field' => $value]);
        return Values::child($read, 'field');
    }

    /**
     * A view's values as the rules read them, from the handle `withInput` was called on.
     *
     * @param mixed $root
     * @param mixed $values
     * @return mixed
     */
    private function readView($root, $values, ?Reading $reading)
    {
        if ($reading === null) return $values;
        $from = $this->view->start;
        $start = $from === 0 ? (object) ['node' => $root] : Store::locate($this->store(), $root, array_slice($this->steps, 0, $from));
        return $start !== null ? $reading->read($start->node, $values) : $values;
    }

    /**
     * Where this handle's field sits in its schema, or null when the datafile lacks it. In a view, the
     * fields around it read the view's values, with the value being validated in the field's place.
     *
     * @param mixed $value
     * @param array{0: \stdClass, 1: Closure, 2: array<string, mixed>}|null $root The schema, resolved once for the validation.
     */
    private function locateField($value, Run $run, ?array $root): ?Located
    {
        if ($root === null) return null;
        $store = $this->store();
        $view = $this->view;
        $reading = $run->reading;
        // The schema itself, which most validations are of, has no path to follow.
        if ($view === null && $this->steps === [] && !$run->always) {
            $read = $reading === null ? $value : $reading->read($root[0], $value);
            return new Located($root[1], $root[0], $read);
        }
        $inside = $view !== null ? array_slice($this->steps, $view->start) : [];
        // A row far past the end of its list, or a path too long for any form, is judged alone rather than placed.
        $placeable = $view !== null && Views::placeable($view->values, $inside);
        $given = $view !== null ? Views::place($view->values, $inside, $value) : null;
        $holdsEntries = $placeable && $store->holdsEntries($this->key);
        // Reading the input and judging its entries cost as much as the whole form, so the fields that hold the view's
        // values share them.
        $judged = $view !== null && ($reading !== null || $holdsEntries) && $given === $view->values
            ? $this->judgedOf($view, $run->sources->info->context(), $root[0], $reading) : null;
        $values = $judged !== null ? $judged->values : ($view !== null ? $this->readView($root[0], $given, $reading) : null);
        // A condition that fails stops the walk, so the value fails closed and nothing words issues for nothing.
        $walk = $view !== null
            ? new Walk($values, $view->start, Views::adjuster($run->match, true))
            : ($run->always ? $this->plainWalk($run->match, true, $run) : null);
        $field = Store::locate($store, $root[0], $this->steps, [], [], $walk);
        if ($field === null) return null;
        $listTitle = $this->listTitleOf($root[0], $this->steps, $walk);
        // A path that names one place in a view has been read there. Any other is read alone.
        $placed = $placeable
            && array_reduce($inside, static fn(bool $all, PathStep $step): bool => $all && ($step->kind === PathStep::KEY || $step->kind === PathStep::INDEX), true);
        $read = $reading === null ? $value : ($placed ? $field->value : $this->readAlone($field->node, $value, $reading));
        $located = new Located($store->compile($field->node), $field->node, $read);
        $located->input = $this->isRootView() ? $values : $read;
        $located->mpath = $field->mpath;
        $located->scopes = $field->scopes;
        // An optional object the input does not hold, or that holds no values once read, asks for none of
        // its fields, as validating the whole input does not.
        $located->required = $field->required && !($placed && count($inside) > 1 && $field->around === Values::absent());
        $located->dependentOn = $field->dependentOn;
        $located->around = $field->around;
        $located->excluded = $field->excluded;
        $located->listTitle = $listTitle;
        $located->judged = $judged;
        // The entries of the objects around a field judge the view's whole input, as validating it would.
        if ($placed && $inside !== [] && $holdsEntries) {
            $start = $view->start === 0 ? (object) ['node' => $root[0], 'mpath' => [], 'scopes' => []] : Store::locate($store, $root[0], array_slice($this->steps, 0, $view->start));
            if ($start !== null) {
                $located->whole = [
                    $store->compile($start->node), $values, new Position([], Engine::lookup($start->mpath, $start->scopes)),
                    array_map(static fn(PathStep $step) => $step->kind === PathStep::INDEX ? (int) $step->index : (string) $step->key, $inside),
                ];
            }
        }
        return $located;
    }

    /**
     * The issues a field's own node cannot report: those the entries of the objects around it report about the field,
     * or a field inside it, judged on the view's whole input. Their paths start at the field, as its own do.
     *
     * @param array{0: Closure, 1: mixed, 2: Position, 3: array<int, string|int>} $whole
     */
    private function entriesAround(array $whole, Run $run, ?Judged $judged): void
    {
        [$validate, $value, $at, $inside] = $whole;
        $own = static function () use ($run): Run {
            $around = new Run($run->schema, $run->sources, $run->translate, $run->match);
            $around->read = $run->read;
            $around->always = $run->always;
            $around->reading = $run->reading;
            return $around;
        };
        // Every field of a form asks for the same input, so where its entries report is found once, and only the
        // fields they report about word them.
        if ($judged !== null) {
            if ($judged->entries === null) {
                $noting = $own();
                $noting->entries = new PathTree();
                $validate($value, $noting, $at);
                $judged->entries = $noting->entries;
            }
            if (!$judged->entries->reaches($inside)) return;
        }
        $around = $own();
        $around->entriesAbove = count($inside);
        $validate($value, $around, $at);
        foreach ($around->issues as $issue) {
            if ($issue->code !== 'refine' || !Paths::isAtOrInside($issue->path, $inside)) continue;
            $run->issues[] = new SchemaIssue($issue->message, array_slice($issue->path, count($inside)), $issue->code, $issue->params, $issue->schema, $issue->mutation);
            $run->failed = true;
        }
    }

    /** The node as the datafile holds it, whose every mutation and issue says what its rules read. */
    private function written()
    {
        $store = $this->store();
        $root = $store->resolve($this->key);
        $field = $root !== null ? Store::locate($store, $root[0], $this->steps) : null;
        return $field !== null ? $field->node : null;
    }

    /** How a handle outside a view walks: with the mutations that always apply, for a schema that has any. */
    private function plainWalk(?Closure $match = null, bool $failClosed = false, ?Run $run = null): ?Walk
    {
        $store = $this->store();
        // The mutations whose conditions read no input, answered in the schema's evaluation, or those that always apply where nothing answers.
        if ($match !== null && $store->contextMutates($this->key)) return new Walk(Values::absent(), 0, Views::adjuster(Views::contextOnly($match), $failClosed, $run), true);
        return $store->alwaysChanges($this->key) ? new Walk(Values::absent(), 0, Views::always(), true) : null;
    }

    /**
     * The node this handle describes, in a view with the matching mutations applied at every depth, and
     * whether the object it sits in requires it.
     *
     * @return array{node: mixed, required: bool, excluded: bool, readOnly: bool, value?: mixed}|null
     */
    private function describe(bool $reads): ?array
    {
        $store = $this->store();
        $root = $store->resolve($this->key);
        if ($root === null) return null;
        $view = $this->view;
        if ($view === null) {
            $described = function (?Closure $match, ?callable $read) use ($store, $root, $reads): ?array {
                $walk = $this->plainWalk($match);
                $field = Store::locate($store, $root[0], $this->steps, [], [], $walk);
                if ($field === null) return null;
                if (!$reads && $walk === null) return ['node' => $field->node, 'required' => $field->required, 'excluded' => $field->excluded, 'readOnly' => $field->readOnly, 'value' => $field->value];
                return [
                    'node' => Views::resolveTree($field->node, Values::absent(), $walk !== null ? $walk->adjust : static fn($node) => $node, $store, $read, null, true),
                    'required' => $field->required,
                    'excluded' => $field->excluded,
                    'readOnly' => $field->readOnly,
                ];
            };
            // What its keywords read, and the mutations that read the context alone, follow the context around it, with
            // no condition that reads the input matched.
            return $reads || $store->contextMutates($this->key)
                ? $store->read($this->key, [], static fn(array $context, Closure $match, callable $read) => $described($match, $reads ? $read : null))
                : $described(null, null);
        }
        // A view's mutations match in the schema's evaluation, with the view's context.
        return $store->read($this->key, $view->context, function (array $context, Closure $match, callable $read) use ($store, $root, $view, $reads): ?array {
            $adjust = Views::adjustOnce(Views::adjuster($match), $this->sharedOf($view)->adjusted);
            $field = Store::locate($store, $root[0], $this->steps, [], [], new Walk($this->valuesOf($view, $root[0], $adjust), $view->start, $adjust));
            return $field === null ? null : [
                'node' => Views::resolveTree($field->node, $field->value, $adjust, $store, $reads ? $read : null, $field->around, $field->open),
                'required' => $field->required,
                'excluded' => $field->excluded,
                'readOnly' => $field->readOnly,
                'value' => $field->value,
            ];
        });
    }

    /** What a view's handles share, made again once the datafile or the context has changed. */
    private function sharedOf(View $view): ViewShared
    {
        $store = $this->store();
        $entry = $store->entry($this->key);
        $version = $store->contextVersion().' '.$store->generation();
        if ($view->shared === null || $view->shared->entry !== $entry || $view->shared->version !== $version) $view->shared = new ViewShared($entry, $version);
        return $view->shared;
    }

    /**
     * What a view keeps of its own values for validating, made again when a module gives another context.
     *
     * @param array<string, mixed> $context
     * @param mixed $root
     */
    private function judgedOf(View $view, array $context, $root, ?Reading $reading): Judged
    {
        $shared = $this->sharedOf($view);
        if ($shared->judged !== null && $shared->judged->context === $context) return $shared->judged;
        return $shared->judged = new Judged($context, $this->readView($root, $view->values, $reading));
    }

    /**
     * A view's values as its rules read them, read once for all its handles.
     *
     * @param mixed $root
     * @return mixed
     */
    private function valuesOf(View $view, $root, Closure $adjust)
    {
        $store = $this->store();
        if (!$store->readsInput($this->key)) return $view->values;
        $shared = $this->sharedOf($view);
        if ($shared->read === null) $shared->read = ['values' => $this->readView($root, $view->values, new Reading($adjust, $store))];
        return $shared->read['values'];
    }

    /**
     * What a member derives from the node, kept until the datafile changes, or for a view the context or
     * sticky values, or for a schema whose keywords read the context. `$make` gets the node as the view
     * describes it, which is worked out once and only for what reads it, so `reads`, `dependents` and
     * `progress`, which read the schema as written, never pay for it.
     *
     * @template T
     * @param callable(mixed, bool, array<string, mixed>|null): T $make
     * @return T|null Null for a schema the datafile lacks.
     */
    private function derive(string $kind, callable $make, bool $describes = true)
    {
        $store = $this->store();
        if ($store->entry($this->key) === null) return null;
        $version = $store->version($this->key);
        $revision = $store->generation();
        // A view's mutations, and keywords that read, depend on the context and sticky values, so what is derived is kept until they change too.
        $context = $this->view !== null || $store->readsValues($this->key) || $store->contextMutates($this->key) ? $store->contextVersion() : null;
        if ($this->memo === null || $this->memo['version'] !== $version || $this->memo['revision'] !== $revision || $this->memo['context'] !== $context) {
            $this->memo = ['version' => $version, 'revision' => $revision, 'context' => $context, 'made' => []];
        }
        if (array_key_exists($kind, $this->memo['made'])) return $this->memo['made'][$kind];
        if ($describes && !array_key_exists('described', $this->memo)) {
            $this->memo['described'] = $this->describe($store->readsValues($this->key));
        }
        $described = $this->memo['described'] ?? null;
        $made = $make($described['node'] ?? null, $described['required'] ?? false, $described);
        $this->memo['made'][$kind] = $made;
        return $made;
    }

    private function isRootView(): bool
    {
        return $this->steps !== [] && $this->view !== null && $this->view->start === 0;
    }

    /** Whether a source's step reaches a handle's: [] every index, * every key. */
    private static function reaches(PathStep $step, PathStep $own): bool
    {
        switch ($step->kind) {
            case PathStep::ITEMS: return in_array($own->kind, [PathStep::ITEMS, PathStep::INDEX], true);
            case PathStep::VALUES: return in_array($own->kind, [PathStep::VALUES, PathStep::KEY], true);
            case PathStep::KEY: return $own->kind === PathStep::KEY && $own->key === $step->key;
            default: return $own->kind === PathStep::INDEX && $own->index === $step->index;
        }
    }

    /**
     * Whether steps lead to, around or inside what others do, where `[]` is every index and `*` every key.
     *
     * @param array<int, PathStep> $steps
     * @param array<int, PathStep> $others
     */
    private static function meets(array $steps, array $others): bool
    {
        foreach ($steps as $at => $step) {
            $other = $others[$at] ?? null;
            if ($other !== null && !self::reaches($step, $other) && !self::reaches($other, $step)) return false;
        }
        return true;
    }

    /**
     * The checks in code this handle runs, its sources' lookups first, then its refinements, its own or a field's share.
     *
     * @return array<int, Check>
     */
    private function checks(): array
    {
        if (($this->options['optionSources'] ?? []) === [] && ($this->options['refine'] ?? []) === []) return [];
        $result = [];
        $add = function (string $key, ?string $message, string $kind, string $path, array $reads, Closure $callable) use (&$result): void {
            $ownerSteps = Paths::parse($path);
            $parsedReads = array_map([Paths::class, 'parse'], $reads);
            if ($this->steps === []) {
                $result[] = new Check($key, $message, $kind, $ownerSteps, $parsedReads, $callable, $path);
                return;
            }
            // A field's handle carries the checks at or inside it. One that reads other fields needs the whole
            // input, which only a view from the schema's root holds, unless it reads only inside the field,
            // where the issues it is matched against are.
            $whole = $this->isRootView();
            if (count($ownerSteps) < count($this->steps)) return;
            if (!$whole) {
                foreach ($parsedReads as $read) {
                    if (!Paths::startsWith($read, $this->steps)) return;
                }
            }
            foreach ($this->steps as $index => $own) {
                if (!self::reaches($ownerSteps[$index], $own)) return;
            }
            $inside = $whole ? $parsedReads : array_map(fn(array $read): array => array_slice($read, count($this->steps)), $parsedReads);
            $result[] = new Check($key, $message, $kind, array_slice($ownerSteps, count($this->steps)), $inside, $callable, $path);
        };
        foreach ($this->options['optionSources'] ?? [] as $source) {
            if ($source->lookup !== null) $add($source->key, $source->message, Check::LOOKUP, $source->path, $source->reads, $source->lookup);
        }
        foreach ($this->options['refine'] ?? [] as $refinement) {
            $add($refinement->key, $refinement->message, Check::REFINE, $refinement->path, $refinement->reads, $refinement->check);
        }
        return $result;
    }

    /**
     * Checks in code after the rules, each where the rules found nothing, with each check's issues in its place.
     *
     * @param array<int, Check> $checks
     * @param array<string, mixed> $given
     * @return array<int, SchemaIssue>
     */
    private function runChecks(Run $run, Located $located, array $checks, array $given): array
    {
        // Made for the first check that runs.
        $info = null;
        $ruleIssues = $run->issues;
        $refused = new PathTree();
        foreach ($ruleIssues as $issue) $refused->add($issue->path);
        // In a view from the root, a field's checks see the whole input with the value in its place,
        // as they would validating the schema, and the issues of the fields they read hold them back.
        $readIssues = null;
        $issues = $ruleIssues;
        $stopped = [];
        foreach ($checks as $check) {
            // An issue in a field the check reads holds back every target, so it is looked for once.
            foreach ($check->reads as $read) {
                $readIssues ??= $this->isRootView() ? $this->rootRuleIssues($located->input, $given) : $ruleIssues;
                foreach ($readIssues as $issue) {
                    if (Paths::matchesSteps($issue->path, $read)) continue 3;
                }
            }
            // A check sees what the rules do, so none runs for a field that is excluded or blank.
            foreach ($located->excluded ? [] : $this->expand($located->value, $check->steps, []) as [$targetPath, $target]) {
                // The checks on one place run in the order given, lookups first, and stop at the first that fails.
                $place = json_encode($targetPath);
                if (isset($stopped[$place])) continue;
                if ($refused->reaches($targetPath)) continue;
                // A check runs only for a field the value's rules have now, so none runs in a variant the context does not offer.
                if ($targetPath !== []) {
                    $applies = Store::locate($this->store(), $located->node, Paths::stepsOf($targetPath), $located->mpath, $located->scopes, new Walk($located->value, 0, Views::adjuster($run->match)));
                    if ($applies === null || $applies->excluded) continue;
                }
                $info ??= new CheckInfo($this->nativeInput($located), $run->sources->info->context());
                $given = null;
                try {
                    $answer = ($check->callable)(Values::native($target), $info);
                    $passes = $check->kind === Check::REFINE ? $answer === true : self::isFound($answer);
                    $code = $passes ? null : ($check->kind === Check::REFINE ? 'refine' : 'enum');
                    // A refinement fails with false, or with ['params' => [...]] for its message.
                    if (!$passes && $check->kind === Check::REFINE && is_array($answer) && is_array($answer['params'] ?? null)) {
                        $given = $answer['params'];
                        // An issue's params hold JSON values only, so every SDK and a server's response can carry them.
                        $stray = self::notJson($given);
                        if ($stray !== null) throw new \TypeError('Check "'.$check->key.'" gave params that hold more than JSON values, at '.$stray.'.');
                    }
                } catch (\Throwable $error) {
                    $given = null;
                    // A check that throws fails closed, and says why once per datafile.
                    $this->store()->fail(['code' => 'schema_check_error', 'schema' => $this->key, 'check' => $check->key, 'path' => $check->path, 'error' => $error]);
                    $code = 'refineError';
                }
                if ($code !== null) {
                    $stopped[$place] = true;
                    array_push($issues, ...$this->reportCheck($run, $located, $code, $check, $targetPath, $given));
                }
            }
        }
        return $issues;
    }

    /**
     * The input as checks get it, with objects as arrays, made once for the fields that share a view's values.
     *
     * @return mixed
     */
    private function nativeInput(Located $located)
    {
        $judged = $located->judged;
        if ($judged === null || $located->input !== $judged->values) return Values::native($located->input);
        $judged->native ??= [Values::native($judged->values)];
        return $judged->native[0];
    }

    /**
     * The concrete paths a check's steps reach in a value, with the value at each.
     *
     * @param mixed $value
     * @param array<int, PathStep> $steps
     * @param array<int, string|int> $path
     * @return array<int, array{0: array<int, string|int>, 1: mixed}>
     */
    private function expand($value, array $steps, array $path): array
    {
        if ($value === Values::absent()) return [];
        if ($steps === []) return [[$path, $value]];
        $step = $steps[0];
        $rest = array_slice($steps, 1);
        $found = [];
        if ($step->kind === PathStep::ITEMS) {
            if (Values::isList($value)) {
                foreach ($value as $index => $item) array_push($found, ...$this->expand($item, $rest, [...$path, $index]));
            }
        } elseif ($step->kind === PathStep::VALUES) {
            foreach (Values::entries($value) as $key => $item) array_push($found, ...$this->expand($item, $rest, [...$path, (string) $key]));
        } elseif ($step->kind === PathStep::INDEX) {
            if (Values::isList($value) && $step->index < count($value)) array_push($found, ...$this->expand($value[$step->index], $rest, [...$path, $step->index]));
        } elseif (Values::has($value, (string) $step->key)) {
            array_push($found, ...$this->expand($value->{$step->key}, $rest, [...$path, (string) $step->key]));
        }
        return $found;
    }

    /**
     * Where a check's params hold more than JSON values, such as an object of a class, a closure or NAN, as a path from
     * the params, or null where they hold JSON values only.
     *
     * @param mixed $value
     */
    private static function notJson($value, string $at = '', int $depth = 0): ?string
    {
        if ($value === null || is_string($value) || is_bool($value) || is_int($value)) return null;
        if (is_float($value)) return is_finite($value) ? null : $at;
        if ($depth > 64) return $at;
        if ($value instanceof \stdClass) $value = get_object_vars($value);
        if (!is_array($value)) return $at;
        foreach ($value as $key => $item) {
            $found = self::notJson($item, $at === '' ? (string) $key : $at, $depth + 1);
            if ($found !== null) return $found;
        }
        return null;
    }

    /**
     * Whether a lookup found a choice: anything but null and false.
     *
     * @param mixed $answer
     */
    private static function isFound($answer): bool
    {
        return $answer !== null && $answer !== false;
    }

    /**
     * The schema's own rules on a whole input, untranslated, for knowing which fields have issues.
     *
     * @param mixed $input
     * @param array<string, mixed> $given
     * @return array<int, SchemaIssue>
     */
    private function rootRuleIssues($input, array $given): array
    {
        $root = $this->store()->resolve($this->key);
        if ($root === null) return [];
        return $this->evaluated($given, static function (Run $run) use ($root, $input): array {
            $run->translate = null;
            $root[1]($input, $run, new Position([], Engine::lookup()));
            return $run->issues;
        });
    }

    /**
     * The title of the nearest list a field's path is an item of, the one an item without a title of its own takes.
     * Each list is walked to from the root, so a path longer than any form holds is not searched.
     *
     * @param mixed $root
     * @param array<int, PathStep> $steps
     */
    private function listTitleOf($root, array $steps, ?Walk $walk): ?string
    {
        $store = $this->store();
        $title = null;
        $last = count($steps) > Paths::MAX_STEPS ? -1 : count($steps) - 1;
        for ($end = $last; $end >= 0 && $title === null; $end--) {
            $kind = $steps[$end]->kind;
            if ($kind !== PathStep::INDEX && $kind !== PathStep::ITEMS) break;
            $list = Store::locate($store, $root, array_slice($steps, 0, $end), [], [], $walk);
            $title = $list !== null ? Engine::titleOf($list->node, $store) : null;
        }
        return $title;
    }

    /**
     * The key of the open object's value that steps lead to, which its issues carry.
     *
     * @param array<int, PathStep> $steps
     * @param array<int, string> $mpath
     */
    private static function openKeyOf(array $steps, array $mpath): ?string
    {
        if ($steps === [] || $mpath === [] || $mpath[count($mpath) - 1] !== '*') return null;
        $last = $steps[count($steps) - 1];
        return $last->kind === PathStep::KEY ? (string) $last->key : null;
    }

    /**
     * @param array<int, string|int> $path
     * @return array<int, SchemaIssue>
     */
    private function reportCheck(Run $run, Located $located, string $code, Check $check, array $path, ?array $given): array
    {
        $store = $this->store();
        // The field as the value's mutations leave it, as the rules' issues name it, so one a mutation adds has its title.
        $field = Store::locate($store, $located->node, Paths::stepsOf($path), $located->mpath, $located->scopes, new Walk($located->value, 0, Views::adjuster($run->match)));
        $steps = Paths::stepsOf($path);
        $walk = new Walk($located->value, 0, Views::adjuster($run->match));
        $title = null;
        if ($field !== null) {
            // An item without a title of its own takes its list's, as the rules' issues do. A field's own handle can be
            // of a list inside the one with the title.
            $title = Engine::titleOf($field->node, $store) ?? $this->listTitleOf($located->node, $steps, $walk)
                ?? (array_filter($path, 'is_int') === $path ? $located->listTitle : null);
        }
        $lookup = $field !== null
            ? Engine::lookup($field->mpath, $field->scopes, $title)
            : Engine::lookup([...$located->mpath, ...array_map('strval', $path)], $located->scopes);
        $extra = [];
        foreach ($given ?? [] as $name => $item) {
            if ($name !== 'refine' && $name !== 'title') $extra[(string) $name] = $item;
        }
        $params = $check->kind === Check::REFINE ? array_merge($extra, ['refine' => $check->key]) : ['optionSource' => $check->key];
        $reporting = new Run($run->schema, $run->sources, $run->translate, $run->match);
        $position = new Position($path, $lookup);
        if ($field !== null) $position->openKey = self::openKeyOf([...$this->steps, ...$steps], $field->mpath);
        Engine::report($reporting, $position, $code, $params, $code === 'refineError' ? null : $check->message);
        Engine::translate($reporting);
        return $reporting->issues;
    }

    /**
     * The rules the field's node applies, and what comes of a value: an issue of the schema not
     * being there, a field that does not apply, a field left out that is required, or the rules.
     *
     * @param mixed $value
     * @param array{0: \stdClass, 1: Closure, 2: array<string, mixed>}|null $root
     */
    private function applyRules($value, Run $run, ?array $root): ?Located
    {
        $store = $this->store();
        $located = $this->locateField($value, $run, $root);
        if ($located === null) {
            // A field the schema lacks is not a schema the datafile lacks.
            if ($store->entry($this->key) === null) $store->reportMissing($this->key);
            $params = ['schema' => $this->key];
            if ($this->steps !== []) $params['field'] = $this->path();
            Engine::report($run, new Position([], Engine::lookup()), 'schemaNotFound', $params);
        } elseif ($located->excluded) {
            // Whatever it holds, what does not apply is not judged.
        } elseif ($this->steps !== [] && $located->value === Values::absent()) {
            // A field validated alone, as form libraries' field validators do, is absent, and fails only if required.
            if ($located->required) {
                // A key an open object requires is worded by its own key, as validating the whole value words it,
                // while its value's rules are worded by `*`.
                $open = self::openKeyOf($this->steps, $located->mpath);
                $at = $open !== null
                    ? Engine::missingField([], [...array_slice($located->mpath, 0, -1), $open], $located->scopes, null, $store)
                    : Engine::missingField([], $located->mpath, $located->scopes, $located->node, $store);
                Engine::report($run, $at, 'required', Engine::missingParams($this->name(), $located->dependentOn));
            }
        } else {
            $position = new Position([], Engine::lookup($located->mpath, $located->scopes), $located->around);
            $position->listTitle = $located->listTitle;
            // A value of an open object carries its key in its issues, as validating the whole value does.
            $position->openKey = self::openKeyOf($this->steps, $located->mpath);
            ($located->validate)($located->value, $run, $position);
        }
        if ($located !== null && !$located->excluded && $located->whole !== null) $this->entriesAround($located->whole, $run, $located->judged);
        // Last, once mutations have named their issues.
        Engine::translate($run);
        return $located;
    }

    private function source(string $function): ?OptionSource
    {
        foreach ($this->options['optionSources'] ?? [] as $source) {
            if ($source->{$function} === null) continue;
            $steps = Paths::parse($source->path);
            $exact = count($steps) === count($this->steps);
            $holder = count($steps) === count($this->steps) + 1 && $steps[count($this->steps)]->kind === PathStep::ITEMS;
            if (!$exact && !$holder) continue;
            $reached = true;
            foreach ($this->steps as $index => $own) {
                if (!self::reaches($steps[$index], $own)) $reached = false;
            }
            if ($reached) return $source;
        }
        return null;
    }

    /** @param callable(): array<int, PathStep> $steps */
    private function handle(string $id, callable $steps): self
    {
        // A path comes from the application, and can come from a request, so what is kept for paths is bounded.
        if (!isset($this->handles[$id]) && count($this->handles) >= self::HANDLES_LIMIT) $this->handles = [];
        if (isset($this->handles[$id])) return $this->handles[$id];
        $child = new self($this->schemas, $this->key, $this->options, [...$this->steps, ...$steps()], $this->view);
        // The form's messages are the same for every handle made from this one.
        $child->form = $this->form;
        return $this->handles[$id] = $child;
    }
}
