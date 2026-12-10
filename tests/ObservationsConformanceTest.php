<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;
use PHPUnit\Framework\TestCase;

/** Runs conformance/sdk-observations.json: what observers see of every evaluation, and the answers around it. */
final class ObservationsConformanceTest extends TestCase
{
    /** The module phases and parts the fixture may describe, which this runner can build. */
    private const KNOWN = [
        'beforeEvaluation' => ['context', 'throwFor', 'featureKey'],
        'afterEvaluation' => ['type', 'set', 'throwFor'],
        'bucketKey' => ['throws'],
        'observeEvaluation' => ['throws'],
    ];

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../conformance/sdk-observations.json'), true, 512, JSON_THROW_ON_ERROR);
        // An unknown kind or version is refused before any case runs.
        if (($fixture['kind'] ?? null) !== 'featurevisor.sdk-observations' || ($fixture['schemaVersion'] ?? null) !== 1) {
            throw new \UnexpectedValueException('Unsupported observations fixture: '.json_encode([$fixture['kind'] ?? null, $fixture['schemaVersion'] ?? null]));
        }
        return $fixture;
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public function cases(): array
    {
        $cases = [];
        foreach (self::fixture()['cases'] as $case) $cases[$case['name']] = [$case];
        return $cases;
    }

    public function testIsTheFixtureThisRunnerReads(): void
    {
        $fixture = self::fixture();
        self::assertSame('featurevisor.sdk-observations', $fixture['kind']);
        self::assertSame(1, $fixture['schemaVersion']);
        self::assertNotEmpty($fixture['cases']);
    }

