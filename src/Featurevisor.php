<?php

namespace Featurevisor;

use Closure;

class Featurevisor
{
    private const DEFAULT_LOG_LEVEL = 'info';
    private const LOG_LEVELS = ['fatal', 'error', 'warn', 'info', 'debug'];
    /** The datafile's own keys. Every other top level key is a section, or carried as it is. */
    private const DATAFILE_KEYS = ['schemaVersion', 'revision', 'featurevisorVersion', 'segments', 'features', 'variables'];
    private const EMPTY_DATAFILE = [
        'schemaVersion' => '2',
        'revision' => 'unknown',
        'segments' => [],
        'features' => [],
        'variables' => [],
    ];

    private array $context;
    private string $logLevel;
    private ?array $stickyFeatures;
    private ?array $stickyVariables;
    /** @var array<string, mixed> */
    private array $datafile;
    /** @var array<string, string> */
    private array $regexCache;
    /** @var array<string, mixed> */
    private array $expressionCache;
    /**
     * Bounds each memory of a package's conditions: the checks kept by text, by
     * object and by entry, and the reports made. A memory that reaches it is cleared
     * and starts over, so conditions a package makes up at run time cannot grow it,
     * and a construct reports again at most once each time its memory starts over.
     * Every memory is cleared when the datafile changes.
     */
    private const PACKAGE_CHECKS_LIMIT = 4096;
    /** @var array<string, Internal\PackageCheck> A package's conditions as JSON text, parsed and checked once per text. */
    private array $packageTexts = [];
    /** @var array<int, Internal\PackageCheck> A package's conditions given as objects, checked once per object. */
    private array $packageObjects = [];
    /** @var array<string, Internal\PackageCheck> The conditions each package entry last gave as an array, checked once while given again. */
    private array $packageArrays = [];
    /** @var array<string, true> The package constructs reported for the current datafile. */
    private array $packageReports = [];
    private int $evaluationGeneration = 0;
    /**
     * Definitions as normalized, by kind and key, and under attributeOnly, whether a
     * segment's conditions read attributes alone, so it needs no dependency session.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $entityCache = [];
    private ?array $dependencyIndex = null;
    private ModulesManager $modulesManager;
    private Emitter $emitter;
    /** @var callable|null */
    private $onDiagnostic;
    /** @var array<int, array<string, mixed>> */
    private array $moduleDiagnosticSubscriptions;
    /** @var array<string, mixed> */
    private array $evaluationDependencies;
    /** @var array<string, array<string|int, mixed>|null> The entries of each package section, read once for the datafile held. */
    private array $sectionCache = [];
    /** How many datafiles have been set, so what a package worked out of one can tell it is out of date without listening. */
    private int $datafileGeneration = 0;
    private Closure $regexResolver;
    private Closure $diagnosticReporter;
    private Closure $segmentResolver;
    /** The instance's own sticky values and state changes, read through one closure each rather than one made per read. */
    private Closure $stickyFeaturesSource;
    private Closure $stickyVariablesSource;
    private Closure $generationReader;
    /** Conditions::missingValue(), for a read that found nothing. */
    private object $missing;
    private bool $closed;

