<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;
use PHPUnit\Framework\TestCase;

/** Runs conformance/sdk-package-conditions.json: conditions in a package evaluation, as packages answer them. */
final class PackageConditionsConformanceTest extends TestCase
{
    public function testEveryCase(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../conformance/sdk-package-conditions.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.sdk-package-conditions', $fixture['kind']);
        self::assertSame(1, $fixture['schemaVersion']);
        self::assertNotEmpty($fixture['cases']);
        foreach ($fixture['cases'] as $case) {
            $f = Featurevisor::createFeaturevisor(['datafile' => $fixture['datafile'], 'context' => $fixture['context'], 'logLevel' => 'fatal']);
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
                    static fn(PackageEvaluationScope $scope): bool => $scope->matchConditions($case['conditions'], $readers)
                );
                self::assertSame($case['expected'], $matched, $case['name']);
            }
        }
    }
}
