<?php

namespace Featurevisor\Schemas;

use Closure;
use Featurevisor\Schemas\Internal\Check;
use Featurevisor\Schemas\Internal\Engine;
use Featurevisor\Schemas\Internal\Messages;
use Featurevisor\Schemas\Internal\Paths;
use Featurevisor\Schemas\Internal\PathStep;
use Featurevisor\Schemas\Internal\Position;
use Featurevisor\Schemas\Internal\Run;
use Featurevisor\Schemas\Internal\Sources;
use Featurevisor\Schemas\Internal\Store;
use Featurevisor\Schemas\Internal\Values;
use Featurevisor\Schemas\Internal\View;
use Featurevisor\Schemas\Internal\Views;
use Featurevisor\Schemas\Internal\Walk;

/**
 * A schema's handle, or a field's. Everything it does reads the current
 * datafile when it is used, so one handle stays right for the life of an
 * application or a worker.
 */
final class SchemaHandle
{
    private Schemas $schemas;
    private string $key;
    /** @var array{messages?: array<string, array<string, mixed>>, refine?: array<int, Refinement>, optionSources?: array<int, OptionSource>} */
    private array $options;
    /** @var array<string, array<string, mixed>> */
    private array $form;
    /** @var array<int, PathStep> */
    private array $steps;
    private string $path;
    private ?View $view;
    /** @var array<string, SchemaHandle> */
    private array $handles = [];
    /** @var array{0: string|null, 1: mixed, 2: \Featurevisor\Schemas\Internal\Lookup}|null Where the field sits, kept until its schema changes. */
    private ?array $found = null;
    /** @var array{version: string|null, revision: string, context: int|null, made: array<string, mixed>}|null */
    private ?array $memo = null;

    /**
     * @internal Get handles from Schemas and from other handles.
     * @param array{messages?: array<string, array<string, mixed>>, refine?: array<int, Refinement>, optionSources?: array<int, OptionSource>} $options
     * @param array<int, PathStep> $steps
     */
    public function __construct(Schemas $schemas, string $key, array $options = [], array $steps = [], ?View $view = null)
    {
        $this->schemas = $schemas;
        $this->key = $key;
        $this->options = $options;
        $this->form = Messages::formMessages($options['messages'] ?? []);
        $this->steps = $steps;
        $this->path = Paths::format($steps);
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
        return $this->path;
    }

    /** Its own key in the object it sits in, such as "city", or empty for the schema itself. */
    public function name(): string
    {
        return $this->steps === [] ? '' : $this->steps[count($this->steps) - 1]->part();
    }

