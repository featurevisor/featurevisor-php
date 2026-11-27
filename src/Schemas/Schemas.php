<?php

namespace Featurevisor\Schemas;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Internal\Store;

/**
 * Validates data against the schemas a Featurevisor datafile carries, with the
 * same rules, messages and conditions as @featurevisor/schemas in JavaScript.
 * It holds no copy of them: every handle reads the current datafile when it is
 * used, so a new datafile takes effect at the next validation.
 *
 *     $schemas = Schemas::create($f);
 *     $result = $schemas->validate('signUp', $request->all());
 *
 * @implements \ArrayAccess<string, SchemaHandle>
 */
final class Schemas implements \ArrayAccess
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
     * @param callable(Issue, MessageInfo): ?string|null $translate Words an issue, or returns null to keep the chosen message.
     */
    public static function create(Featurevisor $f, array $messages = [], ?callable $translate = null): self
    {
        return new self($f, $messages, $translate);
    }

    /**
     * A schema's handle, the same one for the same key, or one with a form's
     * messages by field path, refinements and option sources.
     *
     * @param array<string, array<string, string|callable>> $messages
     * @param array<int, Refinement> $refine
     * @param array<int, OptionSource> $optionSources
     */
    public function get(string $key, array $messages = [], array $refine = [], array $optionSources = []): SchemaHandle
    {
        if ($messages !== [] || $refine !== [] || $optionSources !== []) {
            return new SchemaHandle($this, $key, ['messages' => $messages, 'refine' => $refine, 'optionSources' => $optionSources]);
        }
        return $this->handles[$key] ??= new SchemaHandle($this, $key);
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $context Merged over the instance's context.
     */
    public function validate(string $key, $value, array $context = []): ValidationResult
    {
        return $this->get($key)->validate($value, $context);
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $context
     */
    public function isValid(string $key, $value, array $context = []): bool
    {
        return $this->get($key)->isValid($value, $context);
    }

    /**
     * The value, or a ValidationException with the issues found.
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

    /** Stops every subscription and removes the module from the Featurevisor instance. */
    public function close(): void
    {
        $listeners = $this->listeners;
        $this->listeners = [];
        foreach ($listeners as $stop) $stop();
        $this->store->close();
    }

    /** @param mixed $offset */
    public function offsetExists($offset): bool
    {
        return is_string($offset) && $this->has($offset);
    }

    /** @param mixed $offset */
    public function offsetGet($offset): SchemaHandle
    {
        return $this->get((string) $offset);
    }

    /**
     * @param mixed $offset
     * @param mixed $value
     */
    public function offsetSet($offset, $value): void
    {
        throw new \LogicException('Schemas come from the datafile, so they cannot be set');
    }

    /** @param mixed $offset */
    public function offsetUnset($offset): void
    {
        throw new \LogicException('Schemas come from the datafile, so they cannot be unset');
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
        $stop = $this->store->f->on('datafile_set', static function () use ($callback): void {
            $callback();
        });
        $id = $this->nextListener++;
        $this->listeners[$id] = $stop;
        return function () use ($id): void {
            $current = $this->listeners[$id] ?? null;
            unset($this->listeners[$id]);
            if ($current !== null) $current();
        };
    }
}
