<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

class FeatureAllocationTest extends TestCase
{
    private function flag(string $key, int $percentage = 100000): array
    {
        return [
            'key' => $key,
            'bucketBy' => 'userId',
            'traffic' => [['key' => '1', 'segments' => '*', 'percentage' => $percentage, 'allocation' => []]],
        ];
    }

    private function datafile(array $features): array
    {
        return ['schemaVersion' => '2', 'revision' => '1', 'segments' => [], 'features' => $features];
    }

    public function testLegacyRangesAreUnknownFieldsWithoutWarnings(): void
    {
        foreach ([null, [], [[50000, 100000]], [[0, 100000]], 'ignored'] as $ranges) {
            foreach ([0, 50000, 100000] as $percentage) {
                foreach ([null, false, true] as $enabled) {
                    $feature = $this->flag('test', $percentage);
                    if ($enabled !== null) {
                        $feature['traffic'][0]['enabled'] = $enabled;
                    }
                    $baseline = Featurevisor::createFeaturevisor([
                        'datafile' => $this->datafile(['test' => $feature]), 'logLevel' => 'warn',
                    ]);
                    $feature['ranges'] = $ranges;
                    $diagnostics = [];
                    $sdk = Featurevisor::createFeaturevisor([
                        'datafile' => json_encode($this->datafile(['test' => $feature]), JSON_THROW_ON_ERROR),
                        'logLevel' => 'warn',
                        'onDiagnostic' => function (array $diagnostic) use (&$diagnostics) {
                            $diagnostics[] = $diagnostic;
                        },
                    ]);
                    for ($user = 0; $user < 32; $user++) {
                        $context = ['userId' => 'user-'.$user];
                        self::assertEquals($baseline->evaluateFlag('test', $context), $sdk->evaluateFlag('test', $context));
                    }
                    self::assertSame([], $diagnostics);
                    $sdk->close();
                    $baseline->close();
                }
            }
        }
    }

    public function testJsonWithObsoleteMetadataUsesOrdinaryPercentageAndVariationBoundaries(): void
    {
        $feature = $this->flag('test', 50000);
        $feature['ranges'] = [[50001, 100000]];
        $feature['variations'] = [['value' => 'control'], ['value' => 'treatment']];
        $feature['traffic'][0]['allocation'] = [
            ['variation' => 'control', 'range' => [0, 25000]],
            ['variation' => 'treatment', 'range' => [25000, 50000]],
        ];
        $bucket = 0;
        $diagnostics = [];
        $sdk = Featurevisor::createFeaturevisor([
            'datafile' => json_encode($this->datafile(['test' => $feature]), JSON_THROW_ON_ERROR),
            'logLevel' => 'warn',
            'onDiagnostic' => function (array $event) use (&$diagnostics) {
                $diagnostics[] = $event;
            },
            'modules' => [[
                'name' => 'boundary',
                'bucketValue' => function () use (&$bucket) {
                    return $bucket;
                },
            ]],
        ]);
        try {
            foreach ([
                [0, 'control'], [25000, 'control'], [25001, 'treatment'],
                [50000, 'treatment'], [50001, null], [100000, null],
            ] as [$value, $expected]) {
                $bucket = $value;
                self::assertSame($value <= 50000, $sdk->isEnabled('test', ['userId' => 'user']));
                self::assertSame($expected, $sdk->getVariation('test', ['userId' => 'user']));
            }
            self::assertSame([], $diagnostics);
        } finally {
            $sdk->close();
        }
    }

    public function testRequiredVariationsAndPriorityExclusionUseNormalHashing(): void
    {
        $features = [];
        foreach (['cohort', 'experimentA', 'experimentB', 'priority', 'fallback'] as $key) {
            $features[$key] = $this->flag($key);
        }
        $features['cohort']['variations'] = [['value' => 'a'], ['value' => 'b'], ['value' => 'holdout']];
        $features['cohort']['traffic'][0]['allocation'] = [
            ['variation' => 'a', 'range' => [0, 40000]],
            ['variation' => 'b', 'range' => [40000, 80000]],
            ['variation' => 'holdout', 'range' => [80000, 100000]],
        ];
        $features['experimentA']['requiredFeatures'] = [['feature' => 'cohort', 'variation' => 'a']];
        $features['experimentB']['requiredFeatures'] = [['feature' => 'cohort', 'variation' => 'b']];
        $features['priority']['traffic'][0]['percentage'] = 50000;
        $features['fallback']['requiredFeatures'] = [['feature' => 'priority', 'enabled' => false]];
        $sdk = Featurevisor::createFeaturevisor(['datafile' => $this->datafile($features), 'logLevel' => 'warn']);
        $counts = ['a' => 0, 'b' => 0, 'holdout' => 0, 'priority' => 0, 'fallback' => 0];
        $cohortOverlap = $priorityOverlap = 0;
        for ($user = 0; $user < 20000; $user++) {
            $context = ['userId' => 'user-'.$user];
            $variation = $sdk->getVariation('cohort', $context);
            self::assertContains($variation, ['a', 'b', 'holdout']);
            $counts[$variation]++;
            $a = $sdk->isEnabled('experimentA', $context);
            $b = $sdk->isEnabled('experimentB', $context);
            self::assertSame($variation === 'a', $a);
            self::assertSame($variation === 'b', $b);
            $cohortOverlap += (int) ($a && $b);
            self::assertSame($variation === 'holdout', !$a && !$b);
            $priority = $sdk->isEnabled('priority', $context);
            $fallback = $sdk->isEnabled('fallback', $context);
            self::assertNotSame($priority, $fallback);
            $priorityOverlap += (int) ($priority && $fallback);
            $counts[$priority ? 'priority' : 'fallback']++;
        }
        self::assertSame(0, $cohortOverlap);
        self::assertSame(0, $priorityOverlap);
        self::assertSame(20000, $counts['a'] + $counts['b'] + $counts['holdout']);
        self::assertSame(20000, $counts['priority'] + $counts['fallback']);
        // Allow two percentage points around each intended population share.
        foreach (['a' => 8000, 'b' => 8000, 'holdout' => 4000, 'priority' => 10000, 'fallback' => 10000] as $key => $expected) {
            self::assertLessThanOrEqual(400, abs($counts[$key] - $expected));
        }
        $sdk->close();
    }
}