    /**
     * Validates a value: arrays, objects with public properties, JsonSerializable
     * objects and primitives. Checks in code run in order, after the rules.
     *
     * @param mixed $value
     * @param array<string, mixed> $context Merged over the instance's context.
     */
    public function validate($value, array $context = []): ValidationResult
    {
        $input = Values::plain($value);
        // The rules run in the schema's evaluation, and checks in code after it.
        [$run, $located] = $this->answered($context, $input);
        $checks = $located !== null ? $this->checks() : [];
        if ($checks === []) return new ValidationResult($value, $run->issues);

        $ruleIssues = $run->issues;
        // In a view from the root, a field's checks see the whole input with the value in its place,
        // as they would validating the schema, and the issues of the fields they read hold them back.
        $whole = $this->isRootView();
        $checkInput = $whole && $this->view !== null ? Views::place($this->view->values, $this->steps, $input) : $input;
        $readIssues = $whole ? $this->rootRuleIssues($checkInput, $context) : $ruleIssues;
        $info = new CheckInfo(Values::native($checkInput), $run->sources->info->context());
        $issues = $ruleIssues;
        foreach ($checks as $check) {
            foreach ($this->expand($input, $check->steps, []) as [$targetPath, $target]) {
                if ($this->isBlocked($targetPath, $check, $ruleIssues, $readIssues)) continue;
                try {
                    $answer = ($check->callable)(Values::native($target), $info);
                    $passes = $check->kind === Check::REFINE ? $answer === true : self::isFound($answer);
                    $code = $passes ? null : ($check->kind === Check::REFINE ? 'refine' : 'enum');
                } catch (\Throwable $error) {
                    // A check that throws fails closed, and says why once per datafile.
                    $this->store()->checkFailed($this->key, $check->key, $check->path, $error);
                    $code = 'refineError';
                }
                if ($code !== null) array_push($issues, ...$this->reportCheck($run, $located, $code, $check, $targetPath));
            }
        }
        return new ValidationResult($value, $issues);
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $context
     */
    public function isValid($value, array $context = []): bool
    {
        return $this->validate($value, $context)->isValid();
    }

    /**
     * The value, or a ValidationException with the issues found.
     *
     * @param mixed $value
     * @param array<string, mixed> $context
     * @return mixed
     */
    public function parse($value, array $context = [])
    {
        $result = $this->validate($value, $context);
        if (!$result->isValid()) throw new ValidationException($this->key, $result->issues);
        return $value;
    }

    /** The handle for a field at a path, such as "address.city", "items[].name" or "labels.*". */
    public function field(string $path): self
    {
        return $this->handle($path, static fn(): array => Paths::parse($path));
    }

    /**
     * The handle for one of an object's fields by its key, the same handle at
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
     * input, and the context, applied at every depth.
     *
     * @param mixed $input
     * @param array<string, mixed> $context
     */
    public function withInput($input, array $context = []): self
    {
        return new self($this->schemas, $this->key, $this->options, $this->steps, new View(Values::plain($input), $context, count($this->steps)));
    }

    /**
     * The fields, relative to this handle, that its mutations' and issues' conditions read.
     *
     * @return array<int, string>
     */
    public function reads(): array
    {
        return $this->derive('reads', [], function (): array {
            $described = $this->describe(null);
            return Views::readsOf($described[0] ?? null, $this->store());
        });
    }

    /**
     * Its annotations, over those of a schema its field references.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return $this->derive('annotations', [], fn($node): array => \Featurevisor\Schemas\Internal\Derived::annotations($node, $this->store()));
    }

    /**
     * The keys of an object's fields, in its order.
     *
     * @return array<int, string>
     */
    private function fieldKeys(): array
    {
        return $this->derive('fieldKeys', [], fn($node): array => \Featurevisor\Schemas\Internal\Derived::fieldKeys($node, $this->store()));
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
    public function constraints(): Constraints
    {
        return $this->derive('constraints', new Constraints(), fn($node, bool $required): Constraints => \Featurevisor\Schemas\Internal\Derived::constraints($node, $required, $this->store()));
    }

    /**
     * An object's fields' constraints by dot path, such as "address.city".
     *
     * @return array<string, Constraints>
     */
    public function fieldConstraints(): array
    {
        return $this->derive('fieldConstraints', [], fn($node): array => \Featurevisor\Schemas\Internal\Derived::fieldConstraints($node, $this->store()));
    }

    /**
     * The choices the field allows, in the order its rules list them, empty when it lists none.
     *
     * @return array<int, SchemaOption>
     */
    public function options(): array
    {
        return $this->derive('options', [], fn($node): array => \Featurevisor\Schemas\Internal\Derived::options($node, $this->store()));
    }

    /**
     * An object's fields' choices by dot path, for the fields that list some.
     *
     * @return array<string, array<int, SchemaOption>>
     */
    public function fieldOptions(): array
    {
        return $this->derive('fieldOptions', [], fn($node): array => \Featurevisor\Schemas\Internal\Derived::fieldOptions($node, $this->store()));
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

    /** What the rules say the field renders as, such as "text", "select" or "date-time", or null for a oneOf of shapes. */
    public function renderAs(): ?string
    {
        return $this->derive('renderAs', null, fn($node): ?string => \Featurevisor\Schemas\Internal\Derived::renderAs($node, $this->store()));
    }

    /** Whether an option source suggests choices for this field. */
    public function isSearchable(): bool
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
     * Calls back when the datafile changes this handle's schema, until the returned callable is called.
     *
     * @param callable(): void $listener
     * @return callable(): void
     */
    public function subscribe(callable $listener): callable
    {
        $store = $this->store();
        $version = $store->version($this->key);
        return $this->schemas->listen(function () use (&$version, $store, $listener): void {
            $current = $store->version($this->key);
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
    private function evaluated(array $given, \Closure $callback)
    {
        return $this->store()->read($this->key, $this->contextFor($given), fn(array $context, \Closure $match) => $callback($this->run($context, $match)));
    }

    /**
     * Validates a value against the schema's rules in the schema's evaluation, as an answer,
     * so modules see the validation through every phase and observers count it, and answers
     * from what comes back: valid drops the rules' issues, and an evaluation that failed, or
     * any other answer with no issue to show, fails the value closed, since no value can be
     * shown to meet rules that could not be read.
     *
     * @param mixed $value
     * @param array<string, mixed> $given
     * @return array{0: Run, 1: array{0: Closure, 1: mixed, 2: \Featurevisor\Schemas\Internal\Lookup}|null}
     */
    private function answered(array $given, $value): array
    {
        $store = $this->store();
        $context = $this->contextFor($given);
        $run = null;
        $located = null;
        $evaluation = $store->evaluate($this->key, $context, function (array $context, \Closure $match) use ($store, $value, &$run, &$located): array {
            // Resolved once, for the rules and the hash.
            $root = $store->resolve($this->key);
            $run = $this->run($context, $match);
            $located = $this->applyRules($value, $run, $root);
            return $this->validationAnswer($run, $root);
        });
        if ($run === null) $run = $this->run($context, static fn(): bool => false);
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
        return [$run, $located];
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
            $issues[] = $issue->mutation === null
                ? ['path' => $issue->path, 'code' => $issue->code]
                : ['path' => $issue->path, 'code' => $issue->code, 'mutation' => $issue->mutation];
        }
        if ($root === null) return ['reason' => 'schema_not_found', 'details' => ['valid' => false, 'issues' => $issues]];
        $hash = Values::get($root[0], 'hash');
        return ['reason' => 'invalid', 'details' => is_string($hash)
            ? ['valid' => false, 'hash' => $hash, 'issues' => $issues]
            : ['valid' => false, 'issues' => $issues]];
    }

    /** A run of the schema's rules with the context its evaluation reads and its matcher. */
    private function run(array $context, \Closure $match): Run
    {
        $info = new MessageInfo(static fn(): array => $context);
        return new Run($this->key, new Sources($this->form, $this->schemas->appMessages(), $info), $this->schemas->translator(), $match);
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

    /** @param array<string, mixed> $context */
    private function checkInfo(array $context): CheckInfo
    {
        return new CheckInfo(Values::native($this->view !== null ? $this->view->values : null),
            $this->evaluated($context, static fn(Run $run): array => $run->sources->info->context()));
    }

    /**
     * Where this handle's field sits in its schema, or null when the datafile lacks
     * it. In a view, the fields around it read the view's values, with the value
     * being validated in the field's place.
     *
     * @param mixed $value
     * @param array{0: \stdClass, 1: Closure, 2: array<string, mixed>}|null $root The schema, resolved once for the validation.
     * @return array{0: Closure, 1: mixed, 2: \Featurevisor\Schemas\Internal\Lookup}|null
     */
    private function locate($value, Run $run, ?array $root): ?array
    {
        $store = $this->store();
        if ($root === null) return null;
        [$node, $validate] = $root;
        if ($this->steps === [] && $this->view === null) return [$validate, $node, Engine::lookup()];

        if ($this->view === null) {
            // A field's node is kept until its schema changes, and its validator is the store's.
            $version = $store->version($this->key);
            if ($this->found === null || $this->found[0] !== $version) {
                $field = Store::locate($store, $node, $this->steps);
                if ($field === null) return null;
                $this->found = [$version, $field->node, Engine::lookup($field->mpath, $field->scopes)];
            }
            return [$store->compile($this->found[1]), $this->found[1], $this->found[2]];
        }
        // A condition that fails stops the walk, so the value fails closed and nothing words issues for nothing.
        $walk = new Walk(Views::place($this->view->values, array_slice($this->steps, $this->view->start), $value), $this->view->start,
            Views::adjuster($run->match, true));
        $field = Store::locate($store, $node, $this->steps, [], [], $walk);
        return $field === null ? null : [$store->compile($field->node), $field->node, Engine::lookup($field->mpath, $field->scopes)];
    }

    /**
     * @param mixed $value
     * @param array{0: \stdClass, 1: Closure, 2: array<string, mixed>}|null $root
     * @return array{0: Closure, 1: mixed, 2: \Featurevisor\Schemas\Internal\Lookup}|null
     */
    private function applyRules($value, Run $run, ?array $root): ?array
    {
        $located = $this->locate($value, $run, $root);
        if ($located === null) {
            // A field the schema lacks is not a schema the datafile lacks.
            if ($this->store()->entry($this->key) === null) $this->store()->reportMissing($this->key);
            $params = ['schema' => $this->key];
            if ($this->steps !== []) $params['field'] = $this->path;
            Engine::report($run, new Position([], Engine::lookup()), 'schemaNotFound', $params);
        } else {
            $located[0]($value, $run, new Position([], $located[2]));
        }
        // Last, once mutations have named their issues.
        Engine::translate($run);
        return $located;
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
     * The checks in code this handle runs, its sources' lookups first, then its refinements, its own or a field's share.
     *
     * @return array<int, Check>
     */
    private function checks(): array
    {
        $result = [];
        $add = function (string $key, ?string $message, string $kind, string $path, array $reads, Closure $callable) use (&$result): void {
            $ownerSteps = Paths::parse($path);
            $parsedReads = array_map([Paths::class, 'parse'], $reads);
            if ($this->steps === []) {
                $result[] = new Check($key, $message, $kind, $ownerSteps, $parsedReads, $callable, $path);
                return;
            }
            // A field's handle carries the checks at or inside it. One that reads other
            // fields needs the whole input, which only a view from the schema's root holds.
            if (($parsedReads !== [] && !$this->isRootView()) || count($ownerSteps) < count($this->steps)) return;
            foreach ($this->steps as $index => $own) {
                if (!self::reaches($ownerSteps[$index], $own)) return;
            }
            $result[] = new Check($key, $message, $kind, array_slice($ownerSteps, count($this->steps)), $parsedReads, $callable, $path);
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
     * The concrete paths a check's steps reach in a value, with the value at each.
     *
     * @param mixed $value
     * @param array<int, PathStep> $steps
     * @param array<int, string|int> $path
     * @return array<int, array{0: array<int, string|int>, 1: mixed}>
     */
    private function expand($value, array $steps, array $path): array
    {
        if ($steps === []) return [[$path, $value]];
        $step = $steps[0];
        $rest = array_slice($steps, 1);
        $found = [];
        if ($step->kind === PathStep::ITEMS) {
            if (Values::isList($value)) {
                foreach ($value as $index => $item) array_push($found, ...$this->expand($item, $rest, [...$path, $index]));
            }
        } elseif ($step->kind === PathStep::VALUES) {
            foreach (Values::entries($value) as $key => $item) array_push($found, ...$this->expand($item, $rest, [...$path, $key]));
        } elseif ($step->kind === PathStep::INDEX) {
            if (Values::isList($value) && $step->index < count($value)) array_push($found, ...$this->expand($value[$step->index], $rest, [...$path, $step->index]));
        } elseif (Values::has($value, (string) $step->key)) {
            array_push($found, ...$this->expand($value->{$step->key}, $rest, [...$path, (string) $step->key]));
        }
        return $found;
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
     * @param array<int, string|int> $targetPath
     * @param array<int, Issue> $ruleIssues
     * @param array<int, Issue> $readIssues
     */
    private function isBlocked(array $targetPath, Check $check, array $ruleIssues, array $readIssues): bool
    {
        foreach ($ruleIssues as $issue) {
            if (Paths::isAtOrInside($issue->path, $targetPath)) return true;
        }
        foreach ($check->reads as $read) {
            foreach ($readIssues as $issue) {
                if (Paths::matchesSteps($issue->path, $read)) return true;
            }
        }
        return false;
    }

    /**
     * @param mixed $input
     * @param array<string, mixed> $given
     * @return array<int, Issue>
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
     * @param array{0: Closure, 1: mixed, 2: \Featurevisor\Schemas\Internal\Lookup} $located
     * @param array<int, string|int> $path
     * @return array<int, Issue>
     */
    private function reportCheck(Run $run, array $located, string $code, Check $check, array $path): array
    {
        [, $node, $found] = $located;
        $store = $this->store();
        $field = Store::locate($store, $node, Paths::stepsOf($path), $found->mpath, $found->scopes);
        $lookup = $field !== null
            ? Engine::lookup($field->mpath, $field->scopes, Engine::titleOf($field->node, $store))
            : Engine::lookup([...$found->mpath, ...array_map('strval', $path)], $found->scopes);
        $params = $check->kind === Check::REFINE ? ['refine' => $check->key] : ['optionSource' => $check->key];
        $reporting = new Run($run->schema, $run->sources, $run->translate, $run->match);
        Engine::report($reporting, new Position($path, $lookup), $code, $params, $code === 'refineError' ? null : $check->message);
        Engine::translate($reporting);
        return $reporting->issues;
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
        return $this->handles[$id] ??= new self($this->schemas, $this->key, $this->options, [...$this->steps, ...$steps()], $this->view);
    }

    /** @return array{0: mixed, 1: bool}|null */
    private function describe(?View $view): ?array
    {
        $store = $this->store();
        $root = $store->resolve($this->key);
        if ($root === null) return null;
        if ($view === null) {
            $field = Store::locate($store, $root[0], $this->steps);
            return $field === null ? null : [$field->node, $field->required];
        }
        // A view's mutations match in a read of the schema, with the view's context.
        return $store->read($this->key, $view->context, function (array $context, \Closure $match) use ($store, $root, $view): ?array {
            $adjust = Views::adjuster($match);
            $field = Store::locate($store, $root[0], $this->steps, [], [], new Walk($view->values, $view->start, $adjust));
            return $field === null ? null : [Views::resolveTree($field->node, $field->value, $adjust, $store), $field->required];
        });
    }

    /**
     * What a member derives from the node, kept until the datafile changes, or for a view the context or sticky values.
     *
     * @template T
     * @param T $otherwise
     * @param callable(mixed, bool): T $make
     * @return T
     */
    private function derive(string $kind, $otherwise, callable $make)
    {
        $store = $this->store();
        if ($store->entry($this->key) === null) return $otherwise;
        $version = $store->version($this->key);
        $revision = (string) ($store->api['getRevision'])();
        // A view's mutations read the context and sticky values, so what it derives is kept until they change too.
        $context = $this->view !== null ? $store->contextVersion() : null;
        if ($this->memo === null || $this->memo['version'] !== $version || $this->memo['revision'] !== $revision || $this->memo['context'] !== $context) {
            $this->memo = ['version' => $version, 'revision' => $revision, 'context' => $context, 'made' => []];
        }
        if (array_key_exists($kind, $this->memo['made'])) return $this->memo['made'][$kind];
        $described = $this->describe($this->view);
        $made = $make($described[0] ?? null, $described[1] ?? false);
        $this->memo['made'][$kind] = $made;
        return $made;
    }
}
