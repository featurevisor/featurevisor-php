<?php

namespace Featurevisor;

class ModulesManager
{
    /** The SDK's private options, which modules never see. */
    private const PRIVATE_OPTIONS = [
        '__featurevisorBulk' => true,
        '__featurevisorChildGeneration' => true,
        '__featurevisorChildStickyFeatures' => true,
        '__featurevisorChildStickyVariables' => true,
        '__featurevisorEffectiveContext' => true,
        '__featurevisorEntryKey' => true,
        '__featurevisorGeneration' => true,
        '__featurevisorNoValue' => true,
        '__featurevisorPrerequisite' => true,
        '__featurevisorPreserveJsonObjects' => true,
        '__featurevisorSession' => true,
        '__featurevisorStickyFeaturesSource' => true,
        '__featurevisorStickyVariablesSource' => true,
    ];

    /** The options that carry the instance's own state, which a module's options cannot drop or change. */
    private const OWN_OPTIONS = self::PRIVATE_OPTIONS + ['datafile' => true, 'modulesManager' => true, 'reportDiagnostic' => true, 'diagnosticIsObserved' => true];

    private array $modules = [];

    /** @var array<int, mixed> The names of modules whose setup is running, held until it returns. */
    private array $namesInSetup = [];

    /** Whether any module has a beforeEvaluation hook, so a getter without one skips the phase. */
    private bool $hasBeforeEvaluation = false;

    /** Whether any module has an afterEvaluation hook. */
    private bool $hasAfterEvaluation = false;

    /**
     * The modules with an observeEvaluation hook, replaced whole beside the module list, so a
     * getter checks whether it is empty and an observe phase reads the membership when it starts.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $observers = [];

    /**
     * The ids of the modules whose observer threw for the current datafile, reported once each.
     *
     * @var array<string, true>
     */
    private array $failedObservers = [];
    /** @var callable|null */
    private $reportDiagnostic;
    /** @var callable|null */
    private $moduleApiFactory;
    /** @var callable|null */
    private $clearModuleDiagnosticSubscriptions;

    /**
     * @param array<string, mixed> $options
     * @return self
     */
    public static function createFromOptions(array $options): self
    {
        return new self(
            $options['modules'] ?? [],
            $options['reportDiagnostic'] ?? null,
            $options['moduleApiFactory'] ?? null,
            $options['clearModuleDiagnosticSubscriptions'] ?? null
        );
    }

    /**
     * @param array<int, array<string, mixed>> $modules
     * @param callable|null $reportDiagnostic
     * @param callable|null $moduleApiFactory
     * @param callable|null $clearModuleDiagnosticSubscriptions
     */
    public function __construct(
        array $modules = [],
        ?callable $reportDiagnostic = null,
        ?callable $moduleApiFactory = null,
        ?callable $clearModuleDiagnosticSubscriptions = null
    )
    {
        $this->reportDiagnostic = $reportDiagnostic;
        $this->moduleApiFactory = $moduleApiFactory;
        $this->clearModuleDiagnosticSubscriptions = $clearModuleDiagnosticSubscriptions;

        foreach ($modules as $module) {
            $this->add($module);
        }
    }

    /**
     * @param array<string, mixed> $module
     * @return callable|null
     */
    public function add(array $module): ?callable
    {
        if (!isset($module['id'])) {
            $module['id'] = uniqid('module_', true);
        }

        $name = isset($module['name']) && $module['name'] !== '' ? $module['name'] : null;
        if ($name !== null) {
            $taken = in_array($name, $this->namesInSetup, true);
            foreach ($this->modules as $existingModule) {
                if (($existingModule['name'] ?? null) === $name) $taken = true;
            }
            if ($taken) {
                $this->report([
                    'level' => 'error',
                    'code' => 'duplicate_module',
                    'message' => 'Duplicate module name',
                    'moduleName' => $name,
                ], null);
                return null;
            }
        }

        if (isset($module['setup']) && is_callable($module['setup']) && $this->moduleApiFactory) {
            // The name is held while setup runs, so a module its setup adds, or a diagnostic
            // handler meanwhile, cannot take it.
            if ($name !== null) $this->namesInSetup[] = $name;
            try {
                $api = ($this->moduleApiFactory)($module);
                $module['setup']($api);
                $this->releaseName($name);
            } catch (\Throwable $error) {
                $this->releaseName($name);
                if ($this->clearModuleDiagnosticSubscriptions) {
                    ($this->clearModuleDiagnosticSubscriptions)($module);
                }
                $this->report([
                    'level' => 'error',
                    'code' => 'module_setup_error',
                    'message' => 'Module setup failed',
                    'moduleName' => $module['name'] ?? null,
                    'originalError' => $error,
                ], null);
                $this->closeModule($module);
                return null;
            }
        }

        $this->modules[] = $module;
        $this->refreshPhases();

        return function() use ($module) {
            $this->remove($module);
        };
    }

