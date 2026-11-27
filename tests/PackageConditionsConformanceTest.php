<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

/** Runs conformance/sdk-package-conditions.json: matchConditions with readers, as packages call it. */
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
            $api = null;
            $f->addModule(['name' => 'package', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
            $options = null;
            if (array_key_exists('input', $case)) {
                $input = $case['input'];
                // An absent key reads as nothing, which differs from null.
                $options = ['readers' => ['input' => static function (string $path) use ($input) {
                    return array_key_exists($path, $input) ? $input[$path] : Conditions::missingValue();
                }]];
            }
            // Twice, so a cached answer is the answer.
            for ($round = 0; $round < 2; $round++) {
                $matched = $options === null
                    ? $api['matchConditions']($case['conditions'], $case['context'] ?? [])
                    : $api['matchConditions']($case['conditions'], $case['context'] ?? [], $options);
                self::assertSame($case['expected'], $matched, $case['name']);
            }
        }
    }
}
