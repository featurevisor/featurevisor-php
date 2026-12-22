<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** Runs conformance/schemas-evaluations.json: what a schema validation tells modules, and the result built from it. */
final class SchemasEvaluationsConformanceTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../conformance/schemas-evaluations.json'), true, 512, JSON_THROW_ON_ERROR);
        // An unknown kind or version is refused before any case runs.
        if (($fixture['kind'] ?? null) !== 'featurevisor.schemas-evaluations' || ($fixture['schemaVersion'] ?? null) !== 1) {
            throw new \UnexpectedValueException('Unsupported schemas evaluations fixture: '.json_encode([$fixture['kind'] ?? null, $fixture['schemaVersion'] ?? null]));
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
        self::assertSame('featurevisor.schemas-evaluations', $fixture['kind']);
        self::assertSame(1, $fixture['schemaVersion']);
        self::assertNotEmpty($fixture['cases']);
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $case
     */
    public function testCase(array $case): void
    {
        $fixture = self::fixture();
        $modules = [];
        foreach ($case['modules'] ?? [] as $index => $spec) {
            // Only an afterEvaluation that sets fields can be built, so anything else fails the case clearly.
            if (array_keys($spec) !== ['afterEvaluation'] || array_diff(array_keys($spec['afterEvaluation']), ['type', 'set']) !== []) {
                throw new \UnexpectedValueException('Unknown module '.json_encode($spec));
            }
            $after = $spec['afterEvaluation'];
            $modules[] = ['name' => 'case-module-'.$index, 'afterEvaluation' => static fn(array $evaluation): array => $evaluation['type'] === $after['type']
                ? array_merge($evaluation, $after['set'])
                : $evaluation];
        }

        $observations = [];
        $diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            // As JSON text, as an application reads a datafile, so the schemas stay objects.
            'datafile' => json_encode($fixture['datafile'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'context' => $fixture['context'],
            'logLevel' => 'warn',
            'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void {
                if (in_array($diagnostic['level'], ['warn', 'error', 'fatal'], true)) $diagnostics[] = $diagnostic['code'];
            },
        ]);
        foreach ($modules as $module) self::assertNotNull($f->addModule($module));
        $f->addModule([
            'name' => 'recorder',
            'observeEvaluation' => static function (array $evaluation, array $options) use (&$observations): void {
                $record = ['type' => $evaluation['type'], 'key' => $evaluation['key'] ?? null, 'source' => $options['source'], 'reason' => $evaluation['reason']];
                // A value present as null is recorded, and empty details count as absent.
                $field = $evaluation['type'] === 'flag' ? 'enabled' : 'details';
                if (array_key_exists($field, $evaluation) && $evaluation[$field] !== []) $record['value'] = $evaluation[$field];
                $observations[] = $record;
            },
        ]);
        $schemas = Schemas::create($f);
        $result = $schemas->validate($case['schema'], $case['value']);

        // Issues as an unordered list, by path and code, and by mutation where the expected issue gives one.
        $actual = array_map(static fn(SchemaIssue $issue): array => ['path' => $issue->path, 'code' => $issue->code, 'mutation' => $issue->mutation], $result->issues);
        self::assertCount(count($case['issues']), $actual, $case['name']);
        foreach ($case['issues'] as $expected) {
            $found = false;
            foreach ($actual as $index => $issue) {
                if ($issue['path'] !== $expected['path'] || $issue['code'] !== $expected['code']) continue;
                if (array_key_exists('mutation', $expected) && $issue['mutation'] !== $expected['mutation']) continue;
                unset($actual[$index]);
                $found = true;
                break;
            }
            self::assertTrue($found, $case['name'].': missing '.json_encode($expected));
        }

        self::assertSame(self::observations($case['observations']), self::observations($observations), $case['name']);
        // A case without diagnostics expects none.
        $expectedDiagnostics = $case['diagnostics'] ?? [];
        sort($expectedDiagnostics);
        sort($diagnostics);
        self::assertSame($expectedDiagnostics, $diagnostics, $case['name']);
        $f->close();
    }

    /**
     * Observations to compare: keys sorted, and a schema's issues as an unordered list. A hash
     * left out counts as absent.
     *
     * @param array<int, array<string, mixed>> $observations
     * @return array<int, string>
     */
    private static function observations(array $observations): array
    {
        return array_map(static function (array $observation): string {
            if (isset($observation['value']['issues'])) {
                $issues = array_map(static fn(array $issue): string => self::canonical($issue), $observation['value']['issues']);
                sort($issues);
                $observation['value']['issues'] = $issues;
            }
            return self::canonical($observation);
        }, $observations);
    }

    /**
     * JSON text with every map's keys sorted.
     *
     * @param mixed $value
     */
    private static function canonical($value): string
    {
        if (is_array($value) && $value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value, SORT_STRING);
            $parts = [];
            foreach ($value as $key => $item) $parts[] = json_encode((string) $key).':'.self::canonical($item);
            return '{'.implode(',', $parts).'}';
        }
        if (is_array($value)) return '['.implode(',', array_map([self::class, 'canonical'], $value)).']';
        return (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
    }
}
