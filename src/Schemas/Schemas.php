<?php

namespace Featurevisor\Schemas;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Internal\Paths;
use Featurevisor\Schemas\Internal\Store;

/**
 * Validates data against the schemas a Featurevisor datafile carries, with the
 * same rules, messages and conditions as @featurevisor/schemas in JavaScript.
 * It holds no copy of them: every handle reads the current datafile when it is
 * used, so a new datafile takes effect at the next validation.
 *
 *     $schemas = Schemas::create($f);
 *     $result = $schemas->validate('signUp', $request->all());
 */
final class Schemas
{
    private Store $store;
    /** @var array<string, mixed> */
    private array $messages;
    /** @var callable|null */
    private $translate;
    /** @var array<string, SchemaHandle> */
    private array $handles = [];
    /** @var array<int, callable> */
    private array $listeners = [];
    private int $nextListener = 0;

    /**
     * @param array<string, string|callable> $messages
     */
    private function __construct(Featurevisor $f, array $messages, ?callable $translate)
    {
        $this->store = new Store($f);
        $this->messages = $messages;
        $this->translate = $translate;
    }

    /**
     * Schemas for the instance createFeaturevisor returns. Pass a child's context to validate instead of a child.
     *
     * @param array<string, string|callable> $messages The application's messages by issue code, text with
     *     placeholders such as "{title} is required", or a callable of the params and the MessageInfo.
     * @param callable(SchemaIssue, MessageInfo): ?string|null $translate Words an issue, or returns null to keep the chosen message.
     */
    public static function create(Featurevisor $f, array $messages = [], ?callable $translate = null): self
    {
        return new self($f, $messages, $translate);
    }

    /**
     * A schema's handle, the same one for the same key, or one with a form's
     * messages by field path, refinements and option sources.
     *
     * @param array<string, mixed> $messages A form's messages: an issue code holding text or a callable, or a field path holding a map of them, written out as "address.city" or nested.
     * @param array<int, Refinement> $refine
     * @param array<int, OptionSource> $optionSources
     */
    public function get(string $key, array $messages = [], array $refine = [], array $optionSources = []): SchemaHandle
    {
        if ($messages !== [] || $refine !== [] || $optionSources !== []) {
            return new SchemaHandle($this, $key, ['messages' => $messages, 'refine' => $refine, 'optionSources' => $optionSources]);
        }
        if (isset($this->handles[$key])) return $this->handles[$key];
        $handle = new SchemaHandle($this, $key);
        // Only for a key the datafile has, so asking for keys it lacks keeps nothing.
        if ($this->store->entry($key) !== null) $this->handles[$key] = $handle;
        return $handle;
    }

    /**
     * Validates a value against a schema, as its handle does.
     *
     * @param mixed $value
     * @param array<string, mixed> $context Merged over the instance's context.
     */
    public function validate(string $key, $value, array $context = []): SchemaResult
    {
        return $this->get($key)->validate($value, $context);
    }

    /**
     * Whether a value passes a schema.
     *
     * @param mixed $value
     * @param array<string, mixed> $context
     */
    public function isValid(string $key, $value, array $context = []): bool
    {
        return $this->get($key)->isValid($value, $context);
    }

    /**
     * The value, or a SchemaException with the issues found.
     *
     * @param mixed $value
     * @param array<string, mixed> $context
     * @return mixed
     */
    public function parse(string $key, $value, array $context = [])
    {
        return $this->get($key)->parse($value, $context);
    }

    /**
     * The keys of the schemas the datafile carries, sorted.
     *
     * @return array<int, string>
     */
    public function keys(): array
    {
        return $this->store->keys();
    }

    /** Whether the datafile carries a schema. */
    public function has(string $key): bool
    {
        return $this->store->entry($key) !== null;
    }