    /**
     * @param string|array<string, mixed> $nameOrModule
     */
    public function remove($nameOrModule): void
    {
        $remainingModules = [];
        $removedModules = [];

        foreach ($this->modules as $module) {
            $matches = is_array($nameOrModule)
                ? (($module['id'] ?? null) === ($nameOrModule['id'] ?? null))
                : (($module['name'] ?? null) === $nameOrModule);

            if ($matches) {
                $removedModules[] = $module;
            } else {
                $remainingModules[] = $module;
            }
        }

        $this->modules = $remainingModules;
        $this->refreshPhases();

        foreach ($removedModules as $module) {
            // A removed module's observer failure is forgotten, so the record cannot grow with modules.
            unset($this->failedObservers[(string) ($module['id'] ?? '')]);
            if ($this->clearModuleDiagnosticSubscriptions) {
                ($this->clearModuleDiagnosticSubscriptions)($module);
            }
            $this->closeModule($module);
        }
    }

    public function getAll(): array
    {
        return $this->modules;
    }

    /**
     * Every module's beforeEvaluation, in registration order, each given the options the one
     * before returned. Arrays are values, so a module that throws leaves the caller's options as
     * they were: the phase applies whole or not at all. A module that returns anything but an
     * array fails the evaluation, as one that throws does.
     */
    /** Whether any module has an afterEvaluation hook. */
    public function hasAfterEvaluation(): bool
    {
        return $this->hasAfterEvaluation;
    }

    /** Whether any module has a beforeEvaluation hook. */
    public function hasBeforeEvaluation(): bool
    {
        return $this->hasBeforeEvaluation;
    }

    public function runBeforeEvaluationModules(array $options): array
    {
        if (!$this->hasBeforeEvaluation) return $options;
        // The instance's own state comes from the instance, never from options a module built.
        $own = array_intersect_key($options, self::OWN_OPTIONS);
        foreach ($this->modules as $module) {
            if (isset($module['beforeEvaluation']) && is_callable($module['beforeEvaluation'])) {
                $next = $module['beforeEvaluation'](array_diff_key($options, self::PRIVATE_OPTIONS));
                if (!is_array($next)) throw new \TypeError('beforeEvaluation of '.self::nameOf($module).' returned no options');
                $options = array_merge($next, $own);
                if (isset($own['__featurevisorSession'])) $own['__featurevisorSession']->updateCurrent($options);
            }
        }
        return $options;
    }

    public function runBucketKeyModules(array $options): string
    {
        $bucketKey = $options['bucketKey'];

        foreach ($this->modules as $module) {
            if (isset($module['bucketKey']) && is_callable($module['bucketKey'])) {
                $bucketKey = $module['bucketKey'](array_merge($options, [
                    'bucketKey' => $bucketKey,
                ]));
            }
        }

        return $bucketKey;
    }

    public function runBucketValueModules(array $options): int
    {
        $bucketValue = $options['bucketValue'];

        foreach ($this->modules as $module) {
            if (isset($module['bucketValue']) && is_callable($module['bucketValue'])) {
                $bucketValue = $module['bucketValue'](array_merge($options, [
                    'bucketValue' => $bucketValue,
                ]));
            }
        }

        return $bucketValue;
    }