    /**
     * @param array{
     *     datafile?: string|array<string, mixed>,
     *     logLevel?: string,
     *     context?: array<string, mixed>,
     *     stickyFeatures?: array<string, mixed>,
     *     modules?: array<array{
     *         name?: string,
     *         beforeEvaluation?: Closure,
     *         afterEvaluation?: Closure,
     *         observeEvaluation?: Closure,
     *         bucketKey?: Closure,
     *         bucketValue?: Closure
     *    }>
     * } $options
     * @return self
     */
    public static function createFeaturevisor(array $options = []): self
    {
        return new self($options);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function __construct(array $options = [])
    {
        $this->logLevel = $this->validateLogLevel($options['logLevel'] ?? self::DEFAULT_LOG_LEVEL);
        $this->emitter = new Emitter();
        $this->context = $options['context'] ?? [];
        $this->stickyFeatures = $options['stickyFeatures'] ?? null;
        $this->stickyVariables = $options['stickyVariables'] ?? null;
        $this->onDiagnostic = $options['onDiagnostic'] ?? null;
        $this->moduleDiagnosticSubscriptions = [];
        $this->closed = false;
        $this->missing = Conditions::missingValue();
        $this->datafile = self::EMPTY_DATAFILE;
        $this->sectionCache = [];
        $this->regexCache = [];
        $this->expressionCache = [];
        $this->modulesManager = ModulesManager::createFromOptions([
            'modules' => $options['modules'] ?? [],
            'reportDiagnostic' => function(array $diagnostic, ?array $module = null): void {
                $this->reportDiagnostic($diagnostic, $module);
            },
            'moduleApiFactory' => function(array $module): array {
                return $this->createModuleApi($module);
            },
            'clearModuleDiagnosticSubscriptions' => function(array $module): void {
                $this->clearModuleDiagnosticSubscriptions($module);
            },
        ]);
        $this->regexResolver = function (string $pattern, string $flags): string {
            return $this->getRegex($pattern, $flags);
        };
        $this->diagnosticReporter = function (array $diagnostic): void {
            $this->reportDiagnostic($diagnostic);
        };
        $this->segmentResolver = function (string $segmentKey): ?array {
            return $this->getSegment($segmentKey);
        };
        $this->stickyFeaturesSource = fn(): array => $this->stickyFeatures ?? [];
        $this->stickyVariablesSource = fn(): array => $this->stickyVariables ?? [];
        $this->generationReader = fn(): int => $this->evaluationGeneration;
        $this->evaluationDependencies = [
            'reportDiagnostic' => $this->diagnosticReporter,
            'diagnosticIsObserved' => function (string $level): bool {
                return $this->diagnosticIsObserved($level);
            },
            'modulesManager' => $this->modulesManager,
            'datafile' => [
                'getFeature' => function (string $featureKey): ?array {
                    return $this->getFeature($featureKey);
                },
                'allConditionsAreMatched' => function ($conditions, array $resolvedContext): bool {
                    return $this->allConditionsAreMatched($conditions, $resolvedContext);
                },
                'allSegmentsAreMatched' => function ($segments, array $resolvedContext): bool {
                    return $this->allSegmentsAreMatched($segments, $resolvedContext);
                },
                'getMatchedTraffic' => function (array $traffic, array $resolvedContext, array $dependencies): ?array {
                    return $this->getMatchedTraffic($traffic, $resolvedContext, $dependencies);
                },
                'getMatchedAllocation' => function (array $traffic, int $bucketValue): ?array {
                    return $this->getMatchedAllocation($traffic, $bucketValue);
                },
                'getMatchedForce' => function ($featureKey, array $resolvedContext, array $dependencies): array {
                    return $this->getMatchedForce($featureKey, $resolvedContext, $dependencies);
                },
                'conditionsAreMatched' => function ($conditions, array $dependencies): bool {
                    return $this->conditionsAreMatched($conditions, $dependencies);
                },
                'parseConditionsIfStringified' => function ($conditions) {
                    return $this->parseConditionsIfStringified($conditions);
                },
                'parseSegmentsIfStringified' => function ($segments) {
                    return $this->parseSegmentsIfStringified($segments);
                },
            ],
        ];

        if (isset($options['datafile'])) {
            $this->setDatafile($options['datafile'], true);
        }

        $this->reportDiagnostic([
            'level' => 'info',
            'code' => 'sdk_initialized',
            'message' => 'SDK initialized',
        ]);
    }

    /**
     * @param string|array<string, mixed> $datafile
     * @return bool Whether the datafile was accepted, even if unchanged
     */
    public function setDatafile($datafile, bool $replace = false): bool
    {
        if ($this->closed) {
            return false;
        }

        try {
            $jsonInput = is_string($datafile);
            $incomingDatafile = $jsonInput
                ? self::decodeJsonDatafile($datafile)
                : $datafile;
            if (!is_array($incomingDatafile)
                || !is_string($incomingDatafile['schemaVersion'] ?? null)
                || !is_string($incomingDatafile['revision'] ?? null)
                || !is_array($incomingDatafile['segments'] ?? null)
                || !is_array($incomingDatafile['features'] ?? null)
                || (isset($incomingDatafile['variables']) && !is_array($incomingDatafile['variables']))) {
                throw new \InvalidArgumentException('Invalid datafile');
            }
            $errors = [];
            if ($incomingDatafile['schemaVersion'] === '2') {
                [$incomingDatafile, $errors] = Internal\Normalize::datafile($incomingDatafile);
            }
            $storedDatafile = $replace
                ? $incomingDatafile
                : $this->mergeDatafiles($this->datafile, $incomingDatafile);
            // Only a datafile_set listener or an info diagnostic receiver reads the details, so
            // only then are they and the dependency closure worked out. Without them the index
            // is dropped, and the next update that is read builds it again from the datafile it has.
            $details = null;
            if (($this->emitter->listeners['datafile_set'] ?? []) !== [] || $this->diagnosticIsObserved('info')) {
                $details = Events::getParamsForDatafileSetEvent($this->datafile, $storedDatafile, $replace, $this->dependencyIndex, $incomingDatafile);
                $details['sections'] = Events::getChangedSections(self::sectionsOf($this->datafile), self::sectionsOf($storedDatafile));
            } else {
                $this->dependencyIndex = null;
            }

            if ($replace) $this->entityCache = [];
            else {
                foreach (['features', 'segments', 'variables'] as $kind) {
                    foreach ($incomingDatafile[$kind] ?? [] as $key => $_) unset($this->entityCache[$kind][$key]);
                }
                // Only segments evaluated since have an answer kept, usually far fewer than an update brings.
                foreach ($this->entityCache['attributeOnly'] ?? [] as $key => $_) {
                    if (isset($incomingDatafile['segments'][$key])) unset($this->entityCache['attributeOnly'][$key]);
                }
            }
            $this->datafile = $storedDatafile;
            $this->datafileGeneration++;
            $this->sectionCache = [];
            $this->evaluationGeneration++;
            // An observer that threw is reported again for this datafile. Forgotten before anything
            // below can evaluate, so a failure recorded for this datafile is never forgotten.
            $this->modulesManager->resetObserverFailures();
            $this->regexCache = [];
            $this->expressionCache = [];
            $this->packageTexts = [];
            $this->packageObjects = [];
            $this->packageArrays = [];
            $this->packageReports = [];
            foreach ($errors as $diagnostic) $this->reportDiagnostic($diagnostic);

            if ($details !== null) {
                $this->reportDiagnostic([
                    'level' => 'info',
                    'code' => 'datafile_set',
                    'message' => 'Datafile set',
                    'details' => $details,
                ]);
                $this->emitter->trigger('datafile_set', $details);
            }
            return true;
        } catch (\Throwable $e) {
            $this->reportDiagnostic([
                'level' => 'error',
                'code' => 'invalid_datafile',
                'message' => 'Could not parse datafile',
                'originalError' => $e,
                'details' => [],
            ]);
            return false;
        }
    }

    /**
     * A number that changes whenever a datafile is set, for a package that keeps what it worked out of one.
     *
     * @internal
     */
    public function datafileGeneration(): int
    {
        return $this->datafileGeneration;
    }

    /** @return array<string, mixed> */
    private static function decodeJsonDatafile(string $datafile): array
    {
        $decoded = json_decode($datafile, false, 512, JSON_THROW_ON_ERROR);
        $normalized = Internal\JsonValues::normalizeDatafileValue($decoded);
        if (!is_array($normalized)) throw new \InvalidArgumentException('Invalid datafile');
        return $normalized;
    }

    public function setStickyFeatures(array $sticky, bool $replace = false): void
    {
        if ($this->closed) {
            return;
        }

        $previousStickyFeatures = $this->stickyFeatures ?? [];

        if ($replace) {
            $this->stickyFeatures = $sticky;
        } else {
            $this->stickyFeatures = array_merge($this->stickyFeatures ?? [], $sticky);
        }
        $this->evaluationGeneration++;

        $params = Events::getParamsForStickyFeaturesSetEvent($previousStickyFeatures, $this->stickyFeatures, $replace);

        $this->reportDiagnostic([
            'level' => 'info',
            'code' => 'sticky_features_set',
            'message' => 'Sticky features set',
            'details' => $params,
        ]);
        $this->emitter->trigger('sticky_features_set', $params);
    }

    public function setStickyVariables(array $sticky, bool $replace = false): void
    {
        if ($this->closed) return;
        $previous = $this->stickyVariables ?? [];
        $this->stickyVariables = $replace ? $sticky : array_merge($previous, $sticky);
        $this->evaluationGeneration++;
        $params = Events::getParamsForStickyVariablesSetEvent($previous, $this->stickyVariables, $replace);
        $this->reportDiagnostic(['level' => 'info', 'code' => 'sticky_variables_set', 'message' => 'Sticky variables set', 'details' => $params]);
        $this->emitter->trigger('sticky_variables_set', $params);
    }

    public function getRevision(): string
    {
        return $this->datafile['revision'];
    }

    public function getSchemaVersion(): string
    {
        return $this->datafile['schemaVersion'];
    }

    public function getSegment(string $segmentKey): ?array
    {
        return $this->readEntity('segments', $segmentKey);
    }

    private function readEntity(string $name, string $key): ?array
    {
        if (array_key_exists($key, $this->entityCache[$name] ?? [])) return $this->entityCache[$name][$key];
        $raw = $this->datafile[$name][$key] ?? null;
        if (!is_array($raw)) return null;
        $kind = ['segments' => 'segment', 'features' => 'feature', 'variables' => 'variable'][$name];
        $version = $this->datafile['featurevisorVersion'] ?? null;
        [$value, $errors] = Internal\Normalize::entity($kind, $key, $raw, false, is_string($version) ? $version : null);
        $this->entityCache[$name][$key] = $value;
        foreach ($errors as $diagnostic) $this->reportDiagnostic($diagnostic);
        return $value;
    }

    public function getFeatureKeys(): array
    {
        return array_keys($this->datafile['features']);
    }

    public function getVariableKeys(?string $featureKey = null): array
    {
        if ($featureKey === null) return array_keys($this->datafile['variables'] ?? []);
        $feature = $this->getFeature($featureKey);

        return $feature ? array_keys($feature['variablesSchema'] ?? []) : [];
    }

    public function hasVariations(string $featureKey): bool
    {
        $feature = $this->getFeature($featureKey);

        return $feature && is_array($feature['variations'] ?? null) && $feature['variations'] !== [];
    }

    public function getFeature(string $featureKey): ?array
    {
        return $this->readEntity('features', $featureKey);
    }

    private function getGlobalVariable(string $variableKey): ?array
    {
        return $this->readEntity('variables', $variableKey);
    }

    public function setLogLevel(string $level): void
    {
        $this->logLevel = $this->validateLogLevel($level);
    }

    public function addModule(array $module): ?callable
    {
        if ($this->closed) {
            return null;
        }

        $remove = $this->modulesManager->add($module);
        if ($remove === null) return null;
        $this->evaluationGeneration++;
        return function () use ($remove): void {
            $this->evaluationGeneration++;
            $remove();
        };
    }

    public function removeModule(string $name): void
    {
        if ($this->closed) {
            return;
        }

        $this->evaluationGeneration++;
        $this->modulesManager->remove($name);
    }

    public function on(string $eventName, callable $callback): callable
    {
        if ($this->closed) {
            return static function (): void {};
        }

        return $this->emitter->on($eventName, $callback);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->entityCache = [];
        $this->dependencyIndex = null;
        $this->evaluationGeneration++;
        $this->modulesManager->closeAll();
        $this->moduleDiagnosticSubscriptions = [];
        $this->expressionCache = [];
        $this->packageTexts = [];
        $this->packageObjects = [];
        $this->packageArrays = [];
        $this->packageReports = [];
        $this->regexCache = [];
        $this->emitter->clearAll();
    }

    /**
     * @param array<string, mixed> $context
     */
    public function setContext(array $context, bool $replace = false): void
    {
        if ($this->closed) {
            return;
        }

        $previous = $this->context;
        if ($replace) {
            $this->context = $context;
        } else {
            $this->context = array_merge($this->context, $context);
        }
        $this->evaluationGeneration++;

        $details = ['context' => $this->context, 'replaced' => $replace];
        // Only a listener or a debug diagnostic receiver reads the changed keys, so only then
        // are they worked out.
        if (($this->emitter->listeners['context_set'] ?? []) !== [] || $this->diagnosticIsObserved('debug')) {
            $details['keys'] = Events::getChangedContextKeys($previous, $this->context, $replace ? null : $context);
        }
        $this->emitter->trigger('context_set', $details);

        $this->reportDiagnostic([
            'level' => 'debug',
            'code' => 'context_set',
            'message' => $replace ? 'Context replaced' : 'Context updated',
            'details' => $details,
        ]);
    }

    /**
     * @param array<string, mixed> $module
     * @return array<string, callable>
     */
    private function createModuleApi(array $module): array
    {
        return [
            'getRevision' => function(): string {
                return $this->getRevision();
            },
            // A number that grows whenever what evaluations read can have changed: the datafile, the
            // context, sticky values or the modules. It grows before any listener hears of the change,
            // so what a package keeps under it is never older than what a listener sees.
            'getGeneration' => function(): int {
                return $this->evaluationGeneration;
            },
            'onDiagnostic' => function(callable $handler, array $options = []) use ($module): callable {
                $subscription = [
                    'id' => uniqid('diagnostic_', true),
                    'moduleId' => $module['id'] ?? null,
                    'handler' => $handler,
                    'level' => $options['logLevel'] ?? self::DEFAULT_LOG_LEVEL,
                ];
                $this->moduleDiagnosticSubscriptions[] = $subscription;

                return function() use ($subscription): void {
                    $this->moduleDiagnosticSubscriptions = array_values(array_filter(
                        $this->moduleDiagnosticSubscriptions,
                        static fn(array $existing): bool => $existing['id'] !== $subscription['id']
                    ));
                };
            },
            'reportDiagnostic' => function(array $diagnostic) use ($module): void {
                $this->reportDiagnostic($diagnostic, $module);
            },
            // An entry of a datafile section, such as ('schemas', 'signUp'), as the datafile holds it, so treat it as read only.
            'getEntry' => function(string $section, string $key) {
                $entries = $this->getSection($section);
                return $entries !== null && array_key_exists($key, $entries) ? $entries[$key] : null;
            },
            // The keys of a section's entries, or an empty list for a missing section.
            'getEntryKeys' => function(string $section): array {
                return array_map('strval', array_keys($this->getSection($section) ?? []));
            },
            // Answers a package's conditions with this instance's engine. Readers
            // answer leaves only the package knows, such as input, returning
            // Conditions::missingValue() for no value.
            'matchConditions' => function($conditions, array $context = [], array $options = []) use ($module): bool {
                return $this->matchPackageConditions($conditions, $context, $options, $module);
            },
            // The first construct in conditions this SDK does not know, such as an operator from a newer
            // release, described in words, or null when it knows them all, the leaves the readers name
            // included. Conditions given as text are parsed. It reports nothing, and matchConditions is as it was.
            'findUnsupportedCondition' => function($conditions, array $options = []): ?string {
                if (is_string($conditions)) {
                    $text = ltrim($conditions);
                    // Text that is no JSON, such as a segment key, is a construct every SDK knows.
                    if ($text === '' || strpos('{["', $text[0]) === false) return null;
                    try {
                        $conditions = Internal\JsonValues::normalizeConditionsValue(json_decode($text, false, 512, JSON_THROW_ON_ERROR), true);
                    } catch (\JsonException $error) {
                        return null;
                    }
                }
                $readers = is_array($options['readers'] ?? null) ? $options['readers'] : null;
                return Internal\Supported::find($conditions, $readers === [] ? null : $readers);
            },
            // Answers for a package's own entry through every phase, as a getter evaluates
            // a feature: every module's beforeEvaluation, the callback, which answers
            // ['reason' => ..., 'details' => ...] with the context the modules leave and its
            // conditions in one dependency session, then afterEvaluation and observeEvaluation.
            // Returns the evaluation, ['type', 'key', 'reason', 'details'], or reason error
            // with the error.
            'evaluate' => function(array $request, callable $callback) {
                return $this->evaluatePackage($request, $callback, true);
            },
            // Reads for a package's own entry without answering, such as a field's
            // description: beforeEvaluation and the scope as evaluate has them, and the
            // callback's result returned as it is. Nothing else runs, and a condition that
            // fails fails only itself.
            'read' => function(array $request, callable $callback) {
                return $this->evaluatePackage($request, $callback, false);
            },
        ];
    }

    /**
     * @param array<string, mixed> $module
     */
    private function clearModuleDiagnosticSubscriptions(array $module): void
    {
        $moduleId = $module['id'] ?? null;
        $this->moduleDiagnosticSubscriptions = array_values(array_filter(
            $this->moduleDiagnosticSubscriptions,
            static fn(array $subscription): bool => $subscription['moduleId'] !== $moduleId
        ));
    }

    /**
     * @param array<string, mixed> $diagnostic
     * @param array<string, mixed>|null $sourceModule
     */
    private function reportDiagnostic(array $diagnostic, ?array $sourceModule = null): void
    {
        $diagnostic['level'] = $diagnostic['level'] ?? 'info';
        if (!$this->diagnosticIsObserved($diagnostic['level'], $sourceModule)) {
            return;
        }
        if ($sourceModule && isset($sourceModule['name'])) {
            $diagnostic['module'] = $sourceModule['name'];
        }
        $details = is_array($diagnostic['details'] ?? null) ? $diagnostic['details'] : [];
        $reservedKeys = ['level', 'code', 'message', 'module', 'moduleName', 'originalError', 'details'];
        foreach ($diagnostic as $key => $value) {
            if (!in_array($key, $reservedKeys, true)) {
                $details[$key] = $value;
                unset($diagnostic[$key]);
            }
        }
        $diagnostic['details'] = $details === [] ? (object) [] : $details;

        foreach ($this->moduleDiagnosticSubscriptions as $subscription) {
            if ($sourceModule && ($subscription['moduleId'] ?? null) === ($sourceModule['id'] ?? null)) {
                continue;
            }

            if (!$this->levelAllows($diagnostic['level'], $subscription['level'])) {
                continue;
            }

            try {
                ($subscription['handler'])($diagnostic);
            } catch (\Throwable $error) {
                error_log('[Featurevisor] Diagnostic handler failed: '.$error->getMessage());
            }
        }

        if ($this->levelAllows($diagnostic['level'], $this->logLevel)) {
            if ($this->onDiagnostic) {
                try {
                    ($this->onDiagnostic)($diagnostic);
                } catch (\Throwable $error) {
                    error_log('[Featurevisor] Diagnostic handler failed: '.$error->getMessage());
                }
            } else {
                $this->writeDiagnosticToConsole($diagnostic);
            }
        }

        if ($diagnostic['level'] === 'error') {
            $this->emitter->trigger('error', ['diagnostic' => $diagnostic]);
        }
    }

    /** @param array<string, mixed>|null $sourceModule */
    private function diagnosticIsObserved(string $level, ?array $sourceModule = null): bool
    {
        if ($level === 'error') {
            return true;
        }
        foreach ($this->moduleDiagnosticSubscriptions as $subscription) {
            if ($sourceModule && ($subscription['moduleId'] ?? null) === ($sourceModule['id'] ?? null)) {
                continue;
            }
            if ($this->levelAllows($level, $subscription['level'])) {
                return true;
            }
        }

        return $this->levelAllows($level, $this->logLevel);
    }

    /**
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private function mergeDatafiles(array $previous, array $incoming): array
    {
        $merged = [
            'schemaVersion' => $incoming['schemaVersion'],
            'revision' => $incoming['revision'],
            'segments' => array_merge($previous['segments'] ?? [], $incoming['segments'] ?? []),
            'features' => array_merge($previous['features'] ?? [], $incoming['features'] ?? []),
            'variables' => array_merge($previous['variables'] ?? [], $incoming['variables'] ?? []),
        ];

        if (array_key_exists('featurevisorVersion', $incoming)) {
            $merged['featurevisorVersion'] = $incoming['featurevisorVersion'];
        }

        // Sections merge by entry, as segments do. A top level value that is not an object is replaced whole.
        foreach ([$previous, $incoming] as $index => $source) {
            foreach ($source as $key => $value) {
                if (in_array($key, self::DATAFILE_KEYS, true)) continue;
                $current = $index === 1 && array_key_exists($key, $merged) ? self::sectionEntries($merged[$key]) : null;
                $next = $current === null ? null : self::sectionEntries($value);
                $merged[$key] = $next === null ? $value : array_replace($current, $next);
            }
        }

        return $merged;
    }

    /**
     * The entries of a section, a top level value that is an object, or null for any other value.
     *
     * @param mixed $value
     * @return array<string|int, mixed>|null
     */
    private static function sectionEntries($value): ?array
    {
        if ($value instanceof \stdClass) return get_object_vars($value);
        return is_array($value) && ($value === [] || !Internal\Normalize::isList($value)) ? $value : null;
    }

    /**
     * @param array<string, mixed> $datafile
     * @return array<string, array<string|int, mixed>>
     */
    private static function sectionsOf(array $datafile): array
    {
        $sections = [];
        foreach ($datafile as $key => $value) {
            if (in_array($key, self::DATAFILE_KEYS, true)) continue;
            $entries = self::sectionEntries($value);
            if ($entries !== null) $sections[(string) $key] = $entries;
        }
        return $sections;
    }

    /** @return array<string|int, mixed>|null */
    private function getSection(string $name): ?array
    {
        if (array_key_exists($name, $this->sectionCache)) return $this->sectionCache[$name];
        $entries = in_array($name, self::DATAFILE_KEYS, true) || !array_key_exists($name, $this->datafile)
            ? null
            : self::sectionEntries($this->datafile[$name]);
        // Names a request can choose are not kept past a few, whatever the datafile holds.
        if (count($this->sectionCache) < 64) $this->sectionCache[$name] = $entries;
        return $entries;
    }

    /**
     * Answers a package's conditions with this instance's engine, in one
     * dependency session whose root is the package's entry.
     *
     * @param mixed $conditions
     * @param array<string, mixed> $context
     * @param array<string, mixed> $options
     * @param array<string, mixed> $module
     */
    private function matchPackageConditions($conditions, array $context, array $options, array $module): bool
    {
        $type = (string) ($options['type'] ?? $module['name'] ?? 'package');
        $key = isset($options['key']) ? (string) $options['key'] : null;
        try {
            $dependencies = $this->getEvaluationDependencies($context);
            $session = $dependencies['__featurevisorSession'] ?? new EvaluationSession();
            $dependencies['__featurevisorSession'] = $session;
            $readers = is_array($options['readers'] ?? null) ? $options['readers'] : [];
            $root = ['type' => $type];
            if ($key !== null) $root['__featurevisorEntryKey'] = $key;
            return $session->run($root, false, fn(): array => [
                'matched' => $this->answerPackageConditions($conditions, $dependencies, $readers, $type, $key),
            ])['matched'];
        } catch (\Throwable $error) {
            $this->reportPackageFailure('matchConditions failed', $error, $type, $key);
            return false;
        }
    }

    /**
     * A package's evaluation of one of its entries, for the module API's read and, strict, its
     * evaluate. The request's context is merged over the instance's, every module's
     * beforeEvaluation runs in the evaluation's session, then the callback runs with the scope.
     *
     * read returns what the callback returns. A module that throws reports evaluation_error, and
     * the read goes on with the options from before the modules. A condition that fails reports
     * evaluation_error and fails only itself.
     *
     * evaluate keeps the first failure, a module's, the callback's or a condition's: every
     * condition after it throws it again, and the answer is error whatever the callback returns,
     * with one evaluation_error. Otherwise the callback's answer becomes a new evaluation, which
     * goes through afterEvaluation. Either way it is observed once the session has ended.
     *
     * The evaluation is named by the request, whatever options a module returns.
     *
     * @param array<string, mixed> $request
     * @return mixed
     */
    private function evaluatePackage(array $request, callable $callback, bool $strict)
    {
        $type = (string) ($request['type'] ?? 'package');
        $key = isset($request['key']) ? (string) $request['key'] : null;
        $requested = is_array($request['context'] ?? null) ? $request['context'] : [];
        $session = new EvaluationSession();
        $root = ['type' => $type];
        if ($key !== null) $root['__featurevisorEntryKey'] = $key;
        // What the evaluation's conditions and modules read, made when the first of them asks.
        $made = null;
        $dependencies = function () use (&$made, $requested, $session): array {
            if ($made === null) {
                $made = $this->getEvaluationDependencies($requested);
                $made['__featurevisorSession'] = $session;
            }
            return $made;
        };
        $context = null;
        // One session for every condition the package answers in this evaluation.
        $result = $session->run($root, false, function () use ($dependencies, $requested, $root, $type, $key, $session, $callback, $strict, &$context): array {
            $failure = null;
            $evaluated = null;
            if ($this->modulesManager->hasBeforeEvaluation()) {
                $options = array_merge($dependencies(), $root, ['key' => $key]);
                try {
                    $evaluated = $this->modulesManager->runBeforeEvaluationModules($options);
                } catch (\Throwable $error) {
                    // None of the phase's changes apply, the session's name for the entry included.
                    $evaluated = $options;
                    $session->updateCurrent($options);
                    if ($strict) $failure = $error;
                    else $this->reportPackageFailure('beforeEvaluation failed', $error, $type, $key);
                }
                $evaluated['__featurevisorSession'] = $session;
                foreach (['stickyFeatures', 'stickyVariables'] as $field) {
                    $sourceKey = '__featurevisor'.ucfirst($field).'Source';
                    if (($evaluated[$field] ?? null) !== ($options[$field] ?? null)) {
                        $value = $evaluated[$field] ?? [];
                        $evaluated[$sourceKey] = static fn(): array => $value;
                    }
                }
                $context = is_array($evaluated['context'] ?? null) ? $evaluated['context'] : [];
            } else {
                // Without a beforeEvaluation hook the options are the dependencies' with the entry's name,
                // made when a condition first reads them.
                $context = $requested !== [] ? array_merge($this->context, $requested) : $this->context;
            }
            // Each call reads through its own readers, never kept in the options the evaluation shares.
            // One closure answers both, so an evaluation makes one, and a read is a call that names a source.
            $scope = new PackageEvaluationScope($context, $strict
                ? function ($conditions, array $readers, $source = null) use (&$evaluated, $dependencies, $root, $key, $type, &$failure) {
                    if ($failure !== null) throw $failure;
                    try {
                        $evaluated ??= array_merge($dependencies(), $root, ['key' => $key]);
                        // A feature's own conditions and a variable's never see a package's readers.
                        return $source !== null
                            ? $this->read($source, $evaluated, null)
                            : $this->answerPackageConditions($conditions, $evaluated, $readers, $type, $key);
                    } catch (\Throwable $error) {
                        $failure = $error;
                        throw $error;
                    }
                }
                : function ($conditions, array $readers, $source = null) use (&$evaluated, $dependencies, $root, $key, $type) {
                    try {
                        $evaluated ??= array_merge($dependencies(), $root, ['key' => $key]);
                        return $source !== null
                            ? $this->read($source, $evaluated, null)
                            : $this->answerPackageConditions($conditions, $evaluated, $readers, $type, $key);
                    } catch (\Throwable $error) {
                        $this->reportPackageFailure($source !== null ? 'read failed' : 'matchConditions failed', $error, $type, $key);
                        return $source !== null ? $this->missing : false;
                    }
                }, $failure);
            if (!$strict) return ['result' => $callback($scope)];

            try {
                $answer = $failure === null ? $callback($scope) : null;
                // A failure, a module's or a condition's, fails the answer whatever the callback did with it.
                if ($failure !== null) throw $failure;
                if (!is_array($answer) || !is_string($answer['reason'] ?? null)) {
                    throw new \TypeError('The callback of evaluate for '.$type.' "'.$key.'" answered no reason. '
                        .'Answer [\'reason\' => ..., \'details\' => ...], or use read for a result that is not an answer.');
                }
                // An error is thrown, so it has an error, one diagnostic, and no afterEvaluation.
                if ($answer['reason'] === Evaluation::ERROR) {
                    throw new \RuntimeException('The callback of evaluate for '.$type.' "'.$key.'" answered error. Throw the error instead.');
                }
                $evaluation = array_key_exists('details', $answer)
                    ? ['type' => $type, 'key' => $key, 'reason' => $answer['reason'], 'details' => $answer['details']]
                    : ['type' => $type, 'key' => $key, 'reason' => $answer['reason']];
                return $evaluated === null && !$this->modulesManager->hasAfterEvaluation()
                    ? $evaluation
                    : $this->modulesManager->runAfterEvaluationModules($evaluation, $evaluated ?? array_merge($dependencies(), $root, ['key' => $key]));
            } catch (\Throwable $error) {
                $error = $failure ?? $error;
                $this->reportPackageFailure('Package evaluation failed', $error, $type, $key);
                return ['type' => $type, 'key' => $key, 'reason' => Evaluation::ERROR, 'error' => $error];
            }
        });
        if (!$strict) return $result['result'];
        // Observed once the evaluation's session has ended, so an observer that evaluates starts its own.
        if ($this->modulesManager->observers !== []) $this->modulesManager->observe($result, $context ?? [], 'application');
        return $result;
    }

    /**
     * One evaluation_error for a package's evaluation, to every diagnostic receiver, the
     * package's own module included.
     */
    private function reportPackageFailure(string $message, \Throwable $error, string $type, ?string $key): void
    {
        $this->reportDiagnostic([
            'level' => 'error',
            'code' => 'evaluation_error',
            'message' => $message,
            'originalError' => $error,
            'details' => $key === null ? ['type' => $type] : ['type' => $type, 'key' => $key],
        ]);
    }

    private function validateLogLevel(string $level): string
    {
        if (!in_array($level, self::LOG_LEVELS, true)) {
            throw new \InvalidArgumentException('Invalid log level');
        }

        return $level;
    }

    private function levelAllows(string $diagnosticLevel, string $configuredLevel): bool
    {
        if (!in_array($diagnosticLevel, self::LOG_LEVELS, true) || !in_array($configuredLevel, self::LOG_LEVELS, true)) {
            return false;
        }

        return array_search($configuredLevel, self::LOG_LEVELS, true) >= array_search($diagnosticLevel, self::LOG_LEVELS, true);
    }

    /** @param array<string, mixed> $diagnostic */
    private function writeDiagnosticToConsole(array $diagnostic): void
    {
        $message = '[Featurevisor] '.($diagnostic['message'] ?? ($diagnostic['code'] ?? 'diagnostic')).' '.
            json_encode($diagnostic, JSON_UNESCAPED_SLASHES);

        if (defined('STDOUT')) {
            fwrite(STDOUT, $message.PHP_EOL);
        } else {
            error_log($message);
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function getContext(array $context = []): array
    {
        return !empty($context) ? array_merge($this->context, $context) : $this->context;
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     stickyFeatures?: array<string, mixed>
     * } $options
     * @return Child
     */
    public function spawn(array $context = [], array $options = []): Child
    {
        return new Child([
            'parent' => $this,
            'context' => $this->getContext($context),
            'stickyFeatures' => $options['stickyFeatures'] ?? null,
            'stickyVariables' => $options['stickyVariables'] ?? null,
        ]);
    }

    private function getRegex(string $pattern, string $flags = ''): string
    {
        $cacheKey = $pattern.'-'.$flags;
        if (isset($this->regexCache[$cacheKey])) {
            return $this->regexCache[$cacheKey];
        }

        $pcreFlags = '';
        // Before PHP 8.2, str_split('') returns [''] rather than [].
        foreach ($flags === '' ? [] : str_split($flags) as $flag) {
            if (strpos('imsu', $flag) !== false && strpos($pcreFlags, $flag) === false) {
                $pcreFlags .= $flag;
            } elseif ($flag !== 'g' && $flag !== 'y') {
                throw new \InvalidArgumentException('Invalid regular expression flag: '.$flag);
            }
        }

        // D ends $ at the end of the value, never before a final line break, unless m makes it every line's.
        $this->regexCache[$cacheKey] = '~(*UTF)'.str_replace('~', '\\~', self::normalizePortableRegex($pattern, $flags)).'~'.$pcreFlags.'D';

        return $this->regexCache[$cacheKey];
    }

    /** JavaScript's whitespace and line terminators, for \s. */
    private const PORTABLE_SPACES = '\\t\\n\\x{0B}\\f\\r \\x{A0}\\x{1680}\\x{2000}-\\x{200A}\\x{2028}\\x{2029}\\x{202F}\\x{205F}\\x{3000}\\x{FEFF}';
    /** Everything else, for \S inside a class. */
    private const PORTABLE_NOT_SPACES = '\\x{00}-\\x{08}\\x{0E}-\\x{1F}\\x{21}-\\x{9F}\\x{A1}-\\x{167F}\\x{1681}-\\x{1FFF}\\x{200B}-\\x{2027}\\x{202A}-\\x{202E}'
        .'\\x{2030}-\\x{205E}\\x{2060}-\\x{2FFF}\\x{3001}-\\x{FEFE}\\x{FF00}-\\x{10FFFF}';

    /**
     * A portable pattern in PCRE's syntax, meaning what it means in JavaScript
     * with the same flags: \d and \w are ASCII, \s is JavaScript's whitespace,
     * and without s a dot refuses only JavaScript's line terminators, where
     * PCRE's takes \r, U+2028 and U+2029.
     */
    private static function normalizePortableRegex(string $pattern, string $flags = ''): string
    {
        $dotAll = strpos($flags, 's') !== false;
        $inside = ['d' => '0-9', 'D' => '\\x{0}-\\x{2F}\\x{3A}-\\x{10FFFF}', 'w' => 'A-Za-z0-9_', 'W' => '\\x{0}-\\x{2F}\\x{3A}-\\x{40}\\x{5B}-\\x{5E}\\x{60}\\x{7B}-\\x{10FFFF}',
            's' => self::PORTABLE_SPACES, 'S' => self::PORTABLE_NOT_SPACES];
        $outside = ['d' => '[0-9]', 'D' => '[^0-9]', 'w' => '(?-i:[A-Za-z0-9_])', 'W' => '(?-i:[^A-Za-z0-9_])',
            's' => '['.self::PORTABLE_SPACES.']', 'S' => '[^'.self::PORTABLE_SPACES.']'];
        $result = '';
        $inClass = false;
        for ($index = 0, $length = strlen($pattern); $index < $length; ++$index) {
            $char = $pattern[$index];
            if ($char === '\\' && $index + 1 < $length) {
                $code = $pattern[++$index];
                $result .= ($inClass ? $inside : $outside)[$code] ?? '\\'.$code;
                continue;
            }
            if ($char === '[' && !$inClass) $inClass = true;
            elseif ($char === ']' && $inClass) $inClass = false;
            elseif ($char === '.' && !$inClass && !$dotAll) {
                $result .= '[^\\n\\r\\x{2028}\\x{2029}]';
                continue;
            }
            $result .= $char;
        }
        return $result;
    }

    /**
     * Whether a package's conditions match, answered by the one engine with the
     * package's readers. Conditions written as JSON text, as Core writes them by
     * default, are parsed and checked once per text for the datafile, and a bare
     * segment key stays a key. Objects, as JSON decodes them, are checked once per
     * object, held so no other object takes their id, and answered as they are on
     * each call, so a change to one is read. Arrays have no identity, so each entry
     * keeps the last array it gave, and an array equal to it, which === tells at
     * once when it is the same array, is not checked again. Each check is kept per
     * set of reader names as given, a later call costing one lookup. A segment
     * failing closed anywhere in the block fails the whole block, even under not.
     *
     * @param mixed $conditions
     * @param array<string, callable> $readers
     */
    private function answerPackageConditions($conditions, array $dependencies, array $readers, string $type, ?string $key): bool
    {
        // Names as given, so a call builds nothing to sort. One reader, the usual case, is its own name.
        $names = $readers === [] ? '' : (count($readers) === 1 ? (string) array_key_first($readers) : implode("\0", array_keys($readers)));
        if (is_array($conditions)) {
            $entry = $type."\n".($key ?? "\0");
            $check = $this->packageArrays[$entry] ?? null;
            // Equal arrays hold the same constructs, and are answered as given.
            if ($check === null || $check->conditions !== $conditions) {
                $check = new Internal\PackageCheck($conditions);
                if (!isset($this->packageArrays[$entry]) && count($this->packageArrays) >= self::PACKAGE_CHECKS_LIMIT) $this->packageArrays = [];
                $this->packageArrays[$entry] = $check;
            }
        } elseif (is_string($conditions)) {
            $check = $this->packageTexts[$conditions] ?? null;
            if ($check === null) {
                $text = ltrim($conditions);
                if ($text === '' || strpos('{["', $text[0]) === false) return $this->conditionsAreMatched($conditions, $dependencies);
                try {
                    $check = new Internal\PackageCheck($this->parsePackageConditions($conditions, $text));
                } catch (\JsonException $error) {
                    return false;
                }
                if (count($this->packageTexts) >= self::PACKAGE_CHECKS_LIMIT) $this->packageTexts = [];
                $this->packageTexts[$conditions] = $check;
            }
        } elseif ($conditions instanceof \stdClass) {
            $id = spl_object_id($conditions);
            $check = $this->packageObjects[$id] ?? null;
            if ($check === null) {
                $check = new Internal\PackageCheck($conditions);
                if (count($this->packageObjects) >= self::PACKAGE_CHECKS_LIMIT) $this->packageObjects = [];
                $this->packageObjects[$id] = $check;
            }
        } else {
            return $this->conditionsAreMatched($conditions, $dependencies);
        }
        $found = $check->found[$names] ?? $check->found($readers, $names);
        if ($found !== '') {
            $this->reportPackageUnsupported($type, $key, $readers, $found);
            return false;
        }
        return $this->conditionsAreMatched($check->conditions, $dependencies, $readers === [] ? null : $readers);
    }

    /**
     * Reports a package's conditions holding a construct neither this SDK nor the
     * readers know, once for each entry, set of readers apart from their order and
     * construct, until the datafile changes or the reports start over at their
     * bound. Reports are kept apart from the checks, so checks starting over at
     * theirs report nothing again.
     *
     * @param array<string, callable> $readers
     */
    private function reportPackageUnsupported(string $type, ?string $key, array $readers, string $found): void
    {
        $names = array_map('strval', array_keys($readers));
        sort($names);
        $report = $type."\n".($key ?? "\0")."\n".implode("\0", $names)."\n".$found;
        if (isset($this->packageReports[$report])) return;
        if (count($this->packageReports) >= self::PACKAGE_CHECKS_LIMIT) $this->packageReports = [];
        $this->packageReports[$report] = true;
        $version = $this->datafile['featurevisorVersion'] ?? null;
        $this->reportDiagnostic(Internal\Supported::diagnostic($type, $key, $found, is_string($version) ? $version : null));
    }

    /**
     * A package's conditions as JSON text, parsed for the engine. Objects the
     * unknown check must see, such as {}, stay objects. Text that does not parse is
     * reported on every call, as JavaScript does, never kept, and the exception goes
     * on to the caller.
     *
     * @return mixed
     */
    private function parsePackageConditions(string $conditions, string $text)
    {
        try {
            return Internal\JsonValues::normalizeConditionsValue(json_decode($text, false, 512, JSON_THROW_ON_ERROR), true);
        } catch (\JsonException $error) {
            $this->reportDiagnostic([
                'level' => 'error',
                'code' => 'conditions_parse_error',
                'message' => 'Error parsing conditions',
                'originalError' => $error,
                'details' => ['conditions' => $conditions],
            ]);
            throw $error;
        }
    }

    /** @param mixed $conditions @return mixed */
    private function parseConditionsIfStringified($conditions)
    {
        if (!is_string($conditions) || $conditions === '*') {
            return $conditions;
        }
        $cacheKey = 'json:'.$conditions;
        if (array_key_exists($cacheKey, $this->expressionCache)) {
            return $this->expressionCache[$cacheKey];
        }

        try {
            $parsed = Internal\JsonValues::normalizeConditionsValue(json_decode($conditions, false, 512, JSON_THROW_ON_ERROR));
            $this->expressionCache[$cacheKey] = $parsed;
            return $parsed;
        } catch (\Throwable $error) {
            $this->reportDiagnostic([
                'level' => 'error',
                'code' => 'conditions_parse_error',
                'message' => 'Error parsing conditions',
                'originalError' => $error,
                'details' => ['conditions' => $conditions],
            ]);
            return $conditions;
        }
    }

    /** @param mixed $segments @return mixed */
    private function parseSegmentsIfStringified($segments)
    {
        if (!is_string($segments) || (($segments[0] ?? '') !== '{' && ($segments[0] ?? '') !== '[')) {
            return $segments;
        }
        $cacheKey = 'json:'.$segments;
        if (!array_key_exists($cacheKey, $this->expressionCache)) {
            $this->expressionCache[$cacheKey] = json_decode($segments, true, 512, JSON_THROW_ON_ERROR);
        }
        return $this->expressionCache[$cacheKey];
    }

    /** @param mixed $conditions @param array<string, mixed> $context */
    private function allConditionsAreMatched($conditions, array $context): bool
    {
        return Conditions::allConditionsAreMatched(
            $conditions,
            $context,
            $this->regexResolver,
            $this->diagnosticReporter
        );
    }

    /** @param mixed $segments @param array<string, mixed> $context */
    private function allSegmentsAreMatched($segments, array $context): bool
    {
        return Conditions::allSegmentsAreMatched(
            $segments,
            $context,
            $this->segmentResolver,
            $this->regexResolver,
            $this->diagnosticReporter
        );
    }

    /** @param array<int, array<string, mixed>> $traffic @param array<string, mixed> $context */
    private function getMatchedTraffic(array $traffic, array $context, array $dependencies): ?array
    {
        foreach ($traffic as $trafficItem) {
            if (array_key_exists('conditions', $trafficItem) && $this->conditionsAreMatched($trafficItem['conditions'], $dependencies)) {
                return $trafficItem;
            }
        }

        return null;
    }

    private function getMatchedAllocation(array $traffic, int $bucketValue): ?array
    {
        foreach ($traffic['allocation'] ?? [] as $allocation) {
            [$start, $end] = $allocation['range'];
            if ($start <= $bucketValue && $end >= $bucketValue) {
                return $allocation;
            }
        }

        return null;
    }

    /** @param string|array<string, mixed> $featureKey @param array<string, mixed> $context */
    private function getMatchedForce($featureKey, array $context, array $dependencies): array
    {
        $feature = is_string($featureKey) ? $this->getFeature($featureKey) : $featureKey;
        if (!$feature) {
            return [];
        }

        foreach ($feature['force'] ?? [] as $index => $force) {
            if (array_key_exists('conditions', $force) && $this->conditionsAreMatched($force['conditions'], $dependencies)) {
                return ['force' => $force, 'forceIndex' => $index];
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     *     __featurevisorChildStickyFeatures?: array<string, mixed>,
     *     __featurevisorChildStickyVariables?: array<string, mixed>
     * } $options
     * @return array
     */
    private function getEvaluationDependencies(array $context, array $options = []): array
    {
        $stickySource = $options['__featurevisorStickyFeaturesSource'] ?? (isset($options['__featurevisorChildStickyFeatures'])
            ? fn(): array => $options['__featurevisorChildStickyFeatures'] : $this->stickyFeaturesSource);
        $variableSource = $options['__featurevisorStickyVariablesSource'] ?? (isset($options['__featurevisorChildStickyVariables'])
            ? fn(): array => $options['__featurevisorChildStickyVariables'] : $this->stickyVariablesSource);
        $dependencies = $this->evaluationDependencies;
        $dependencies['context'] = !empty($options['__featurevisorEffectiveContext']) ? $context : $this->getContext($context);
        $dependencies['stickyFeatures'] = $stickySource();
        $dependencies['stickyVariables'] = $variableSource();
        $dependencies['__featurevisorStickyFeaturesSource'] = $stickySource;
        $dependencies['__featurevisorStickyVariablesSource'] = $variableSource;
        $dependencies['__featurevisorChildGeneration'] = $options['__featurevisorChildGeneration'] ?? null;
        $dependencies['__featurevisorSession'] = $options['__featurevisorSession'] ?? null;
        $dependencies['__featurevisorPrerequisite'] = $options['__featurevisorPrerequisite'] ?? false;
        $dependencies['__featurevisorGeneration'] = $this->generationReader;
        // A bulk getter's own reads, which observers see as bulk.
        if (isset($options['__featurevisorBulk'])) $dependencies['__featurevisorBulk'] = true;
        if (!empty($options['__featurevisorPrerequisite']) && isset($options['__featurevisorSession'])) {
            $dependencies['dependencyOf'] = $options['__featurevisorSession']->dependencyOf();
            $dependencies['dependencyPurpose'] = $options['dependencyPurpose'] ?? 'condition';
        }

        if (array_key_exists('defaultVariationValue', $options)) {
            $dependencies['defaultVariationValue'] = $options['defaultVariationValue'];
        }
        if (array_key_exists('defaultVariableValue', $options)) {
            $dependencies['defaultVariableValue'] = $options['defaultVariableValue'];
        }

        return $dependencies;
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     *     __featurevisorChildStickyFeatures?: array<string, mixed>,
     *     __featurevisorChildStickyVariables?: array<string, mixed>
     * } $options
     * @return array<string, mixed>
     */
    public function evaluateFlag(string $featureKey, array $context = [], array $options = []): array
    {
        $deps = $this->getEvaluationDependencies($context, $options);
        // Written in place, since the dependencies are this call's own.
        $deps['type'] = 'flag';
        $deps['featureKey'] = $featureKey;

        return Evaluate::evaluateWithModules($deps);
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     */
    public function isEnabled(string $featureKey, array $context = [], array $options = []): bool
    {
        try {
            $evaluation = $this->evaluateFlag($featureKey, $context, $options);

            return ($evaluation['enabled'] ?? false) === true;
        } catch (\Throwable $error) {
            if ($error instanceof RequirementError && !empty($options['__featurevisorPrerequisite'])) throw $error;
            $this->reportDiagnostic([
                'level' => 'error',
                'code' => 'evaluation_error',
                'message' => 'isEnabled failed',
                'originalError' => $error,
                'details' => ['featureKey' => $featureKey],
            ]);

            return false;
        }
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     * @return array<string, mixed>
     */
    public function evaluateVariation(string $featureKey, array $context = [], array $options = []): array
    {
        $deps = $this->getEvaluationDependencies($context, $options);
        $deps['type'] = 'variation';
        $deps['featureKey'] = $featureKey;

        return Evaluate::evaluateWithModules($deps);
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     * @return mixed|null
     */
    public function getVariation(string $featureKey, array $context = [], array $options = [])
    {
        try {
            $evaluation = $this->evaluateVariation($featureKey, $context, $options);

            if (array_key_exists('variationValue', $evaluation)) {
                return $evaluation['variationValue'];
            }

            if (isset($evaluation['variation']) && array_key_exists('value', $evaluation['variation'])) {
                return $evaluation['variation']['value'];
            }

            return null;
        } catch (\Throwable $e) {
            if ($e instanceof RequirementError && !empty($options['__featurevisorPrerequisite'])) throw $e;
            $this->reportDiagnostic([
                'level' => 'error',
                'code' => 'evaluation_error',
                'message' => 'getVariation failed',
                'originalError' => $e,
                'details' => [
                    'action' => 'getVariation',
                    'featureKey' => $featureKey,
                ],
            ]);
            return $options['defaultVariationValue'] ?? null;
        }
    }

    /**
     * @param string|array<string, mixed>|null $variableKeyOrContext
     * @param array<string, mixed> $contextOrOptions
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     * @return array<string, mixed>
     */
    public function evaluateVariable(string $featureOrVariableKey, string|array|null $variableKeyOrContext = null, array $contextOrOptions = [], array $options = []): array
    {
        if (!is_string($variableKeyOrContext)) {
            return $this->evaluateGlobalVariable($featureOrVariableKey, $variableKeyOrContext ?? [], $contextOrOptions);
        }
        $deps = $this->getEvaluationDependencies($contextOrOptions, $options);
        $deps['type'] = 'variable';
        $deps['featureKey'] = $featureOrVariableKey;
        $deps['variableKey'] = $variableKeyOrContext;

        return Evaluate::evaluateWithModules($deps);
    }

    /** @param mixed $conditions @param array<string, callable>|null $readers */
    private function conditionsAreMatched($conditions, array $dependencies, ?array $readers = null): bool
    {
        try { return $this->matchConditions($conditions, $dependencies, $readers); }
        catch (Internal\ConditionsParseFailure $error) { return false; }
    }

    /** @param mixed $source */
    private static function readsAttribute($source): bool
    {
        return is_array($source) && is_string($source['attribute'] ?? null);
    }

    private static function attributeOnlyConditions($conditions): bool
    {
        if (!is_array($conditions)) return false;
        // A comparison whose other side reads a variable or a feature needs the dependency session.
        if (isset($conditions['attribute'])) return !isset($conditions['valueFrom']) || self::readsAttribute($conditions['valueFrom']);
        if (array_key_exists('variable', $conditions) || array_key_exists('feature', $conditions)) return false;
        if (!Internal\Normalize::isList($conditions)) {
            foreach (['and', 'or', 'not'] as $operator) {
                if (array_key_exists($operator, $conditions)) {
                    $conditions = $conditions[$operator];
                    break;
                }
            }
        }
        if (!Internal\Normalize::isList($conditions)) return false;
        foreach ($conditions as $child) if (!self::attributeOnlyConditions($child)) return false;
        return true;
    }

    /**
     * The one condition engine, for flags, variables and a package's own conditions.
     * Readers answer leaves only a package knows, such as input. They are passed
     * here rather than kept in the dependencies, so the features and variables a
     * condition reads are evaluated as themselves, never with a package's readers.
     *
     * @param mixed $conditions
     * @param array<string, callable>|null $readers
     */
    private function matchConditions($conditions, array $dependencies, ?array $readers = null): bool
    {
        if ($conditions instanceof Internal\InvalidConditions) throw new Internal\ConditionsParseFailure();
        if ($conditions === '*') return true;
        if (is_string($conditions)) {
            $segment = $this->getSegment($conditions);
            if ($segment === null) return false;
            // Whether a segment reads attributes alone is worked out once, and kept beside its
            // parsed conditions until an update replaces it.
            if ($this->entityCache['attributeOnly'][$conditions] ??= self::attributeOnlyConditions($segment['conditions'] ?? null)) {
                return $this->matchConditions($segment['conditions'] ?? null, $dependencies);
            }
            return $dependencies['__featurevisorSession']->segment(
                $conditions, fn(): bool => $this->matchConditions($segment['conditions'] ?? null, $dependencies)
            );
        }
        if (!is_array($conditions)) {
            // A package's conditions given as decoded JSON are read as they are met.
            if (!$conditions instanceof \stdClass) return false;
            $conditions = get_object_vars($conditions);
        }
        // Attributes first: after the unknown check nothing else sits beside one.
        if (isset($conditions['attribute'])) {
            // Two attributes compared need only the context. Anything else on the other
            // side is read through the dependency session.
            if (!isset($conditions['valueFrom']) || self::readsAttribute($conditions['valueFrom'])) {
                try {
                    return Conditions::conditionIsMatched($conditions, $dependencies['context'], $this->regexResolver);
                } catch (\Throwable $error) {
                    $this->reportDiagnostic([
                        'level' => 'warn',
                        'code' => 'condition_match_error',
                        'message' => $error->getMessage(),
                        'originalError' => $error,
                        'details' => ['condition' => $conditions, 'context' => $dependencies['context']],
                    ]);
                    return false;
                }
            }
            return $this->comparisonIsMatched($conditions, $dependencies, $readers);
        }
        if (array_key_exists('variable', $conditions)) {
            return isset($conditions['valueFrom'])
                ? $this->comparisonIsMatched($conditions, $dependencies, $readers)
                : $this->variableConditionIsMatched($conditions, $dependencies);
        }
        if (isset($conditions['feature'])) {
            $flag = $this->evaluateDependencyFeature('flag', $conditions['feature'], $dependencies);
            if ((($flag['enabled'] ?? false) === true) !== ($conditions['enabled'] ?? true)) return false;
            if (!array_key_exists('variation', $conditions)) return true;
            $variation = $this->evaluateDependencyFeature('variation', $conditions['feature'], $dependencies);
            $actual = array_key_exists('variationValue', $variation) ? $variation['variationValue'] : ($variation['variation']['value'] ?? null);
            return $actual === $conditions['variation'];
        }
        if ($readers !== null) {
            // A leaf only a package knows, such as input, is read through the package's reader.
            // The unknown check leaves one reader's key per leaf, so walking the readers,
            // of which there are few, finds it.
            foreach ($readers as $name => $_) {
                if (array_key_exists($name, $conditions)) return $this->readerLeafIsMatched($conditions, (string) $name, $dependencies, $readers);
            }
        }
        foreach (['and', 'or', 'not'] as $operator) {
            if (!isset($conditions[$operator]) || !Internal\Normalize::isList($conditions[$operator])) continue;
            $items = $conditions[$operator];
            if ($items === []) return false;
            if ($operator === 'or') {
                foreach ($items as $item) if ($this->matchConditions($item, $dependencies, $readers)) return true;
                return false;
            }
            $matched = true;
            foreach ($items as $item) if (!$this->matchConditions($item, $dependencies, $readers)) { $matched = false; break; }
            return $operator === 'not' ? !$matched : $matched;
        }
        if (Internal\Normalize::isList($conditions) && $conditions !== []) {
            foreach ($conditions as $item) if (!$this->matchConditions($item, $dependencies, $readers)) return false;
            return true;
        }
        return false;
    }

    /**
     * An attribute, a variable or a feature's variable compared with what its
     * valueFrom reads, with the safe rule for a missing side. Nothing on the other
     * side is read when the left side is missing, since nothing can match.
     *
     * @param array<string, mixed> $leaf
     * @param array<string, callable>|null $readers
     */
    private function comparisonIsMatched(array $leaf, array $dependencies, ?array $readers): bool
    {
        try {
            $value = $this->read($leaf, $dependencies, $readers);
            return $value !== $this->missing
                && Internal\Reads::areMatched($value, $this->read($leaf['valueFrom'], $dependencies, $readers), $leaf['operator'] ?? null);
        } catch (\Throwable $error) {
            throw $error instanceof RequirementError ? $error : new RequirementError($error->getMessage(), 0, $error);
        }
    }

    /**
     * What one side of a comparison reads: an attribute from the context, a key a
     * package's reader answers, or a global or feature's variable through the
     * dependency session, with its compiled path. A variable with no value reads as
     * missing, as does a path that finds nothing.
     *
     * @param mixed $source
     * @param array<string, callable>|null $readers
     * @return mixed
     */
    private function read($source, array $dependencies, ?array $readers)
    {
        if (!is_array($source)) {
            if (!$source instanceof \stdClass) return $this->missing;
            $source = get_object_vars($source);
        }
        $attribute = $source['attribute'] ?? null;
        if (is_string($attribute)) return Internal\Reads::attribute($dependencies['context'], $attribute);
        if ($readers !== null) {
            foreach ($readers as $name => $reader) {
                if (array_key_exists($name, $source)) return $reader(self::readerPath($source[$name]));
            }
        }
        if (!is_string($source['variable'] ?? null)) return $this->missing;
        $value = $this->evaluateRequiredVariable($source, $dependencies);
        return array_key_exists('path', $source) ? $this->valueAtPath($value, $source['path']) : $value;
    }

    /**
     * A leaf a package's reader answers, compared with a value or what its
     * valueFrom reads.
     *
     * @param array<string|int, mixed> $leaf
     * @param array<string, callable> $readers
     */
    private function readerLeafIsMatched(array $leaf, string $kind, array $dependencies, array $readers): bool
    {
        $operator = $leaf['operator'] ?? null;
        if (!is_string($operator)) return false;
        $missing = $this->missing;
        $read = ($readers[$kind])(self::readerPath($leaf[$kind]));
        // value is always a value. valueFrom reads the other side, such as another input.
        if (array_key_exists('valueFrom', $leaf)) {
            $source = $leaf['valueFrom'];
            if ($source instanceof \stdClass) $source = get_object_vars($source);
            $other = is_array($source) ? Internal\Supported::readerKey($source, $readers) : null;
            if ($other === null) {
                // An attribute, a variable or a feature's variable is read as any comparison
                // reads them, with the safe rule for a missing side.
                try {
                    return $read !== $missing && Internal\Reads::areMatched($read, $this->read($source, $dependencies, null), $operator);
                } catch (\Throwable $error) {
                    throw $error instanceof RequirementError ? $error : new RequirementError($error->getMessage(), 0, $error);
                }
            }
            // Two of a package's reads keep the answers they have had since 4.14. A pattern
            // read from a value is one nobody reviewed, so it never runs.
            if (str_ends_with($operator, 'atches')) return false;
            $compared = ($readers[$other])(self::readerPath($source[$other]));
        } elseif (array_key_exists('value', $leaf)) {
            // Compared with its own value, the leaf is the condition as it is.
            return Conditions::valueIsMatched($read === $missing ? null : $read, $leaf, $this->regexResolver, $read !== $missing);
        } else {
            $compared = $missing;
        }
        if ($compared === $missing) {
            // Without a value to compare, JavaScript compares with undefined: only an
            // absent read equals it, and includes and notIncludes find nothing to look for.
            if ($operator === 'equals') return $read === $missing;
            if ($operator === 'notEquals') return $read !== $missing;
            if ($operator === 'includes' || $operator === 'notIncludes') return false;
            $compared = null;
        }
        $condition = ['operator' => $operator, 'value' => $compared];
        if (is_string($leaf['regexFlags'] ?? null)) $condition['regexFlags'] = $leaf['regexFlags'];
        return Conditions::valueIsMatched($read === $missing ? null : $read, $condition, $this->regexResolver, $read !== $missing);
    }

    /** @param mixed $path */
    private static function readerPath($path): string
    {
        return is_scalar($path) ? (string) $path : '';
    }

    private function evaluateDependencyFeature(string $type, string $key, array $dependencies, string $purpose = 'condition'): array
    {
        // A package's entry key stays with the package, never with the features its conditions read.
        unset($dependencies['type'], $dependencies['featureKey'], $dependencies['variableKey'],
              $dependencies['defaultVariableValue'], $dependencies['defaultVariationValue'],
              $dependencies['key'], $dependencies['__featurevisorEntryKey']);
        // Written in place, since the dependencies are this read's own copy.
        $dependencies['type'] = $type;
        $dependencies['featureKey'] = $key;
        $dependencies['__featurevisorPrerequisite'] = true;
        $dependencies['dependencyPurpose'] = $purpose;
        return Evaluate::evaluateWithModules($dependencies);
    }

    /** @param mixed $required @return mixed */
    private function evaluateRequiredVariable($required, array $dependencies, string $purpose = 'condition')
    {
        $options = [
            '__featurevisorStickyFeaturesSource' => $dependencies['__featurevisorStickyFeaturesSource'] ?? null,
            '__featurevisorStickyVariablesSource' => $dependencies['__featurevisorStickyVariablesSource'] ?? null,
            '__featurevisorChildGeneration' => $dependencies['__featurevisorChildGeneration'] ?? null,
            '__featurevisorPreserveJsonObjects' => true,
            '__featurevisorSession' => $dependencies['__featurevisorSession'] ?? null,
            '__featurevisorPrerequisite' => true,
            'dependencyPurpose' => $purpose,
            '__featurevisorEffectiveContext' => true,
            // A condition tells a variable with no value from null. A composition holds null.
            '__featurevisorNoValue' => $purpose === 'condition',
        ];
        $evaluate = fn() => isset($required['feature'])
            ? $this->getVariable($required['feature'], $required['variable'], $dependencies['context'], $options)
            : $this->getVariable($required['variable'], $dependencies['context'], $options);
        $memoOptions = array_merge($dependencies, ['type' => 'variable', 'variableKey' => $required['variable'], 'dependencyPurpose' => $purpose]);
        unset($memoOptions['featureKey']);
        if (isset($required['feature'])) $memoOptions['featureKey'] = $required['feature'];
        return $dependencies['__featurevisorSession']->memoizeGetter($memoOptions, $evaluate);
    }

    /**
     * A variable compared with a literal value. A variable with no value has always
     * compared as null with a literal, read whole, with no path or an empty one.
     */
    private function variableConditionIsMatched($requirements, array $dependencies): bool
    {
        $value = $this->evaluateRequiredVariable($requirements, $dependencies);
        try {
            if (array_key_exists('path', $requirements)) $value = $this->valueAtPath($value, $requirements['path']);
            $present = true;
            if ($value === $this->missing) {
                $present = empty($requirements['path']);
                $value = null;
            }
            return Conditions::valueIsMatched($value, $requirements, $this->regexResolver, $present);
        } catch (\Throwable $error) {
            throw $error instanceof RequirementError ? $error : new RequirementError($error->getMessage(), 0, $error);
        }
    }

    /**
     * A compiled path into a variable's value, Conditions::missingValue() where it
     * reads nothing. A path that is not compiled, or names __proto__, prototype or
     * constructor, fails the evaluation, as in JavaScript.
     *
     * @param mixed $value
     * @param mixed $path
     * @return mixed
     */
    private function valueAtPath($value, $path)
    {
        if (!is_array($path)) throw new \RuntimeException('Variable requirement path must be compiled');
        foreach ($path as $part) {
            if (is_string($part) && in_array($part, ['__proto__', 'prototype', 'constructor'], true)) {
                throw new \RuntimeException('Unsafe variable requirement path');
            }
            $isNumericPart = is_int($part) || is_float($part);
            $isIndex = $isNumericPart
                && is_finite((float) $part)
                && $part >= 0
                && $part <= 9007199254740991
                && floor((float) $part) === (float) $part;
            // A negative number, a fraction or a part neither text nor a number reads nothing,
            // so the comparison does not match rather than failing the evaluation.
            if (($isNumericPart && !$isIndex) || (!$isNumericPart && !is_string($part))) return $this->missing;
            $index = $isIndex ? (int) $part : null;
            if ($value instanceof \stdClass) {
                if ($index !== null || !property_exists($value, $part)) return $this->missing;
                $value = $value->{$part};
                continue;
            }

            $isListValue = is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
            if (is_string($part) && $isListValue && $part === 'length') {
                $value = count($value);
                continue;
            }
            $arrayStringIndex = is_string($part) && $isListValue && preg_match('/^(0|[1-9][0-9]*)$/', $part) === 1;
            $validContainer = is_array($value) && (($isIndex && $isListValue) || (is_string($part) && !$isListValue) || $arrayStringIndex);
            $lookup = $arrayStringIndex ? (int) $part : ($index ?? $part);
            if (!$validContainer || !array_key_exists($lookup, $value)) return $this->missing;
            $value = $value[$lookup];
        }
        return $value;
    }

    private function evaluateGlobalVariable(string $variableKey, array $context = [], array $options = []): array
    {
        $evaluationOptions = ['type' => 'variable', 'variableKey' => $variableKey, 'context' => !empty($options['__featurevisorEffectiveContext']) ? $context : $this->getContext($context)];
        $session = $options['__featurevisorSession'] ?? new EvaluationSession();
        $options['__featurevisorSession'] = $session;
        $stickySource = $options['__featurevisorStickyFeaturesSource'] ?? (isset($options['__featurevisorChildStickyFeatures'])
            ? fn(): array => $options['__featurevisorChildStickyFeatures'] : $this->stickyFeaturesSource);
        $variableSource = $options['__featurevisorStickyVariablesSource'] ?? (isset($options['__featurevisorChildStickyVariables'])
            ? fn(): array => $options['__featurevisorChildStickyVariables'] : $this->stickyVariablesSource);
        $options['__featurevisorStickyFeaturesSource'] = $stickySource;
        $options['__featurevisorStickyVariablesSource'] = $variableSource;
        if (!empty($options['__featurevisorPrerequisite'])) {
            $evaluationOptions['dependencyOf'] = $session->dependencyOf();
            $evaluationOptions['dependencyPurpose'] = $options['dependencyPurpose'] ?? 'condition';
        }
        if (array_key_exists('defaultVariableValue', $options)) $evaluationOptions['defaultVariableValue'] = $options['defaultVariableValue'];
        $prerequisite = !empty($options['__featurevisorPrerequisite']);
        // Left false by a memo hit, which ran nothing and is not observed again.
        $ran = false;
        try {
            $evaluation = $session->run(array_merge($evaluationOptions, [
                'stickyFeatures' => $stickySource(),
                'stickyVariables' => $variableSource(),
                '__featurevisorStickyFeaturesSource' => $stickySource,
                '__featurevisorStickyVariablesSource' => $variableSource,
                '__featurevisorGeneration' => $this->generationReader,
                '__featurevisorChildGeneration' => $options['__featurevisorChildGeneration'] ?? null,
            ]), $prerequisite, function () use (&$evaluationOptions, &$ran, $options, $session): array {
            $ran = true;
            // Arrays are values, so a beforeEvaluation that throws leaves the options as asked.
            $evaluationOptions = $this->modulesManager->runBeforeEvaluationModules($evaluationOptions);
            $session->updateCurrent($evaluationOptions);
            foreach (['stickyFeatures', 'stickyVariables'] as $field) {
                if (array_key_exists($field, $evaluationOptions)) {
                    $value = $evaluationOptions[$field];
                    $options['__featurevisor'.ucfirst($field).'Source'] = static fn(): array => $value ?? [];
                }
            }
            $options['__featurevisorEffectiveContext'] = true;
            $resolvedKey = $evaluationOptions['variableKey'];
            $resolvedContext = $evaluationOptions['context'];
            $variable = $this->getGlobalVariable($resolvedKey);
            $evaluation = ['type' => 'variable', 'key' => $resolvedKey, 'variableKey' => $resolvedKey, 'reason' => Evaluation::VARIABLE_NOT_FOUND];
            $sticky = $options['__featurevisorStickyVariablesSource']();

            if (array_key_exists($resolvedKey, $sticky)) {
                $evaluation = array_merge($evaluation, ['reason' => Evaluation::STICKY, 'variable' => $variable, 'variableValue' => $sticky[$resolvedKey]]);
            } elseif ($variable) {
                $dependencies = $this->getEvaluationDependencies($resolvedContext, $options);
                $dependencies['__featurevisorSession'] = $session;
                $composed = array_key_exists('compose', $variable);
                if (array_key_exists('conditions', $variable) && !$this->conditionsAreMatched($variable['conditions'], $dependencies)) {
                    $evaluation = array_merge($evaluation, [
                        'reason' => Evaluation::CONDITIONS_UNMET, 'variable' => $variable,
                        'conditions' => Internal\Normalize::publicConditions($variable['conditions']),
                    ]);
                    $valueKey = !$composed && !empty($variable['useDefaultWhenDisabled']) ? 'defaultValue' : 'disabledValue';
                    if (array_key_exists($valueKey, $variable)) $evaluation['variableValue'] = $variable[$valueKey];
                    elseif ($composed) $evaluation['variableValue'] = null;
                } else {
                    $source = $composed ? $this->composeVariable($variable['compose'], $dependencies) : ($variable['defaultValue'] ?? null);
                    $program = $variable['overrideProgram'] ?? null;
                    $overrides = $program ?? ($variable['overrides'] ?? []);
                    $appliedPaths = [];
                    $accumulatedValue = $source;
                    $matchedIndex = null;
                    $matchedOverride = null;
                    for ($index = 0; $index < count($overrides);) {
                        $override = $overrides[$index];
                        $matched = !array_key_exists('conditions', $override)
                            || $this->conditionsAreMatched($override['conditions'], $dependencies);
                        if ($matched) {
                            if ($program !== null) {
                                $accumulatedValue = Mutations::apply($accumulatedValue, $override['operations'] ?? null);
                                $appliedPaths[] = $override['keyPath'] ?? [$override['key']];
                            }
                            $matchedIndex = $index;
                            $matchedOverride = $override;
                            if ($program === null) break;
                        }
                        $next = $program !== null
                            ? ($matched ? ($override['onMatch'] ?? null) : ($override['onMiss'] ?? null))
                            : $index + 1;
                        if (!is_int($next) || $next <= $index || $next > count($overrides)) {
                            throw new \RuntimeException('Invalid variable override program jump');
                        }
                        $index = $next;
                    }
                    if ($matchedOverride !== null) {
                        $evaluation = array_merge($evaluation, [
                            'reason' => Evaluation::VARIABLE_OVERRIDE_RULE,
                            'variable' => $variable,
                            'variableValue' => $program !== null
                                ? $accumulatedValue
                                : (array_key_exists('value', $matchedOverride) ? $matchedOverride['value'] : null),
                            'variableOverrideIndex' => $matchedIndex,
                        ]);
                        if (isset($matchedOverride['key'])) $evaluation['variableOverrideKey'] = $matchedOverride['key'];
                        if (isset($matchedOverride['keyPath'])) $evaluation['variableOverridePath'] = $matchedOverride['keyPath'];
                        if ($program !== null) $evaluation['variableOverridePaths'] = $appliedPaths;
                    } else {
                        $evaluation = array_merge($evaluation, ['reason' => $composed ? Evaluation::VARIABLE_COMPOSED : Evaluation::VARIABLE_DEFAULT, 'variable' => $variable]);
                        if ($composed || array_key_exists('defaultValue', $variable)) $evaluation['variableValue'] = $source;
                    }
                }
                if (!empty($variable['deprecated'])) {
                    $this->reportDiagnostic(['level' => 'warn', 'code' => 'deprecated_variable', 'message' => 'Variable "'.$resolvedKey.'" is deprecated', 'details' => ['variableKey' => $resolvedKey, 'evaluation' => $evaluation]]);
                }
            }
            if (!array_key_exists('variableValue', $evaluation) && array_key_exists('defaultVariableValue', $evaluationOptions)) {
                $evaluation['variableValue'] = $evaluationOptions['defaultVariableValue'];
            }
            if (array_key_exists('variableValue', $evaluation)) {
                $evaluation['variableValue'] = Helpers::copyValue($evaluation['variableValue']);
            }
            $evaluation = $this->modulesManager->runAfterEvaluationModules($evaluation, $evaluationOptions);
            if ($this->diagnosticIsObserved('debug')) {
                $this->reportDiagnostic(['level' => 'debug', 'code' => $evaluation['reason'], 'message' => 'Global variable evaluated', 'details' => $evaluation]);
            }
            return $evaluation;
            });
            if (!$ran) return $evaluation;
        } catch (\Throwable $error) {
            if ($error instanceof RequirementError && $prerequisite) throw $error;
            $evaluation = ['type' => 'variable', 'key' => $evaluationOptions['variableKey'], 'variableKey' => $evaluationOptions['variableKey'], 'reason' => Evaluation::ERROR, 'error' => $error];
            $this->reportDiagnostic(['level' => 'error', 'code' => 'evaluation_error', 'message' => 'Global variable evaluation failed', 'originalError' => $error, 'details' => $evaluation]);
            // The call's default applies whatever failed, as for a feature's variable.
            $evaluation = Evaluate::withDefault($evaluation, $evaluationOptions);
        }
        // Observed once the evaluation's frame of the session has ended, as a getter's is.
        if ($this->modulesManager->observers !== []) {
            $this->modulesManager->observe(
                $evaluation,
                is_array($evaluationOptions['context'] ?? null) ? $evaluationOptions['context'] : [],
                $prerequisite ? 'dependency' : (isset($options['__featurevisorBulk']) ? 'bulk' : 'application')
            );
        }
        return $evaluation;
    }

    private function composeVariable($compose, array $dependencies)
    {
        if (is_string($compose) && $compose !== '') return $this->evaluateRequiredVariable(['variable' => $compose], $dependencies, 'composition');
        if (!is_array($compose) || !Internal\Normalize::isList($compose) || $compose === []) throw new RequirementError('Invalid composition');
        $result = new \stdClass();
        foreach ($compose as $entry) {
            $key = $entry['key'] ?? null;
            if (!is_string($key) || $key === '' || in_array($key, ['__proto__', 'prototype', 'constructor'], true)) throw new RequirementError('Invalid composition property');
            if (isset($entry['variable'])) $value = $this->evaluateRequiredVariable($entry, $dependencies, 'composition');
            elseif (isset($entry['feature'])) {
                $type = ($entry['variation'] ?? false) === true ? 'variation' : 'flag';
                $evaluation = $this->evaluateDependencyFeature($type, $entry['feature'], $dependencies, 'composition');
                $value = $type === 'flag' ? ($evaluation['enabled'] ?? false) === true
                    : (array_key_exists('variationValue', $evaluation) ? $evaluation['variationValue'] : ($evaluation['variation']['value'] ?? null));
            } else throw new RequirementError('Invalid composition source');
            $result->{$key} = $value;
        }
        return $result;
    }

    /**
     * @param string|array<string, mixed>|null $variableKeyOrContext
     * @param array<string, mixed> $contextOrOptions
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     * @return mixed|null
     */
    public function getVariable(string $featureOrVariableKey, string|array|null $variableKeyOrContext = null, array $contextOrOptions = [], array $options = [])
    {
        try {
            $evaluation = $this->evaluateVariable($featureOrVariableKey, $variableKeyOrContext, $contextOrOptions, $options);
            $getterOptions = is_string($variableKeyOrContext) ? $options : $contextOrOptions;
            $preserveJsonObjects = !empty($getterOptions['__featurevisorPreserveJsonObjects']);

            if (array_key_exists('variableValue', $evaluation)) {
                if (
                    (($evaluation['variableSchema']['type'] ?? null) === 'json' || ($evaluation['variable']['type'] ?? null) === 'json') &&
                    !isset($evaluation['variable']['compose']) && is_string($evaluation['variableValue'])
                ) {
                    $value = json_decode($evaluation['variableValue'], false, 512, JSON_THROW_ON_ERROR);
                    return $preserveJsonObjects ? $value : Helpers::objectValueToArray($value);
                }
                return $preserveJsonObjects
                    ? $evaluation['variableValue']
                    : Helpers::objectValueToArray($evaluation['variableValue']);
            }
            // A condition reading the variable tells no value from null.
            return empty($getterOptions['__featurevisorNoValue']) ? null : $this->missing;
        } catch (\Throwable $e) {
            $getterOptions = is_string($variableKeyOrContext) ? $options : $contextOrOptions;
            if ($e instanceof RequirementError && !empty($getterOptions['__featurevisorPrerequisite'])) throw $e;
            $this->reportDiagnostic([
                'level' => 'error',
                'code' => 'evaluation_error',
                'message' => 'getVariable failed',
                'originalError' => $e,
                'details' => [
                    'action' => 'getVariable',
                    'variableKey' => $featureOrVariableKey,
                ],
            ]);
            return $getterOptions['defaultVariableValue'] ?? null;
        }
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     */
    public function getVariableBoolean(string $featureKey, string|array|null $variableKey = null, array $context = [], array $options = []): ?bool
    {
        $value = $this->getVariable($featureKey, $variableKey, $context, $options);
        return Helpers::getValueByType($value, 'boolean');
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     */
    public function getVariableString(string $featureKey, string|array|null $variableKey = null, array $context = [], array $options = []): ?string
    {
        $value = $this->getVariable($featureKey, $variableKey, $context, $options);
        return Helpers::getValueByType($value, 'string');
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     */
    public function getVariableInteger(string $featureKey, string|array|null $variableKey = null, array $context = [], array $options = []): ?int
    {
        $value = $this->getVariable($featureKey, $variableKey, $context, $options);
        return Helpers::getValueByType($value, 'integer');
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     */
    public function getVariableNumber(string $featureKey, string|array|null $variableKey = null, array $context = [], array $options = []): ?float
    {
        $value = $this->getVariable($featureKey, $variableKey, $context, $options);
        return Helpers::getValueByType($value, 'number');
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     */
    public function getVariableArray(string $featureKey, string|array|null $variableKey = null, array $context = [], array $options = []): ?array
    {
        $value = $this->getVariable($featureKey, $variableKey, $context, $options);
        return Helpers::getValueByType($value, 'array');
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     */
    public function getVariableObject(string $featureKey, string|array|null $variableKey = null, array $context = [], array $options = [])
    {
        if (is_string($variableKey)) {
            $options['__featurevisorPreserveJsonObjects'] = true;
        } else {
            $context['__featurevisorPreserveJsonObjects'] = true;
        }
        $value = $this->getVariable($featureKey, $variableKey, $context, $options);
        $value = Helpers::getValueByType($value, 'object');
        return Helpers::objectValueToArray($value);
    }

    /**
     * @param array<string, mixed> $context
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     * @return array<mixed>|mixed|null
     */
    public function getVariableJSON(string $featureKey, string|array|null $variableKey = null, array $context = [], array $options = [])
    {
        if (is_string($variableKey)) {
            $options['__featurevisorPreserveJsonObjects'] = true;
        } else {
            $context['__featurevisorPreserveJsonObjects'] = true;
        }
        $value = $this->getVariable($featureKey, $variableKey, $context, $options);
        return Helpers::objectValueToArray($value);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string> $featureKeys
     * @param array{
     *     defaultVariationValue?: mixed,
     *     defaultVariableValue?: mixed,
     * } $options
     * @return array<string, mixed>
     */
    public function getFeatureEvaluations(array $context = [], array $featureKeys = [], array $options = []): array
    {
        // Its own reads, which observers see as bulk, one that starts observing meanwhile included.
        $options['__featurevisorBulk'] = true;
        $evaluations = [];
        if (empty($featureKeys)) {
            $featureKeys = $this->getFeatureKeys();
        }
        foreach ($featureKeys as $featureKey) {
            // isEnabled
            $flagEvaluation = $this->evaluateFlag($featureKey, $context, $options);
            $evaluatedFeature = [
                'enabled' => isset($flagEvaluation['enabled']) ? $flagEvaluation['enabled'] === true : false,
            ];
            // variation
            if ($this->hasVariations($featureKey)) {
                $variation = $this->getVariation($featureKey, $context, $options);
                if ($variation !== null) {
                    $evaluatedFeature['variation'] = $variation;
                }
            }
            // variables
            $variableKeys = $this->getVariableKeys($featureKey);
            if (!empty($variableKeys)) {
                $evaluatedFeature['variables'] = [];
                foreach ($variableKeys as $variableKey) {
                    $evaluatedFeature['variables'][$variableKey] = $this->getVariable($featureKey, $variableKey, $context, $options);
                }
            }
            $evaluations[$featureKey] = $evaluatedFeature;
        }
        return $evaluations;
    }

    public function getVariableEvaluations(array $context = [], array $variableKeys = [], array $options = []): array
    {
        // Its own reads, which observers see as bulk, one that starts observing meanwhile included.
        $options['__featurevisorBulk'] = true;
        if ($variableKeys === []) $variableKeys = $this->getVariableKeys();
        $evaluations = [];
        foreach ($variableKeys as $variableKey) {
            $evaluations[$variableKey] = $this->getVariable($variableKey, $context, $options);
        }
        return $evaluations;
    }

}