    public function testRefusesAModuleItCannotBuild(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        self::moduleOf(['afterEvaluation' => ['type' => 'flag', 'set' => [], 'when' => 'never']], 0);
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $case
     */
    public function testCase(array $case): void
    {
        $fixture = self::fixture();
        // Every module the case describes is read before any is added, so one the runner cannot build fails the case clearly.
        $modules = [];
        foreach ($case['modules'] ?? [] as $index => $spec) $modules[] = self::moduleOf($spec, $index);

        $observations = [];
        $after = [];
        $diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => $fixture['datafile'],
            'context' => $fixture['context'],
            'logLevel' => 'error',
            'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void {
                if ($diagnostic['level'] === 'error') $diagnostics[] = $diagnostic['code'];
            },
        ]);
        foreach ($modules as $module) self::assertNotNull($f->addModule($module));
        $keys = $case['observeContext'] ?? null;
        $f->addModule([
            'name' => 'recorder',
            'afterEvaluation' => static function (array $evaluation) use (&$after): array {
                $after[] = ['type' => $evaluation['type'], 'key' => $evaluation['key'] ?? null];
                return $evaluation;
            },
            'observeEvaluation' => static function (array $evaluation, array $options) use (&$observations, $keys): void {
                $observations[] = self::observed($evaluation, $options, $keys);
            },
        ]);
        $api = null;
        $f->addModule(['name' => 'package', 'setup' => static function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        self::assertIsArray($api);

        foreach ($case['calls'] as $position => $call) {
            $label = $case['name'].': call '.$position;
            $method = $call['method'];
            if ($method === 'setDatafile') {
                $f->setDatafile(array_merge($fixture['datafile'], ['revision' => $call['revision']]), true);
                continue;
            }
            if ($method === 'evaluate' || $method === 'read') {
                $value = self::package($api, $method, $call['entry']);
            } else {
                $target = isset($call['child']) ? $f->spawn($call['child']) : $f;
                $args = $call['args'] ?? [];
                // A getter's options come after its keys and its context, an empty one when args give none.
                if (isset($call['options'])) {
                    $names = array_values(array_filter($args, 'is_string'));
                    $context = [];
                    foreach ($args as $arg) {
                        if (is_array($arg)) {
                            $context = $arg;
                            break;
                        }
                    }
                    $args = [...$names, $context, $call['options']];
                }
                $value = $target->{$method}(...$args);
            }
            if (array_key_exists('value', $call)) self::assertSame(self::sorted($call['value']), self::sorted($value), $label);
        }

        self::assertSame(self::sorted($case['observations']), self::sorted($observations), $case['name']);
        if (array_key_exists('afterEvaluation', $case)) self::assertSame($case['afterEvaluation'], $after, $case['name']);
        self::assertSame($case['diagnostics'] ?? [], $diagnostics, $case['name']);
        $f->close();
    }

    /**
     * A value with every map's keys sorted, so two values compare strictly and in any key order.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function sorted($value)
    {
        if (!is_array($value)) return $value;
        $value = array_map([self::class, 'sorted'], $value);
        // array_is_list needs PHP 8.1.
        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) ksort($value);
        return $value;
    }

    /**
     * A module that behaves as the fixture describes it, refusing a phase or part the runner does not know.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private static function moduleOf(array $spec, int $index): array
    {
        foreach ($spec as $phase => $parts) {
            if (!isset(self::KNOWN[$phase])) throw new \UnexpectedValueException('Unknown module phase '.$phase);
            foreach (array_keys($parts) as $part) {
                if (!in_array($part, self::KNOWN[$phase], true)) throw new \UnexpectedValueException('Unknown '.$phase.' part '.$part);
            }
        }
        $module = ['name' => 'case-module-'.$index];
        if (isset($spec['beforeEvaluation'])) {
            $before = $spec['beforeEvaluation'];
            $module['beforeEvaluation'] = static function (array $options) use ($before): array {
                $featureKey = $options['featureKey'] ?? null;
                $key = $featureKey ?? ($options['key'] ?? ($options['variableKey'] ?? null));
                $throwFor = $before['throwFor'] ?? null;
                if ($throwFor !== null && $options['type'] === $throwFor['type'] && $key === $throwFor['key']) {
                    throw new \RuntimeException('module failed');
                }
                if (isset($before['context'])) $options['context'] = array_merge($options['context'], $before['context']);
                if ($featureKey !== null && isset($before['featureKey'][$featureKey])) $options['featureKey'] = $before['featureKey'][$featureKey];
                return $options;
            };
        }
        if (isset($spec['afterEvaluation'])) {
            $after = $spec['afterEvaluation'];
            $module['afterEvaluation'] = static function (array $evaluation) use ($after): array {
                $throwFor = $after['throwFor'] ?? null;
                if ($throwFor !== null && $evaluation['type'] === $throwFor['type'] && ($evaluation['key'] ?? null) === $throwFor['key']) {
                    throw new \RuntimeException('module failed');
                }
                return isset($after['set']) && $evaluation['type'] === ($after['type'] ?? null)
                    ? array_merge($evaluation, $after['set'])
                    : $evaluation;
            };
        }
        if (!empty($spec['bucketKey']['throws'])) {
            $module['bucketKey'] = static function (): string {
                throw new \RuntimeException('bucketKey failed');
            };
        }
        if (!empty($spec['observeEvaluation']['throws'])) {
            $module['observeEvaluation'] = static function (): void {
                throw new \RuntimeException('observer failed');
            };
        }
        return $module;
    }

    /**
     * What an observation records: the envelope, the getter's value or the package's details,
     * and the context values asked for. An empty dictionary of details counts as absent.
     *
     * @param array<string, mixed> $evaluation
     * @param array{source: string, context: array<string, mixed>} $options
     * @param array<int, string>|null $keys
     * @return array<string, mixed>
     */
    private static function observed(array $evaluation, array $options, ?array $keys): array
    {
        // A value present as null is recorded, as JavaScript records any value but undefined.
        $value = null;
        switch ($evaluation['type']) {
            case 'flag':
                $present = array_key_exists('enabled', $evaluation);
                if ($present) $value = $evaluation['enabled'];
                break;
            case 'variation':
                // variationValue ?? variation.value, as JavaScript reads it.
                $value = $evaluation['variationValue'] ?? null;
                $present = $value !== null;
                if (!$present && is_array($evaluation['variation'] ?? null) && array_key_exists('value', $evaluation['variation'])) {
                    $value = $evaluation['variation']['value'];
                    $present = true;
                }
                break;
            case 'variable':
                $present = array_key_exists('variableValue', $evaluation);
                if ($present) $value = $evaluation['variableValue'];
                break;
            default:
                // Empty details count as absent, since PHP cannot tell an empty map from an empty list.
                $present = array_key_exists('details', $evaluation) && $evaluation['details'] !== [];
                if ($present) $value = $evaluation['details'];
        }
        $record = ['type' => $evaluation['type'], 'key' => $evaluation['key'] ?? null, 'source' => $options['source'], 'reason' => $evaluation['reason']];
        if ($present) $record['value'] = $value;
        if ($keys !== null) {
            $record['context'] = [];
            foreach ($keys as $key) $record['context'][$key] = $options['context'][$key] ?? null;
        }
        return $record;
    }

    /**
     * Evaluates or reads the case's entry through the module API, as a package does.
     *
     * @param array<string, callable> $api
     * @param array<string, mixed> $entry
     * @return mixed
     */
    private static function package(array $api, string $method, array $entry)
    {
        $request = ['type' => $entry['type'], 'key' => $entry['key']];
        if ($method === 'read') {
            return $api['read']($request, static fn(PackageEvaluationScope $scope): bool => $scope->matchConditions($entry['conditions']));
        }
        $evaluation = $api['evaluate']($request, static function (PackageEvaluationScope $scope) use ($entry): array {
            $matched = null;
            if (!empty($entry['catch'])) {
                try {
                    $matched = $scope->matchConditions($entry['conditions']);
                } catch (\Throwable $error) {
                    // The callback catches, and still cannot answer in part.
                }
                // Always matched, failed or not, catching again.
                try {
                    if (array_key_exists('then', $entry)) $scope->matchConditions($entry['then']);
                } catch (\Throwable $error) {
                    // Every condition after a failure fails too.
                }
            } else {
                $matched = $scope->matchConditions($entry['conditions']);
            }
            $details = ['matched' => $matched];
            $region = $scope->getContext()['region'] ?? null;
            if ($region !== null) $details['region'] = $region;
            return ['reason' => 'answered', 'details' => $details];
        });
        $value = ['type' => $evaluation['type'], 'key' => $evaluation['key'], 'reason' => $evaluation['reason']];
        if ($evaluation['reason'] !== 'error') $value['details'] = $evaluation['details'];
        else self::assertInstanceOf(\Throwable::class, $evaluation['error']);
        return $value;
    }
}
