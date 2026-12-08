<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class EvaluationPerformanceContractTest extends TestCase
{
    /** @return array<string, mixed> */
    private function datafile(string $revision = '1', ?string $conditions = null): array
    {
        return [
            'schemaVersion' => '2',
            'revision' => $revision,
            'segments' => [
                'country' => [
                    'key' => 'country',
                    'conditions' => $conditions ?? '[{"attribute":"country","operator":"equals","value":"nl"}]',
                ],
            ],
            'features' => [
                'enabled' => [
                    'key' => 'enabled',
                    'bucketBy' => 'userId',
                    'traffic' => [[
                        'key' => 'country-rule',
                        'segments' => '["country"]',
                        'percentage' => 100000,
                    ]],
                ],
                'secondary' => [
                    'key' => 'secondary',
                    'bucketBy' => 'userId',
                    'traffic' => [['key' => 'all', 'segments' => '*', 'percentage' => 100000]],
                ],
            ],
            'variables' => [
                'message' => ['type' => 'string', 'defaultValue' => 'hello'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function expressionCache(Featurevisor $sdk): array
    {
        $property = new \ReflectionProperty($sdk, 'entityCache');
        $property->setAccessible(true);
        return $property->getValue($sdk);
    }

    /** @return array<string, mixed> */
    private function evaluationDependencies(Featurevisor $sdk): array
    {
        $property = new \ReflectionProperty($sdk, 'evaluationDependencies');
        $property->setAccessible(true);
        return $property->getValue($sdk);
    }

    public function testExpressionCacheFollowsDatafileUpdateAndCloseLifecycle(): void
    {
        $sdk = Featurevisor::createFeaturevisor(['datafile' => $this->datafile(), 'logLevel' => 'fatal']);
        self::assertTrue($sdk->isEnabled('enabled', ['country' => 'nl', 'userId' => 'one']));
        self::assertCount(1, $this->expressionCache($sdk)['features']);
        self::assertTrue($sdk->isEnabled('enabled', ['country' => 'nl', 'userId' => 'two']));
        self::assertCount(1, $this->expressionCache($sdk)['features']);

        $sdk->setDatafile('{');
        self::assertCount(1, $this->expressionCache($sdk)['features']);

        $sdk->setDatafile($this->datafile('2'), true);
        self::assertSame([], $this->expressionCache($sdk));
        self::assertTrue($sdk->isEnabled('enabled', ['country' => 'nl', 'userId' => 'three']));
        self::assertCount(1, $this->expressionCache($sdk)['features']);

        $sdk->close();
        self::assertSame([], $this->expressionCache($sdk));
    }

    public function testSegmentKeepsWhetherItReadsAttributesAloneUntilAnUpdateReplacesIt(): void
    {
        $datafile = static fn(string $revision, array $segments): array => [
            'schemaVersion' => '4',
            'revision' => $revision,
            'segments' => $segments,
            'features' => [
                'enabled' => [
                    'bucketBy' => 'userId',
                    'traffic' => [['key' => 'local', 'conditions' => 'local', 'percentage' => 100000]],
                ],
            ],
            'variables' => ['home' => ['type' => 'string', 'defaultValue' => 'nl']],
        ];
        $country = ['conditions' => [['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']]];
        $sdk = Featurevisor::createFeaturevisor(['datafile' => $datafile('1', ['local' => $country]), 'logLevel' => 'fatal']);
        $context = ['country' => 'nl', 'userId' => 'user-1'];
        self::assertTrue($sdk->isEnabled('enabled', $context));
        self::assertTrue($sdk->isEnabled('enabled', $context));
        self::assertSame(['local' => true], $this->expressionCache($sdk)['attributeOnly']);

        // A partial update that replaces the segment works its answer out again.
        $home = ['conditions' => [['attribute' => 'country', 'operator' => 'equals', 'valueFrom' => ['variable' => 'home']]]];
        self::assertTrue($sdk->setDatafile($datafile('2', ['local' => $home])));
        self::assertSame([], $this->expressionCache($sdk)['attributeOnly']);
        self::assertTrue($sdk->isEnabled('enabled', $context));
        self::assertFalse($sdk->isEnabled('enabled', ['country' => 'de', 'userId' => 'user-1']));
        self::assertSame(['local' => false], $this->expressionCache($sdk)['attributeOnly']);

        // One that leaves it alone keeps it.
        self::assertTrue($sdk->setDatafile(['schemaVersion' => '4', 'revision' => '3', 'segments' => ['other' => $country], 'features' => []]));
        self::assertSame(['local' => false], $this->expressionCache($sdk)['attributeOnly']);
        $sdk->close();
    }

    public function testStableEvaluationCallablesRemainLiveAcrossDatafileReplacement(): void
    {
        $sdk = Featurevisor::createFeaturevisor(['datafile' => $this->datafile(), 'logLevel' => 'fatal']);
        $before = $this->evaluationDependencies($sdk);
        $beforeIds = array_map('spl_object_id', $before['datafile']);

        $replacement = $this->datafile('replacement');
        $replacement['features']['enabled']['traffic'][0]['segments'] = '*';
        $sdk->setDatafile($replacement, true);

        self::assertTrue($sdk->isEnabled('enabled', ['userId' => 'after']));
        $after = $this->evaluationDependencies($sdk);
        self::assertSame($beforeIds, array_map('spl_object_id', $after['datafile']));
        self::assertSame('replacement', $sdk->getRevision());
    }

    public function testClosedInstanceWithStableCallablesIsReleased(): void
    {
        gc_collect_cycles();
        $sdk = Featurevisor::createFeaturevisor(['datafile' => $this->datafile(), 'logLevel' => 'fatal']);
        self::assertTrue($sdk->isEnabled('enabled', ['country' => 'nl', 'userId' => 'warm']));

        $replacement = $this->datafile('replacement');
        $replacement['features']['enabled']['traffic'][0]['segments'] = '*';
        $sdk->setDatafile($replacement, true);
        $sdk->addModule([
            'name' => 'dynamic',
            'beforeEvaluation' => static fn (array $options): array => $options,
        ]);
        self::assertTrue($sdk->isEnabled('enabled', ['userId' => 'after']));

        $reference = \WeakReference::create($sdk);
        $sdk->close();
        unset($sdk);
        gc_collect_cycles();

        self::assertNull($reference->get());
    }

    public function testParseFailuresReportOncePerLoadAndAllowReentrantEvaluation(): void
    {
        $sdk = Featurevisor::createFeaturevisor(['logLevel' => 'fatal']);
        $diagnostics = [];
        $reentered = [];
        $sdk->on('error', static function (array $event) use (&$diagnostics, &$reentered, $sdk): void {
            $diagnostic = $event['diagnostic'];
            $diagnostics[] = $diagnostic;
            if ($diagnostic['code'] === 'conditions_parse_error' && $reentered === []) {
                $reentered[] = $sdk->isEnabled('secondary', ['userId' => 'nested']);
            }
        });
        $sdk->setDatafile($this->datafile('accepted', '{'));
        self::assertFalse($sdk->isEnabled('enabled', ['country' => 'nl', 'userId' => 'one']));
        self::assertFalse($sdk->isEnabled('enabled', ['country' => 'nl', 'userId' => 'two']));
        self::assertSame([true], $reentered);
        $errors = array_values(array_filter($diagnostics, static fn($item) => $item['code'] === 'conditions_parse_error'));
        self::assertCount(1, $errors);
        self::assertSame(['conditions' => '{', 'entityType' => 'segment', 'entityKey' => 'country'], $errors[0]['details']);
        $sdk->close();
    }

    public function testCallbackChangesToThresholdAndSubscriptionsAreLive(): void
    {
        $instanceDiagnostics = [];
        $moduleDiagnostics = [];
        $sdk = null;
        $subscribe = null;
        $subscribed = false;

        $sdk = Featurevisor::createFeaturevisor([
            'datafile' => $this->datafile(),
            'logLevel' => 'fatal',
            'onDiagnostic' => static function (array $diagnostic) use (&$instanceDiagnostics): void {
                $instanceDiagnostics[] = $diagnostic;
            },
            'modules' => [[
                'name' => 'live',
                'setup' => static function (array $api) use (&$subscribe): void {
                    $subscribe = $api['onDiagnostic'];
                },
                'beforeEvaluation' => static function (array $options) use (&$sdk, &$subscribe, &$subscribed, &$moduleDiagnostics): array {
                    $sdk->setLogLevel('debug');
                    if (!$subscribed) {
                        $subscribe(
                            static function (array $diagnostic) use (&$moduleDiagnostics): void {
                                $moduleDiagnostics[] = $diagnostic;
                            },
                            ['logLevel' => 'debug']
                        );
                        $subscribed = true;
                    }
                    return $options;
                },
            ]],
        ]);

        $evaluation = $sdk->evaluateFlag('enabled', ['country' => 'nl', 'userId' => 'one']);
        self::assertSame('rule', $evaluation['reason']);
        self::assertSame('rule', $instanceDiagnostics[count($instanceDiagnostics) - 1]['code']);
        self::assertSame('rule', $moduleDiagnostics[count($moduleDiagnostics) - 1]['code']);
        self::assertSame($evaluation, $instanceDiagnostics[count($instanceDiagnostics) - 1]['details']['evaluation']);
        self::assertSame(
            $instanceDiagnostics[count($instanceDiagnostics) - 1],
            $moduleDiagnostics[count($moduleDiagnostics) - 1]
        );
    }

    public function testAfterCallbackThresholdChangeAppliesToGlobalDiagnostic(): void
    {
        $diagnostics = [];
        $sdk = null;
        $sdk = Featurevisor::createFeaturevisor([
            'datafile' => $this->datafile(),
            'logLevel' => 'fatal',
            'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void {
                $diagnostics[] = $diagnostic;
            },
            'modules' => [[
                'name' => 'live',
                'afterEvaluation' => static function (array $evaluation) use (&$sdk): array {
                    $sdk->setLogLevel('debug');
                    return $evaluation;
                },
            ]],
        ]);

        $evaluation = $sdk->evaluateVariable('message');
        $diagnostic = $diagnostics[count($diagnostics) - 1];
        self::assertSame('variable_default', $diagnostic['code']);
        self::assertSame($evaluation, $diagnostic['details']);
    }
}
