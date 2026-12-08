<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;
use PHPUnit\Framework\TestCase;

/** Runs conformance/sdk-package-conditions.json: conditions in a package evaluation, as packages answer them. */
final class PackageConditionsConformanceTest extends TestCase
{
    /** @return array<string, array{0: bool}> */
    public function modes(): array
    {
        // Each case's conditions as PHP arrays, and as objects, as JSON decodes them.
        return ['arrays' => [false], 'objects' => [true]];
    }

    /** @dataProvider modes */
    public function testEveryCase(bool $objects): void
    {
        $text = (string) file_get_contents(__DIR__.'/../conformance/sdk-package-conditions.json');
        $fixture = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $raw = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.sdk-package-conditions', $fixture['kind']);
        self::assertSame(1, $fixture['schemaVersion']);
        self::assertNotEmpty($fixture['cases']);
        $unsupported = 0;
        foreach ($fixture['cases'] as $index => $case) {
            $name = $case['name'];
            $conditions = $objects ? $raw->cases[$index]->conditions : $case['conditions'];
            $diagnostics = [];
            $f = Featurevisor::createFeaturevisor([
                'datafile' => $fixture['datafile'],
                'context' => $fixture['context'],
                'logLevel' => 'warn',
                'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; },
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
            $readers = [];
            if (array_key_exists('input', $case)) {
                $input = $case['input'];
                // An absent key reads as nothing, which differs from null.
                $readers['input'] = static function (string $path) use ($input) {
                    return array_key_exists($path, $input) ? $input[$path] : Conditions::missingValue();
                };
            }
            // Twice, so a cached answer is the answer, each in a package evaluation as a package makes one.
            for ($round = 0; $round < 2; $round++) {
                $matched = $api['evaluate'](
                    ['type' => 'schema', 'key' => 'subject', 'context' => $case['context'] ?? []],
                    static fn(PackageEvaluationScope $scope): bool => $scope->matchConditions($conditions, $readers)
                );
                self::assertSame($case['expected'], $matched, $name);
            }
            // Conditions this SDK does not know report once and never match. Nothing else warns.
            $codes = array_column($diagnostics, 'code');
            if ($codes === ['condition_unsupported']) {
                self::assertFalse($case['expected'], $name);
                self::assertSame('warn', $diagnostics[0]['level'], $name);
                $unsupported++;
            } else {
                self::assertSame([], $codes, $name);
            }
        }
        self::assertGreaterThan(0, $unsupported);
    }
}