    /**
     * Issues in the order a person reads the form, for an error summary or for focusing the first field
     * with an issue: issues about the whole value first, then by the handle's fields in their order,
     * depth first, rows by index, with a key the schema does not describe after those it does. Give it
     * the handle `withInput` makes for the value, when mutations or a choice bring some of the fields.
     * Issues at one place keep the order they came in. Validation itself promises no order, since each
     * platform walks a value in its own.
     *
     * Issues are the ones validating gave, or any with a `path`, as an object or as an array, such as
     * those a server sent with a code of its own.
     *
     * @template T of object|array<string, mixed>
     * @param array<int, T> $issues
     * @return array<int, T>
     */
    public static function orderIssues(array $issues, SchemaHandle $handle): array
    {
        $names = [];
        $namesOf = static function (SchemaHandle $at) use (&$names): array {
            return $names[spl_object_id($at)] ??= array_map(static fn(SchemaHandle $field): string => $field->name(), $at->fields());
        };
        $ranked = [];
        foreach (array_values($issues) as $index => $issue) {
            $path = is_array($issue) ? ($issue['path'] ?? []) : ($issue->path ?? []);
            $rank = [];
            $at = $handle;
            foreach ($path as $step) {
                if (is_int($step)) {
                    $rank[] = $step;
                    $at = $at?->field((string) $step);
                    continue;
                }
                $position = $at === null ? false : array_search((string) $step, $namesOf($at), true);
                if ($position === false) {
                    // Past every field the schema describes, and nothing below it is ordered.
                    $rank[] = PHP_INT_MAX;
                    $at = null;
                } else {
                    $rank[] = $position;
                    $at = $at->fields()[$position];
                }
            }
            $ranked[] = [$issue, $index, $rank];
        }
        usort($ranked, static function (array $first, array $second): int {
            $length = min(count($first[2]), count($second[2]));
            for ($index = 0; $index < $length; $index++) {
                if ($first[2][$index] !== $second[2][$index]) return $first[2][$index] <=> $second[2][$index];
            }
            // A place before the places inside it, and otherwise the order they came in.
            return count($first[2]) <=> count($second[2]) ?: $first[1] <=> $second[1];
        });
        return array_map(static fn(array $entry) => $entry[0], $ranked);
    }

    /**
     * Groups the messages of any list of issues by field, the ones validating gave and those a server adds, such as "That email is
     * registered". An issue is a SchemaIssue, or anything with a `path` and a `message`, as an object or an array.
     *
     * @param array<int, SchemaIssue|object|array<string, mixed>> $issues
     */
    public static function flattenIssues(array $issues): FlattenedIssues
    {
        $form = [];
        $fields = [];
        foreach ($issues as $issue) {
            $path = is_array($issue) ? ($issue['path'] ?? []) : ($issue->path ?? []);
            $message = (string) (is_array($issue) ? ($issue['message'] ?? '') : ($issue->message ?? ''));
            if ($path === []) {
                $form[] = $message;
            } else {
                $fields[Paths::join($path)][] = $message;
            }
        }
        return new FlattenedIssues($form, $fields);
    }

    /** Stops every subscription and removes the module from the Featurevisor instance. */
    public function close(): void
    {
        $listeners = $this->listeners;
        $this->listeners = [];
        foreach ($listeners as $stop) $stop();
        $this->store->close();
    }

    /** @internal */
    public function store(): Store
    {
        return $this->store;
    }

    /**
     * @internal
     * @return array<string, mixed>
     */
    public function appMessages(): array
    {
        return $this->messages;
    }

    /** @internal */
    public function translator(): ?callable
    {
        return $this->translate;
    }

    /**
     * @internal
     * @param callable(): void $callback
     * @return callable(): void
     */
    public function listen(callable $callback): callable
    {
        // Every datafile the instance accepts, and every change of its context or sticky values.
        $stops = [];
        foreach (['datafile_set', 'context_set', 'sticky_features_set', 'sticky_variables_set'] as $event) {
            $stops[] = $this->store->f->on($event, static function () use ($callback): void {
                $callback();
            });
        }
        $stop = static function () use ($stops): void {
            foreach ($stops as $each) $each();
        };
        $id = $this->nextListener++;
        $this->listeners[$id] = $stop;
        return function () use ($id): void {
            $current = $this->listeners[$id] ?? null;
            unset($this->listeners[$id]);
            if ($current !== null) $current();
        };
    }
}
