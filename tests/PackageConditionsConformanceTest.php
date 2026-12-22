<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;
use PHPUnit\Framework\TestCase;

/** Runs conformance/sdk-package-conditions.json: conditions in a package evaluation, as packages answer them. */
final class PackageConditionsConformanceTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public function modes(): array
    {
        // Each case's conditions as PHP arrays, as objects, as JSON decodes them, and
        // as JSON text, as Core writes them. Text stays as written.
        return ['arrays' => ['arrays'], 'objects' => ['objects'], 'JSON text' => ['text']];
    }

    /** @dataProvider modes */
    public function testEveryCase(string $mode): void
    {
        $text = (string) file_get_contents(__DIR__.'/../conformance/sdk-package-conditions.json');
        $fixture = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $raw = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.sdk-package-conditions', $fixture['kind']);
        self::assertSame(3, $fixture['schemaVersion']);
        self::assertNotEmpty($fixture['cases']);
        $calls = 0;
        foreach ($fixture['cases'] as $index => $case) {
            $name = $case['name'];
            if (array_key_exists('calls', $case)) {
                // A patch changes an object, so calls run with conditions a package keeps, never as text.
                if ($mode === 'text') continue;
                $calls += $this->runCalls($fixture, $case, $raw->cases[$index], $mode === 'objects');
                continue;
            }
            $conditions = $mode === 'arrays' ? $case['conditions'] : $raw->cases[$index]->conditions;
            if ($mode === 'text' && !is_string($conditions)) {
                $conditions = json_encode($conditions, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            }
            // A fresh instance for each form, so each reports what it reports on its own.
            [$f, $match, $reports, $others] = $this->create($fixture, $case);
            $names = array_key_exists('input', $case) ? ['input'] : [];
            // Twice, so a cached answer is the answer, each in a package evaluation as a package makes one.
            for ($round = 0; $round < 2; $round++) {
                self::assertSame($case['expected'], $match($conditions, 'subject', $names), $name);
            }
            self::assertSame($case['reports'] ?? [], $reports->list, $name);
            self::assertSame([], $others->list, $name);
            $f->close();
        }
        // Every call ran, but none as text.
        $listed = array_sum(array_map(static fn(array $case): int => count($case['calls'] ?? []), $fixture['cases']));
        self::assertGreaterThan(0, $listed);
        self::assertSame($mode === 'text' ? 0 : $listed, $calls);
    }

    /**
     * Makes a case's calls in turn on one instance and one conditions value of the
     * runner's own. Objects are patched in place, as a package holding its own
     * changes them. Arrays are values in PHP, so a package builds the changed array
     * and passes that, and so does the runner. Returns how many calls it made.
     *
     * @param array<string, mixed> $fixture
     * @param array<string, mixed> $case
     */
    private function runCalls(array $fixture, array $case, \stdClass $raw, bool $objects): int
    {
        $name = $case['name'];
        [$f, $match, $reports, $others] = $this->create($fixture, $case);
        $conditions = $objects ? self::copy($raw->conditions) : $case['conditions'];
        foreach ($case['calls'] as $position => $call) {
            foreach ($call['patch'] ?? [] as $patch => $change) {
                if ($objects) {
                    self::setIn($conditions, $change['path'], self::copy($raw->calls[$position]->patch[$patch]->value));
                } else {
                    $conditions = self::with($conditions, $change['path'], $change['value']);
                }
            }
            $reports->list = [];
            $names = $call['readers'] ?? (array_key_exists('input', $case) ? ['input'] : []);
            $label = "$name: call $position";
            self::assertSame($call['expected'], $match($conditions, $call['key'] ?? 'subject', $names), $label);
            self::assertSame($call['reports'] ?? [], $reports->list, $label);
        }
        self::assertSame([], $others->list, $name);
        $f->close();
        return count($case['calls']);
    }

    /**
     * An instance whose package evaluations match, with the reports of unknown
     * constructs it collects, and any other diagnostic, which fails the case for
     * another reason.
     *
     * @param array<string, mixed> $fixture
     * @param array<string, mixed> $case
     * @return array{0: Featurevisor, 1: callable(mixed, string, list<string>): bool, 2: \stdClass, 3: \stdClass}
     */
    private function create(array $fixture, array $case): array
    {
        $reports = (object) ['list' => []];
        $others = (object) ['list' => []];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => $fixture['datafile'],
            'context' => $fixture['context'],
            'logLevel' => 'warn',
            'onDiagnostic' => static function (array $diagnostic) use ($reports, $others): void {
                if ($diagnostic['code'] === 'condition_unsupported') {
                    $details = $diagnostic['details'];
                    $reports->list[] = ['entityType' => $details['entityType'] ?? null, 'entityKey' => $details['entityKey'] ?? null];
                } else {
                    $others->list[] = $diagnostic['level'].' '.$diagnostic['code'];
                }
            },
        ]);
        if (array_key_exists('module', $case)) {
            $added = $case['module']['context'];
            // A module whose beforeEvaluation merges this context over every evaluation's.
            $f->addModule(['name' => 'context', 'beforeEvaluation' => static function (array $options) use ($added): array {
                $options['context'] = array_merge($options['context'], $added);
                return $options;
            }]);
        }
        $api = null;
        $f->addModule(['name' => 'package', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        $input = $case['input'] ?? [];
        // An absent key reads as nothing, which differs from null.
        $read = static function (string $path) use ($input) {
            return array_key_exists($path, $input) ? $input[$path] : Conditions::missingValue();
        };
        $context = $case['context'] ?? [];
        $match = static function ($conditions, string $key, array $names) use (&$api, $read, $context): bool {
            // Readers in the order given, which an array keeps.
            $readers = [];
            foreach ($names as $reader) $readers[$reader] = $read;
            return $api['read'](
                ['type' => 'schema', 'key' => $key, 'context' => $context],
                static fn(PackageEvaluationScope $scope): bool => $scope->matchConditions($conditions, $readers)
            );
        };
        return [$f, $match, $reports, $others];
    }

    /**
     * A copy of a value as JSON decodes it to objects, so the runner owns what it changes.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function copy($value)
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Sets the value at a path in place: in the objects on the way, and in the lists
     * those objects hold.
     *
     * @param mixed $node
     * @param list<int|string> $path
     * @param mixed $value
     */
    private static function setIn(&$node, array $path, $value): void
    {
        $step = array_shift($path);
        if ($node instanceof \stdClass) {
            if ($path === []) $node->{$step} = $value;
            else self::setIn($node->{$step}, $path, $value);
        } elseif (is_array($node)) {
            if ($path === []) $node[$step] = $value;
            else self::setIn($node[$step], $path, $value);
        } else {
            self::fail('The path '.json_encode($step).' leads through a value that holds nothing');
        }
    }

    /**
     * The array with the value at a path replaced, as a package that keeps its
     * conditions as arrays builds it.
     *
     * @param array<int|string, mixed> $node
     * @param list<int|string> $path
     * @param mixed $value
     * @return array<int|string, mixed>
     */
    private static function with(array $node, array $path, $value): array
    {
        $step = array_shift($path);
        $node[$step] = $path === [] ? $value : self::with($node[$step], $path, $value);
        return $node;
    }

    /** Runs the reads of the fixture, each twice on its own instance, as a package's evaluation reads them. */
    public function testEveryRead(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../conformance/sdk-package-conditions.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($fixture['reads']);
        foreach ($fixture['reads'] as $case) {
            $reported = [];
            $f = Featurevisor::createFeaturevisor([
                'datafile' => $fixture['datafile'],
                'context' => $fixture['context'],
                'logLevel' => 'warn',
                'onDiagnostic' => static function (array $diagnostic) use (&$reported): void { $reported[] = $diagnostic['code']; },
            ]);
            if (array_key_exists('module', $case)) {
                $added = $case['module']['context'];
                $f->addModule(['name' => 'context', 'beforeEvaluation' => static function (array $options) use ($added): array {
                    $options['context'] = array_merge($options['context'], $added);
                    return $options;
                }]);
            }
            $api = null;
            $f->addModule(['name' => 'package', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
            for ($round = 0; $round < 2; $round++) {
                $value = $api['read'](
                    ['type' => 'schema', 'key' => 'subject', 'context' => $case['context'] ?? []],
                    static fn(PackageEvaluationScope $scope) => $scope->read($case['source'])
                );
                if ($case['missing'] ?? false) {
                    self::assertSame(Conditions::missingValue(), $value, $case['name']);
                } else {
                    self::assertSame($case['expected'], $value, $case['name']);
                }
            }
            // Every warning and error the read may report is one the case lists.
            self::assertSame([], array_values(array_diff($reported, $case['diagnostics'] ?? [])), $case['name']);
            $f->close();
        }
    }
}