    /**
     * Every module's afterEvaluation, in registration order, for an evaluation that completed,
     * each able to replace it. One that returns anything but an array fails the evaluation, as
     * one that throws does, rather than the caller getting nothing.
     */
    public function runAfterEvaluationModules(array $evaluation, array $options): array
    {
        if (!$this->hasAfterEvaluation) return $evaluation;
        $options = array_diff_key($options, self::PRIVATE_OPTIONS);
        $key = $evaluation['key'] ?? null;
        foreach ($this->modules as $module) {
            if (isset($module['afterEvaluation']) && is_callable($module['afterEvaluation'])) {
                $evaluation = $module['afterEvaluation']($evaluation, $options);
                if (!is_array($evaluation)) throw new \TypeError('afterEvaluation of '.self::nameOf($module).' returned no evaluation');
                // A new evaluation keeps the key, before anything observes it.
                if (!isset($evaluation['key']) && $key !== null) $evaluation['key'] = $key;
            }
        }
        return $evaluation;
    }

    /**
     * Hands an evaluation the caller gets to every module with observeEvaluation, in registration
     * order, with where it came from and the context after every beforeEvaluation. The membership
     * is read when observing begins. What an observer returns is ignored, and one that throws
     * changes nothing: it is reported once per module and datafile, and the modules after it
     * still observe. The evaluation is the caller's own: arrays are values, but an object in it,
     * such as a stdClass value, is shared, so an observer reads it and must not change it.
     *
     * @param array<string, mixed> $evaluation
     * @param array<string, mixed> $context
     * @param string $source application, dependency or bulk
     */
    public function observe(array $evaluation, array $context, string $source): void
    {
        $options = ['source' => $source, 'context' => $context];
        foreach ($this->observers as $module) {
            try {
                $module['observeEvaluation']($evaluation, $options);
            } catch (\Throwable $error) {
                $id = (string) $module['id'];
                if (isset($this->failedObservers[$id])) continue;
                $this->failedObservers[$id] = true;
                $this->report([
                    'level' => 'error',
                    'code' => 'module_observer_error',
                    'message' => 'observeEvaluation failed',
                    'moduleName' => $module['name'] ?? null,
                    'originalError' => $error,
                    'details' => ['type' => $evaluation['type'] ?? null, 'key' => $evaluation['key'] ?? null],
                ], null);
            }
        }
    }

    /** Forgets which observers threw, so each is reported again for a new datafile. */
    public function resetObserverFailures(): void
    {
        if ($this->failedObservers !== []) $this->failedObservers = [];
    }

    /** @param mixed $name */
    private function releaseName($name): void
    {
        if ($name === null) return;
        $index = array_search($name, $this->namesInSetup, true);
        if ($index !== false) array_splice($this->namesInSetup, (int) $index, 1);
    }

    /** @param array<string, mixed> $module */
    private static function nameOf(array $module): string
    {
        return isset($module['name']) && is_string($module['name']) && $module['name'] !== '' ? $module['name'] : 'a module';
    }

    public function closeAll(): void
    {
        foreach ($this->modules as $module) {
            if ($this->clearModuleDiagnosticSubscriptions) {
                ($this->clearModuleDiagnosticSubscriptions)($module);
            }
            $this->closeModule($module);
        }

        $this->modules = [];
        $this->failedObservers = [];
        $this->refreshPhases();
    }

    /**
     * Which phases any module takes part in. Modules are arrays, so their hooks
     * cannot change once added, and a module without hooks, such as a
     * package's, costs evaluations nothing.
     */
    private function refreshPhases(): void
    {
        $this->hasBeforeEvaluation = false;
        $this->hasAfterEvaluation = false;
        $observers = [];
        foreach ($this->modules as $module) {
            if (isset($module['beforeEvaluation']) && is_callable($module['beforeEvaluation'])) $this->hasBeforeEvaluation = true;
            if (isset($module['afterEvaluation']) && is_callable($module['afterEvaluation'])) $this->hasAfterEvaluation = true;
            if (isset($module['observeEvaluation']) && is_callable($module['observeEvaluation'])) $observers[] = $module;
        }
        $this->observers = $observers;
    }

    /**
     * @param array<string, mixed> $module
     */
    private function closeModule(array $module): void
    {
        if (!isset($module['close']) || !is_callable($module['close'])) {
            return;
        }

        try {
            $module['close']();
        } catch (\Throwable $error) {
            $this->report([
                'level' => 'error',
                'code' => 'module_close_error',
                'message' => 'Module close failed',
                'moduleName' => $module['name'] ?? null,
                'originalError' => $error,
            ], null);
        }
    }

    private function report(array $diagnostic, ?array $module = null): void
    {
        if ($this->reportDiagnostic) {
            ($this->reportDiagnostic)($diagnostic, $module);
        }
    }
}
