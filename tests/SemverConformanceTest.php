<?php

namespace Featurevisor\Tests;

use Featurevisor\CompareVersions;
use Featurevisor\Featurevisor;
use FeaturevisorCLI\TestChecks;
use PHPUnit\Framework\TestCase;

class SemverConformanceTest extends TestCase
{
    public function testPortableRuntimeAndChecks(): void
    {
        require_once __DIR__.'/../cli/TestChecks.php';
        $fixture = json_decode(file_get_contents(__DIR__.'/../conformance/semver.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.semver', $fixture['kind']);
        self::assertSame(1, $fixture['version']);
        self::assertCount(44, $fixture['cases']);
        $operators = ['semverEquals', 'semverNotEquals', 'semverGreaterThan', 'semverGreaterThanOrEquals', 'semverLessThan', 'semverLessThanOrEquals'];
        foreach ($fixture['cases'] as $case) {
            foreach ([false, true] as $reverse) {
                [$a, $b] = $reverse ? [$case['right'], $case['left']] : [$case['left'], $case['right']];
                $order = $case['order'] === null ? null : ($reverse ? -$case['order'] : $case['order']);
                foreach ($operators as $index => $operator) {
                    $label = $case['name'].' reverse='.(int) $reverse.' '.$operator;
                    $expected = $order !== null && [$order === 0, $order !== 0, $order > 0, $order >= 0, $order < 0, $order <= 0][$index];
                    $requirement = ['variable' => 'source', 'operator' => $operator, 'value' => $b];
                    $traffic = [['key' => 'all', 'segments' => '*', 'percentage' => 100000, 'allocation' => []]];
                    $datafile = [
                        'schemaVersion' => '2', 'revision' => 'semver',
                        'segments' => ['version' => ['conditions' => ['attribute' => 'version', 'operator' => $operator, 'value' => $b]]],
                        'features' => [
                            'condition' => ['bucketBy' => 'userId', 'traffic' => [array_merge($traffic[0], ['segments' => ['version']])]],
                            'sourceFeature' => ['bucketBy' => 'userId', 'traffic' => $traffic, 'variablesSchema' => ['source' => ['type' => 'string', 'defaultValue' => $a]]],
                        ],
                        'variables' => ['source' => ['type' => 'string', 'defaultValue' => $a], 'other' => ['type' => 'string', 'defaultValue' => $b]],
                    ];
                    foreach ([false, true] as $featureSource) {
                        $selected = array_merge($requirement, $featureSource ? ['feature' => 'sourceFeature'] : []);
                        foreach ([false, true] as $negated) {
                            $subject = 'subject'.(int) $featureSource.(int) $negated;
                            $datafile['variables'][$subject] = ['type' => 'boolean', 'defaultValue' => true, 'disabledValue' => false,
                                'conditions' => $negated ? [['not' => [$selected]]] : [$selected]];
                        }
                    }
                    $diagnostics = [];
                    $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal', 'onDiagnostic' => function ($diagnostic) use (&$diagnostics) { $diagnostics[] = $diagnostic; }]);
                    try {
                        self::assertSame($expected, $f->isEnabled('condition', ['version' => $a]), $label);
                        foreach ([false, true] as $featureSource) {
                            foreach ([false, true] as $negated) {
                                $subject = 'subject'.(int) $featureSource.(int) $negated;
                                self::assertSame($order === null ? null : $expected !== $negated, $f->getVariable($subject), $label);
                                if ($order === null) self::assertSame('error', $f->evaluateVariable($subject)['reason'], $label);
                            }
                            $selected = array_merge($requirement, $featureSource ? ['feature' => 'sourceFeature'] : []);
                            foreach ([false, true] as $compareTo) {
                                $check = $selected;
                                if ($compareTo) {
                                    unset($check['value']);
                                    $check['compareTo'] = ['variable' => 'other'];
                                }
                                foreach ([false, true] as $negated) {
                                    $checks = $negated ? [['not' => [$check]]] : [$check];
                                    $report = TestChecks::evaluateResult($f, $datafile, $checks, null, $diagnostics);
                                    self::assertSame($order !== null && $expected !== $negated, $report['passed'], $label);
                                    if ($order === null) {
                                        self::assertTrue($report['error'], $label);
                                        self::assertSame('check', $report['errors'][0]['type']);
                                        self::assertContains($report['errors'][0]['expected'], ['valid checks', 'successful comparison']);
                                    }
                                }
                            }
                        }
                    } finally {
                        $f->close();
                    }
                }
            }
        }
    }

    public function testPortableComparisons(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../conformance/semver.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.semver', $fixture['kind']);
        self::assertSame(1, $fixture['version']);
        self::assertCount(44, $fixture['cases']);
        foreach ($fixture['cases'] as $case) {
            foreach ([false, true] as $reverse) {
                [$a, $b] = $reverse ? [$case['right'], $case['left']] : [$case['left'], $case['right']];
                try {
                    $actual = CompareVersions::compare($a, $b);
                } catch (\Exception $error) {
                    self::assertNull($case['order'], $case['name'].': '.$error->getMessage());
                    continue;
                }
                self::assertNotNull($case['order'], $case['name']);
                self::assertSame($reverse ? -$case['order'] : $case['order'], $actual, $case['name']);
            }
        }
    }
}
