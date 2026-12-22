<?php

namespace Featurevisor\Tests;

use Featurevisor\Evaluation;
use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

class FeaturevisorCliTest extends TestCase
{
    public function testPreflightSeparatesMalformedComparisonsFromMissingReferences(): void
    {
        $datafile = ['schemaVersion' => '2', 'revision' => 'preflight', 'features' => [], 'segments' => [],
            'variables' => ['version' => ['type' => 'string', 'defaultValue' => '1.0.0']]];
        $valid = ['variable' => 'version', 'operator' => 'semverEquals', 'value' => '1.0.0'];
        foreach ([false, true] as $child) {
            foreach ([false, true] as $entity) {
                foreach (['', "1.0.0\n", '١.0.0', null] as $invalid) {
                    $check = $invalid === null ? array_merge($valid, ['variable' => 'missing']) : array_merge($valid, ['value' => $invalid]);
                    $checks = [$valid, ['not' => [$check]]];
                    $assertion = $child ? ['children' => [[], ['checks' => $checks]]] : ['checks' => $checks];
                    if ($child) $assertion['children'][0] = ['checks' => [$valid]];
                    $assertion['_case'] = ['assertionIndex' => 7];
                    $test = $entity ? ['variable' => 'version'] : ['scenario' => 'preflight'];
                    $coverage = [];
                    $result = \executeTestAssertion($test, $assertion, [\getBaseDatafileKey(null) => $datafile], [], [], null, $coverage);
                    self::assertTrue($result['hasError']);
                    self::assertSame([], $coverage);
                    self::assertCount(1, $result['errors']);
                    $error = $result['errors'][0];
                    self::assertSame('check', $error['type']);
                    self::assertSame($invalid === null ? 'valid references' : 'valid checks', $error['expected']);
                    self::assertSame(array_merge($entity ? ['assertions', 7] : [], $child ? ['children', 1] : [], ['checks', 1]), $error['path']);
                    self::assertStringContainsString($invalid === null ? 'missing' : 'not valid semver', $error['actual']);
                }
            }
        }
    }

    public function testOrdinaryFailuresPreserveAuthoredPathsValuesAndChildren(): void
    {
        $datafile = [
            'schemaVersion' => '2', 'revision' => 'failures', 'segments' => [],
            'features' => ['flag' => ['bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'segments' => '*', 'percentage' => 100000, 'allocation' => []]],
                'variablesSchema' => ['text' => ['type' => 'string', 'defaultValue' => 'actual']]]],
            'variables' => ['text' => ['type' => 'string', 'defaultValue' => 'actual']],
        ];
        $feature = [
            'expectedToBeEnabled' => false, 'expectedVariation' => 'missing',
            'expectedVariables' => ['text' => 'wrong'],
            'expectedEvaluations' => ['flag' => ['enabled' => false], 'variation' => ['featureKey' => 'wrong'], 'variables' => ['text' => ['variableValue' => 'wrong']]],
        ];
        $variable = ['expectedValue' => 'wrong', 'expectedEvaluation' => ['variableValue' => 'wrong']];
        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']);
        $diagnostics = [];
        try {
            $results = [
                \testFeature(array_merge($feature, ['children' => [$feature]]), 'flag', $f, 'fatal', ['assertions', 7]),
                \testVariable(array_merge($variable, ['children' => [$variable]]), 'text', $f, $datafile, $diagnostics, ['assertions', 7]),
                \testSegment(['expectedToMatch' => false], ['conditions' => '*'], ['assertions', 7]),
            ];
        } finally {
            $f->close();
        }
        $expected = [
            [['flag', ['expectedToBeEnabled'], false, true],
             ['variation', ['expectedVariation'], 'missing', null],
             ['variable', ['expectedVariables', 'text'], 'wrong', 'actual'],
             ['evaluation', ['expectedEvaluations', 'flag', 'enabled'], false, true],
             ['evaluation', ['expectedEvaluations', 'variation', 'featureKey'], 'wrong', 'flag'],
             ['evaluation', ['expectedEvaluations', 'variables', 'text', 'variableValue'], 'wrong', 'actual']],
            [['variable', ['expectedValue'], 'wrong', 'actual'],
             ['evaluation', ['expectedEvaluation', 'variableValue'], 'wrong', 'actual']],
            [['segment', ['expectedToMatch'], false, true]],
        ];
        foreach ($results as $resultIndex => $result) {
            self::assertTrue($result['hasError']);
            $rows = $expected[$resultIndex];
            $prefixes = $resultIndex === 2 ? [[]] : [[], ['children', 0]];
            self::assertCount(count($rows) * count($prefixes), $result['errors']);
            foreach ($prefixes as $child => $prefix) {
                foreach ($rows as $index => [$type, $suffix, $wanted, $actual]) {
                    $error = $result['errors'][$child * count($rows) + $index];
                    self::assertSame([$type, array_merge(['assertions', 7], $prefix, $suffix), $wanted, $actual],
                        [$error['type'], $error['path'], $error['expected'], $error['actual']]);
                    if ($prefix !== []) self::assertSame(0, $error['details']['childIndex']);
                }
            }
        }
    }

    public function testInflationRequiresAnExplicitPositiveInteger(): void
    {
        self::assertNull(\validateInflateOption(null));
        self::assertSame(1, \validateInflateOption('1'));
        self::assertSame(1, \validateInflateOption(1));
        foreach (['0', '-5', '1.5', 'invalid', '', '1foo', true, false, 0, -5, 1.5] as $value) {
            try {
                \validateInflateOption($value);
                self::fail('Invalid inflation was accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('--inflate must be a positive integer', $error->getMessage());
            }
        }
    }

    public function testRepeatedTargetOptions()
    {
        self::assertSame(
            ['web', 'mobile'],
            \parseCliOptions(['featurevisor', 'test', '--target=web', '--target=mobile', '--target=web'], 'target')
        );
    }

    public function testShowDatafileOption()
    {
        self::assertTrue(\parseCliOption(['featurevisor', 'test', '--showDatafile'], 'showDatafile'));
    }

    public static function setUpBeforeClass(): void
    {
        if (!defined('FEATUREVISOR_CLI_TEST')) {
            define('FEATUREVISOR_CLI_TEST', true);
        }

        require_once dirname(__DIR__) . '/featurevisor';
    }

    public function testTargetDatafileCacheKey()
    {
        self::assertSame('[null,"checkout"]', \getTargetDatafileKey(false, 'checkout'));
        self::assertSame('[null,"checkout"]', \getTargetDatafileKey(null, 'checkout'));
        self::assertSame('["production","checkout"]', \getTargetDatafileKey('production', 'checkout'));
        self::assertSame('[null,null]', \getBaseDatafileKey(false));
    }

    public function testEnvironmentListSupportsNoEnvironmentProjects()
    {
        self::assertSame([false], \getEnvironmentList(['environments' => false]));
        self::assertSame([false], \getEnvironmentList([]));
        self::assertSame(['staging', 'production'], \getEnvironmentList(['environments' => ['staging', 'production']]));
    }

    public function testDatafileCacheKeysPreserveEveryEnvironmentTargetPair(): void
    {
        $environments = [null, 'false', 'prod', 'prod-target-web', 'prod-target-a', "café\"\\\n東京"];
        $targets = [null, 'web', 'a-target-b', 'b', "web\"\\\n東京"];
        $cache = [];
        foreach ($environments as $environment) {
            foreach ($targets as $target) {
                $key = $target === null ? \getBaseDatafileKey($environment) : \getTargetDatafileKey($environment, $target);
                self::assertSame([$environment, $target], json_decode($key, true, 512, JSON_THROW_ON_ERROR));
                $cache[$key] = ['route' => [$environment, $target]];
            }
        }
        self::assertCount(count($environments) * count($targets), $cache);
        foreach ($environments as $environment) {
            foreach ($targets as $target) {
                self::assertSame(['route' => [$environment, $target]], \getDatafileForAssertion(['environment' => $environment, 'target' => $target], $cache));
            }
        }
        self::assertSame(['route' => [null, null]], \getDatafileForAssertion([], $cache));
        self::assertSame(['route' => [null, 'web']], \getDatafileForAssertion(['environment' => false, 'target' => 'web'], $cache));
        self::assertNull(\getDatafileForAssertion(['environment' => 'prod', 'target' => 'missing'], $cache));
    }

    public function testExecutionProtocolEnvelopeIsStrictlyValidated(): void
    {
        $valid = [
            'kind' => 'featurevisor.test-execution',
            'schemaVersion' => 1,
            'tests' => [['scenario' => 'ready', 'assertions' => []]],
        ];
        self::assertSame($valid['tests'], \decodeTestExecutionEnvelope(json_encode($valid, JSON_THROW_ON_ERROR)));

        foreach ([
            [],
            new \stdClass(),
            array_merge($valid, ['kind' => 'other']),
            array_merge($valid, ['schemaVersion' => true]),
            array_merge($valid, ['schemaVersion' => '1']),
            array_merge($valid, ['schemaVersion' => 2]),
            array_merge($valid, ['tests' => null]),
            array_merge($valid, ['tests' => [null]]),
        ] as $payload) {
            try {
                \decodeTestExecutionEnvelope(json_encode($payload, JSON_THROW_ON_ERROR));
                self::fail('Malformed execution protocol envelope was accepted');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('test execution protocol', strtolower($error->getMessage()));
            }
        }
    }

    public function testExecutionProtocolPreservesMembershipCandidateObjects(): void
    {
        foreach (['includesAny', 'notIncludesAny'] as $operator) {
            foreach ([(object) [], [(object) []], ['read', (object) []], ['read', []]] as $candidate) {
                $checks = [['variable' => 'source', 'operator' => $operator, 'value' => $candidate]];
                $envelope = ['kind' => 'featurevisor.test-execution', 'schemaVersion' => 1,
                    'tests' => [['scenario' => 'membership', 'assertions' => [['checks' => $checks]]]]];
                $tests = \decodeTestExecutionEnvelope(json_encode($envelope, JSON_THROW_ON_ERROR));
                self::assertSame(json_encode($candidate), json_encode($tests[0]['assertions'][0]['checks'][0]['value']));
                $datafile = ['schemaVersion' => '2', 'revision' => 'any', 'features' => [], 'segments' => [],
                    'variables' => ['source' => ['type' => 'array', 'defaultValue' => ['read']]]];
                $sdk = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']);
                try {
                    $diagnostics = [];
                    $report = \FeaturevisorCLI\TestChecks::evaluateResult($sdk, $datafile, $tests[0]['assertions'][0]['checks'], null, $diagnostics);
                    self::assertTrue($report['error']);
                    self::assertFalse($report['passed']);
                    self::assertSame('check', $report['errors'][0]['type']);
                } finally {
                    $sdk->close();
                }
            }
        }
    }

    public function testTargetAssertionSelectsTargetDatafile()
    {
        $datafile = \getDatafileForAssertion(
            [
                'environment' => 'production',
                'target' => 'checkout',
            ],
            [
                '["production",null]' => ['kind' => 'base'],
                '["production","checkout"]' => ['kind' => 'target'],
            ]
        );

        self::assertSame('target', $datafile['kind']);
    }

    public function testTargetAssertionDoesNotFallBackToBaseDatafile()
    {
        $datafile = \getDatafileForAssertion(
            [
                'environment' => 'production',
                'target' => 'checkout',
            ],
            [
                '["production",null]' => ['kind' => 'base'],
            ]
        );

        self::assertNull($datafile);
    }

    public function testNoEnvironmentTargetAssertionSelectsTargetDatafile()
    {
        $datafile = \getDatafileForAssertion(
            [
                'target' => 'checkout',
            ],
            [
                '[null,null]' => ['kind' => 'base'],
                '[null,"checkout"]' => ['kind' => 'target'],
            ]
        );

        self::assertSame('target', $datafile['kind']);
    }

    public function testBuiltJsonDatafilesKeepObjectIdentityThroughTheCliCache(): void
    {
        $program = static function (array $operation): array {
            return [[
                'key' => 'mutation',
                'segments' => '*',
                'operations' => [$operation],
                'onMatch' => 1,
                'onMiss' => 1,
            ]];
        };
        $raw = json_encode([
            'schemaVersion' => '2',
            'revision' => 'cli-raw-json',
            'segments' => [],
            'features' => [],
            'variables' => [
                'emptyObject' => [
                    'type' => 'object',
                    'defaultValue' => (object) [],
                    'overrideProgram' => $program([
                        'op' => 'set',
                        'path' => ['created'],
                        'value' => true,
                    ]),
                ],
                'numericObject' => [
                    'type' => 'object',
                    'defaultValue' => (object) ['0' => 'zero'],
                    'overrideProgram' => $program([
                        'op' => 'set',
                        'path' => ['0'],
                        'value' => 'changed',
                    ]),
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        self::assertSame($raw, \validateDatafileJson($raw));
        $datafile = \getDatafileForAssertion([], ['[null,null]' => $raw]);
        self::assertIsString($datafile);
        self::assertSame($raw, $datafile);
        self::assertStringContainsString('"defaultValue": {}', \formatDatafile($datafile));

        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']);
        self::assertSame(['created' => true], $f->getVariable('emptyObject'));
        self::assertSame(['0' => 'changed'], $f->getVariable('numericObject'));
        self::assertSame(Evaluation::VARIABLE_OVERRIDE_RULE, $f->evaluateVariable('emptyObject')['reason']);
        self::assertSame(
            ['0' => 'changed'],
            \normalizeCliValue($f->evaluateVariable('numericObject')['variableValue'])
        );
        $f->close();
    }

    public function testSharedCheckFixtureRunsEveryCaseWithAFreshNativeInstance(): void
    {
        $contents = file_get_contents(dirname(__DIR__).'/conformance/test-checks.json');
        $fixture = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $rawFixture = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        $datafile = json_encode($rawFixture->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        self::assertSame(3, $fixture['version']);
        self::assertCount(255, $fixture['cases']);
        self::assertIsArray($fixture['datafile']);

        $executedAny = 0;
        foreach ($fixture['cases'] as $index => $item) {
            $item['checks'] = \decodeTestExecutionValue($rawFixture->cases[$index]->checks);
            self::assertIsString($item['name'] ?? null);
            self::assertArrayHasKey('checks', $item);
            self::assertIsBool($item['passed'] ?? null);
            $diagnostics = [];
            $f = Featurevisor::createFeaturevisor([
                'datafile' => $datafile,
                'logLevel' => 'fatal',
                'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void {
                    $diagnostics[] = $diagnostic;
                },
            ]);
            try {
                $result = \FeaturevisorCLI\TestChecks::evaluateResult(
                    $f,
                    $datafile,
                    $item['checks'],
                    $item['owner'] ?? null,
                    $diagnostics
                );
            } finally {
                $f->close();
            }
            $preflightError = in_array($item['name'], [
                'or skips unreached missing feature',
                'and skips unreached missing feature',
                'short circuit skips unresolved ref',
                'AND short circuit',
            ], true);
            self::assertSame($preflightError ? false : $item['passed'], $result['passed'], $item['name'].': '.implode('; ', $result['failures']));
            self::assertSame($preflightError ? true : ($item['error'] ?? false), $result['error'], $item['name'].': '.implode('; ', $result['failures']));
            if (preg_match('/includesAny|notIncludesAny/', json_encode($item['checks']))) $executedAny++;
        }
        self::assertSame(36, $executedAny);
    }

    public function testQuietCheckCollectionRejectsMalformedJsonGetter(): void
    {
        $datafile = [
            'schemaVersion' => '2', 'revision' => 'bad-json', 'segments' => [], 'features' => [],
            'variables' => ['broken' => ['type' => 'json', 'defaultValue' => '[']],
        ];
        $diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => $datafile,
            'logLevel' => 'error',
            'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void {
                $diagnostics[] = $diagnostic;
            },
        ]);
        try {
            $result = \FeaturevisorCLI\TestChecks::evaluateResult(
                $f,
                $datafile,
                [['variable' => 'broken', 'operator' => 'isNull']],
                null,
                $diagnostics
            );
        } finally {
            $f->close();
        }
        self::assertFalse($result['passed']);
        self::assertTrue($result['error']);
        self::assertStringContainsString('variable getter reported', $result['failures'][0]);
    }

    public function testFeatureCheckGetterErrorsAndDiagnosticsAreErrors(): void
    {
        $datafile = ['features' => ['experiment' => []]];
        $throwing = new class {
            public array $calls = [];

            public function isEnabled(string $feature, array $context): bool
            {
                $this->calls[] = "enabled:$feature";
                return false;
            }

            public function getVariation(string $feature, array $context): string
            {
                $this->calls[] = "variation:$feature";
                throw new \RuntimeException('variation exploded');
            }
        };
        $diagnostics = [];
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $throwing,
            $datafile,
            [['feature' => 'experiment', 'enabled' => true, 'variation' => 'treatment']],
            null,
            $diagnostics
        );
        self::assertTrue($result['error']);
        self::assertSame(['enabled:experiment', 'variation:experiment'], $throwing->calls);
        self::assertStringContainsString('variation getter failed', $result['failures'][0]);
        self::assertStringContainsString('feature "experiment"', $result['failures'][0]);

        $diagnostics = [];
        $diagnosticEvaluator = new class($diagnostics) {
            private \Closure $report;

            public function __construct(array &$diagnostics)
            {
                $this->report = static function (array $diagnostic) use (&$diagnostics): void {
                    $diagnostics[] = $diagnostic;
                };
            }

            public function isEnabled(string $feature, array $context): bool
            {
                ($this->report)([
                    'level' => 'error',
                    'code' => 'evaluation_error',
                    'message' => 'flag failed',
                ]);
                return false;
            }
        };
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $diagnosticEvaluator,
            $datafile,
            [['feature' => 'experiment', 'enabled' => false]],
            null,
            $diagnostics
        );
        self::assertTrue($result['error']);
        self::assertStringContainsString('enabled getter reported evaluation_error', $result['failures'][0]);
        self::assertStringContainsString('feature "experiment"', $result['failures'][0]);

        $mismatching = new class {
            public function isEnabled(string $feature, array $context): bool
            {
                return false;
            }

            public function getVariation(string $feature, array $context): string
            {
                return 'treatment';
            }
        };
        $diagnostics = [];
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $mismatching,
            $datafile,
            [['feature' => 'experiment', 'enabled' => true, 'variation' => 'control']],
            null,
            $diagnostics
        );
        self::assertFalse($result['passed']);
        self::assertFalse($result['error']);
        self::assertStringContainsString('feature "experiment"', $result['failures'][0]);
        self::assertStringContainsString('expected enabled=true, actual enabled=false', $result['failures'][0]);
        self::assertStringContainsString('expected variation="control", actual variation="treatment"', $result['failures'][0]);
    }

    public function testCheckSyntaxIsFullyValidatedBeforeGettersRun(): void
    {
        $evaluator = new class {
            public int $calls = 0;

            public function isEnabled(string $feature, array $context): bool
            {
                $this->calls++;
                return true;
            }
        };
        $diagnostics = [];
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $evaluator,
            ['features' => ['checkout' => []]],
            [
                ['feature' => 'checkout', 'enabled' => true],
                ['feature' => 'checkout', 'enabled' => 'true'],
            ],
            null,
            $diagnostics
        );
        self::assertTrue($result['error']);
        self::assertSame(0, $evaluator->calls);
    }

    public function testReferencePreflightVisitsSkippedBranchesAndChildrenBeforeGettersRun(): void
    {
        $evaluator = new class {
            public int $calls = 0;

            public function isEnabled(string $feature, array $context): bool
            {
                $this->calls++;
                return true;
            }

            public function getVariable(...$args)
            {
                $this->calls++;
                return 'ready';
            }
        };
        $datafile = [
            'features' => [
                'checkout' => ['variablesSchema' => ['plan' => ['type' => 'string', 'defaultValue' => 'free']]],
            ],
            'variables' => [
                'message' => ['type' => 'string', 'defaultValue' => 'ready'],
                'count' => ['type' => 'integer', 'defaultValue' => 1],
            ],
        ];
        $segments = ['adult' => ['conditions' => '*']];
        $invalidChecks = [
            [['or' => [['feature' => 'checkout', 'enabled' => true], ['feature' => 'missing', 'enabled' => true]]]],
            [['and' => [['feature' => 'checkout', 'enabled' => false], ['variable' => 'missing', 'operator' => 'exists']]]],
            [['not' => [['feature' => 'missing', 'enabled' => true]]]],
            [['variable' => 'message', 'operator' => 'equals', 'compareTo' => ['variable' => 'missing']]],
            [['segment' => 'missing', 'matches' => false]],
            [['or' => [['feature' => 'checkout', 'enabled' => true], 'invalid-child']]],
        ];
        foreach ($invalidChecks as $checks) {
            $diagnostics = [];
            $result = \FeaturevisorCLI\TestChecks::evaluateResult(
                $evaluator, $datafile, $checks, null, $diagnostics, 'checks', null, $segments
            );
            self::assertTrue($result['error'], json_encode($result));
            self::assertSame(0, $evaluator->calls);
        }

        \FeaturevisorCLI\TestChecks::preflight(
            $datafile,
            [['segment' => 'adult', 'matches' => true]],
            null,
            $segments
        );
        self::assertSame(0, $evaluator->calls);

        foreach ([
            [
                ['feature' => 'checkout'],
                ['expectedVariables' => ['missing' => 'value']],
            ],
            [
                ['scenario' => 'child'],
                ['checks' => [['feature' => 'checkout', 'enabled' => true]], 'children' => [[
                    'checks' => [['feature' => 'missing', 'enabled' => true]],
                ]]],
            ],
        ] as [$test, $assertion]) {
            try {
                \preflightTestAssertion($test, $assertion, $datafile, $segments);
                self::fail('Invalid assertion preflight was accepted');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('absent from', $error->getMessage());
            }
            self::assertSame(0, $evaluator->calls);
        }
    }

    public function testExcludedOwnerExpectationsAllowMissingButChildChecksPreflight(): void
    {
        $datafile = [
            'schemaVersion' => '2', 'revision' => 'target', 'segments' => [], 'features' => [], 'variables' => [],
        ];
        $datafiles = ['["production","filtered"]' => $datafile];
        $routing = ['environment' => 'production', 'target' => 'filtered'];
        $options = ['showDatafile' => false, 'coverage' => true, 'quiet' => true, 'verbose' => false];
        $selections = [];
        foreach ([
            ['feature', ['expectedToBeEnabled' => false]],
            ['variable', ['expectedEvaluation' => ['reason' => 'variable_not_found']]],
        ] as [$type, $expectation]) {
            $result = \executeTestAssertion(
                [$type => 'excluded'],
                array_merge($routing, $expectation, ['children' => [$expectation]]),
                $datafiles, [], $options, null, $selections
            );
            self::assertFalse($result['hasError'], json_encode($result['errors']));
        }

        $selections = [];
        $result = \executeTestAssertion(
            ['variable' => 'excluded'],
            array_merge($routing, [
                'expectedValue' => null,
                'children' => [['checks' => [['operator' => 'isNull']]]],
            ]),
            $datafiles, [], $options, null, $selections
        );
        self::assertTrue($result['hasError']);
        self::assertStringContainsString('global variable "excluded"', $result['errors'][0]['message']);
        self::assertSame([], $selections);
    }

    public function testSegmentChecksUseAuthoredDefinitionsAndEffectiveContext(): void
    {
        $datafile = ['schemaVersion' => '2', 'revision' => 'target', 'segments' => [], 'features' => [], 'variables' => []];
        $segments = [
            'adult' => ['conditions' => [['attribute' => 'age', 'operator' => 'greaterThanOrEquals', 'value' => 18]]],
            'netherlands' => ['conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']],
            'not-netherlands' => ['conditions' => ['not' => [['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']]]],
            'everyone' => ['conditions' => '*'],
        ];
        $datafile = \FeaturevisorCLI\Segments::prepare($datafile, $segments);
        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'context' => ['country' => 'nl', 'age' => 20], 'logLevel' => 'fatal']);
        $diagnostics = [];
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $f,
            $datafile,
            [['and' => [
                ['segment' => 'adult', 'matches' => true],
                ['or' => [
                    ['segment' => 'netherlands', 'matches' => true],
                    ['segment' => 'everyone', 'matches' => false],
                ]],
                ['not' => [['segment' => 'not-netherlands', 'matches' => true]]],
            ]]],
            'unused',
            $diagnostics,
            'checks',
            null,
            $segments,
            ['country' => 'nl', 'age' => 20]
        );
        self::assertTrue($result['passed'], implode('; ', $result['failures']));

        $child = \FeaturevisorCLI\TestChecks::evaluateResult(
            $f->spawn(['age' => 17]),
            $datafile,
            [['segment' => 'adult', 'matches' => false]],
            null,
            $diagnostics,
            'checks',
            null,
            $segments,
            array_merge(['country' => 'nl', 'age' => 20], ['age' => 17])
        );
        self::assertTrue($child['passed'], implode('; ', $child['failures']));
    }

    public function testSegmentChecksRejectInvalidShapesAndMissingDefinitions(): void
    {
        $datafile = ['segments' => [], 'features' => [], 'variables' => []];
        $segments = ['everyone' => ['conditions' => '*']];
        foreach ([
            ['matches' => true],
            ['segment' => '', 'matches' => true],
            ['segment' => 'everyone'],
            ['segment' => 'everyone', 'matches' => 'true'],
            ['segment' => 'everyone', 'matches' => true, 'feature' => 'checkout'],
        ] as $leaf) {
            $diagnostics = [];
            $result = \FeaturevisorCLI\TestChecks::evaluateResult(
                new \stdClass(), $datafile, [$leaf], null, $diagnostics, 'checks', null, $segments, []
            );
            self::assertTrue($result['error']);
            self::assertStringContainsString('segment', $result['failures'][0]);
        }

        $diagnostics = [];
        $skipped = \FeaturevisorCLI\TestChecks::evaluateResult(
            new \stdClass(),
            $datafile,
            [['or' => [
                ['segment' => 'everyone', 'matches' => true],
                ['segment' => 'everyone', 'matches' => 'yes'],
            ]]],
            null,
            $diagnostics,
            'checks',
            null,
            $segments,
            []
        );
        self::assertTrue($skipped['error']);

        $diagnostics = [];
        $missing = \FeaturevisorCLI\TestChecks::evaluateResult(
            new \stdClass(), $datafile, [['segment' => 'missing', 'matches' => false]],
            null, $diagnostics, 'checks', null, $segments, []
        );
        self::assertTrue($missing['error']);
        self::assertStringContainsString('segment "missing"', $missing['failures'][0]);
    }

    public function testSegmentCheckFailureHasTypedLeafEvidence(): void
    {
        $segments = ['adult' => ['conditions' => ['attribute' => 'age', 'operator' => 'greaterThanOrEquals', 'value' => 18]]];
        $datafile = \FeaturevisorCLI\Segments::prepare(['schemaVersion' => '4', 'revision' => 'check', 'segments' => [], 'features' => [], 'variables' => []], $segments);
        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'context' => ['age' => 20], 'logLevel' => 'fatal']);
        $diagnostics = [];
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $f,
            $datafile,
            [['key' => 'adult-check', 'segment' => 'adult', 'matches' => false]],
            null,
            $diagnostics,
            'checks',
            null,
            ['adult' => ['conditions' => ['attribute' => 'age', 'operator' => 'greaterThanOrEquals', 'value' => 18]]],
            ['age' => 20]
        );
        self::assertFalse($result['passed']);
        self::assertStringContainsString('segment "adult"', $result['failures'][0]);
        self::assertSame([
            'path' => ['checks', 0],
            'reference' => ['segment' => 'adult'],
            'property' => 'matches',
            'operator' => 'equals',
            'expected' => false,
            'actual' => true,
            'key' => 'adult-check',
        ], $result['errors'][0]['details']['evaluated'][0]);
    }

    public function testScenarioChildrenAndGlobalVariableChecksReceiveSegmentContext(): void
    {
        $datafile = [
            'schemaVersion' => '2', 'revision' => 'runner', 'segments' => [], 'features' => [],
            'variables' => ['message' => ['type' => 'string', 'defaultValue' => 'ready']],
        ];
        $segments = [
            'netherlands' => ['conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']],
            'young-dutch' => ['conditions' => [
                ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'],
                ['attribute' => 'age', 'operator' => 'lessThan', 'value' => 18],
            ]],
        ];
        $datafile = \FeaturevisorCLI\Segments::prepare($datafile, $segments);
        $diagnostics = [];
        $scenario = [
            'context' => ['country' => 'nl', 'age' => 30],
            'checks' => [['segment' => 'netherlands', 'matches' => true]],
            'children' => [[
                'context' => ['age' => 17],
                'checks' => [['segment' => 'young-dutch', 'matches' => true]],
            ]],
        ];
        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'context' => $scenario['context'], 'logLevel' => 'fatal']);
        try {
            $result = \testScenario($scenario, $f, $datafile, $diagnostics, $segments);
        } finally {
            $f->close();
        }
        self::assertFalse($result['hasError'], json_encode($result['errors']));

        $variableAssertion = [
            'context' => ['country' => 'nl'],
            'checks' => [['segment' => 'netherlands', 'matches' => true]],
        ];
        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'context' => $variableAssertion['context'], 'logLevel' => 'fatal']);
        try {
            $result = \testVariable($variableAssertion, 'message', $f, $datafile, $diagnostics, ['assertions', 0], $segments);
        } finally {
            $f->close();
        }
        self::assertFalse($result['hasError'], json_encode($result['errors']));
    }

    public function testNamedCheckMetadataPathsAndOperandEvidence(): void
    {
        $evaluator = new class {
            public function getVariable(string $variable, array $context): string
            {
                return 'actual';
            }
        };
        $datafile = ['variables' => ['message' => ['type' => 'string', 'defaultValue' => 'actual']]];
        $diagnostics = [];
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $evaluator,
            $datafile,
            [[
                'key' => 'message-ready', 'description' => 'Message is ready',
                'variable' => 'message', 'operator' => 'equals', 'value' => 'expected',
            ]],
            null,
            $diagnostics,
            'checks'
        );
        self::assertFalse($result['passed']);
        self::assertSame('check', $result['errors'][0]['type']);
        self::assertSame(['checks', 0], $result['errors'][0]['path']);
        self::assertTrue($result['errors'][0]['expected']);
        self::assertFalse($result['errors'][0]['actual']);
        self::assertSame('message-ready', $result['errors'][0]['details']['checkKey']);
        self::assertSame('actual', $result['errors'][0]['details']['evaluated'][0]['actual']);
        self::assertSame('expected', $result['errors'][0]['details']['evaluated'][0]['expected']);
        self::assertSame(['checks', 0], $result['errors'][0]['details']['evaluated'][0]['path']);
        self::assertStringContainsString('key="message-ready"', $result['errors'][0]['message']);
        self::assertStringContainsString('description="Message is ready"', $result['errors'][0]['message']);
        self::assertStringContainsString('left="actual"', $result['errors'][0]['message']);
        self::assertStringContainsString('right="expected"', $result['errors'][0]['message']);

        $duplicate = \FeaturevisorCLI\TestChecks::evaluateResult(
            $evaluator,
            $datafile,
            [
                ['key' => 'same', 'variable' => 'message', 'operator' => 'exists'],
                ['key' => 'same', 'variable' => 'message', 'operator' => 'exists'],
            ],
            null,
            $diagnostics
        );
        self::assertTrue($duplicate['error']);
        self::assertStringContainsString('duplicate sibling key "same"', $duplicate['failures'][0]);
    }

    public function testCheckEvidenceDistinguishesMissingPathsFromNullAndLiteralStrings(): void
    {
        $evaluator = new class {
            public function getVariable(string $variable, array $context): array
            {
                return ['nullable' => null, 'text' => '<missing>'];
            }
        };
        $datafile = ['variables' => ['settings' => ['type' => 'object', 'defaultValue' => ['nullable' => null, 'text' => '<missing>']]]];
        $diagnostics = [];
        $result = \FeaturevisorCLI\TestChecks::evaluateResult(
            $evaluator,
            $datafile,
            [
                ['variable' => 'settings', 'path' => 'nullable', 'operator' => 'isNull'],
                ['key' => 'missing-value', 'variable' => 'settings', 'path' => 'absent', 'operator' => 'isNull'],
            ],
            null,
            $diagnostics
        );
        self::assertFalse($result['passed']);
        self::assertCount(1, $result['errors']);
        $missing = $result['errors'][0]['details']['evaluated'][0];
        self::assertTrue($missing['actualMissing']);
        self::assertTrue($missing['expectedMissing']);
        self::assertSame(['$type' => 'missing'], $missing['actual']);

        $literal = \FeaturevisorCLI\TestChecks::evaluateResult(
            $evaluator,
            $datafile,
            [['variable' => 'settings', 'path' => 'text', 'operator' => 'equals', 'value' => 'different']],
            null,
            $diagnostics
        );
        $literalEvidence = $literal['errors'][0]['details']['evaluated'][0];
        self::assertSame('<missing>', $literalEvidence['actual']);
        self::assertArrayNotHasKey('actualMissing', $literalEvidence);
    }

    public function testCoverageSelectionsExpandPathsAndKeepKeyFallbackAsAPath(): void
    {
        $selections = [];
        \recordCoverageSelection(
            ['variableKey' => 'policy', 'variableOverridePaths' => [['first'], ['second', 'nested']]],
            ['environment' => 'production', 'target' => 'web'],
            'staging',
            $selections
        );
        \recordCoverageSelection(
            ['featureKey' => 'checkout', 'variableKey' => 'message', 'variableOverrideKey' => 'country'],
            [],
            null,
            $selections
        );
        self::assertSame(['first'], $selections[0]['overridePath']);
        self::assertSame(['second', 'nested'], $selections[1]['overridePath']);
        self::assertSame(['country'], $selections[2]['overridePath']);
        self::assertSame('production', $selections[0]['environment']);
        self::assertSame('web', $selections[0]['target']);
    }

    public function testReportSummarySeparatesEntityAndScenarioCounts(): void
    {
        $report = \emptyTestReport();
        $report['results'] = [
            ['type' => 'feature', 'passed' => true, 'cases' => [['passed' => true], ['passed' => true]]],
            ['type' => 'scenario', 'passed' => false, 'cases' => [['passed' => true], ['passed' => false]]],
        ];
        \finalizeTestReport($report);
        self::assertSame(['passed' => 1, 'failed' => 1], $report['summary']['specs']);
        self::assertSame(['passed' => 3, 'failed' => 1], $report['summary']['assertions']);
        self::assertSame(['passed' => 1, 'failed' => 0], $report['summary']['entitySpecs']);
        self::assertSame(['passed' => 2, 'failed' => 0], $report['summary']['entityAssertions']);
        self::assertSame(['passed' => 0, 'failed' => 1], $report['summary']['scenarioSpecs']);
        self::assertSame(['passed' => 1, 'failed' => 1], $report['summary']['scenarioCases']);
        self::assertFalse($report['passed']);
    }

    public function testCaseReportRetainsExactQuotedIdAndExplicitProjectDirectory(): void
    {
        global $cliOptions;
        $previous = $cliOptions;
        $cliOptions['projectDirectoryPath'] = '/tmp/project with spaces';
        try {
            $case = \testCaseReport(
                [
                    'description' => 'quoted',
                    '_case' => ['id' => '[null,"feature","it\'s a \\"quoted\\" case",0,null]', 'matrixValues' => []],
                ],
                ['hasError' => false, 'errors' => []],
                null,
                []
            );
        } finally {
            $cliOptions = $previous;
        }
        self::assertSame('[null,"feature","it\'s a \\"quoted\\" case",0,null]', $case['id']);
        self::assertSame(
            escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/featurevisor'),
            $case['rerun']['command']
        );
        self::assertContains('--case='.$case['id'], $case['rerun']['args']);
        self::assertContains('--projectDirectoryPath=/tmp/project with spaces', $case['rerun']['args']);
    }

    public function testNativeExecutableRunsScenarioChildrenFilteringAndFailureExit(): void
    {
        $directory = sys_get_temp_dir().'/featurevisor-php-cli-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $npx = $directory.'/npx';
        $log = $directory.'/calls.log';
        $datafile = [
            'schemaVersion' => '2', 'revision' => 'runner', 'segments' => [], 'features' => [],
            'variables' => [
                'message' => [
                    'type' => 'string', 'defaultValue' => 'parent',
                    'overrides' => [[
                        'key' => 'child', 'segments' => '*',
                        'conditions' => ['attribute' => 'mode', 'operator' => 'equals', 'value' => 'child'],
                        'value' => 'child',
                    ]],
                ],
            ],
        ];
        $passing = [[
            'key' => 'scenarios/context.spec', 'scenario' => 'context',
            'assertions' => [[
                'description' => 'matrix expanded scenario',
                'checks' => [['variable' => 'message', 'operator' => 'equals', 'value' => 'parent']],
                'children' => [[
                    'context' => ['mode' => 'child'],
                    'checks' => [['variable' => 'message', 'operator' => 'equals', 'value' => 'child']],
                ]],
            ]],
        ]];
        $failing = [[
            'key' => 'scenarios/failure.spec', 'scenario' => 'failure',
            'assertions' => [[
                'description' => 'failing scenario',
                'checks' => [['variable' => 'message', 'operator' => 'equals', 'value' => 'wrong']],
            ]],
        ]];
        $malformed = [
            ['key' => 'scenarios/empty.spec', 'scenario' => 'empty', 'assertions' => []],
            [
                'key' => 'scenarios/hybrid.spec', 'scenario' => 'hybrid', 'variable' => 'message',
                'assertions' => [[
                    'description' => 'hybrid',
                    'checks' => [['variable' => 'message', 'operator' => 'exists']],
                ]],
            ],
        ];
        $script = '#!'.PHP_BINARY."\n".<<<'PHP'
<?php
file_put_contents(getenv('FAKE_NPX_LOG'), implode(' ', array_slice($argv, 1))."\n", FILE_APPEND);
$args = array_slice($argv, 2);
if ($args === ['config', '--json']) $value = ['environments' => false];
elseif (array_slice($args, 0, 2) === ['list', '--targets'] || array_slice($args, 0, 2) === ['list', '--segments']) $value = [];
elseif (array_slice($args, 0, 2) === ['list', '--tests']) {
    if (getenv('FAKE_MODE') === 'old-cli' && in_array('--with-schemas', $args, true)) {
        fwrite(STDERR, '{"error":{"code":"invalid_cli_arguments","message":"Unknown arguments: with-schemas, withSchemas","details":{}}}');
        exit(1);
    }
    if (getenv('FAKE_MODE') === 'protocol') $value = [];
    else {
        $fixture = getenv('FAKE_MODE') === 'pass' ? 'FAKE_PASSING' : (getenv('FAKE_MODE') === 'malformed' ? 'FAKE_MALFORMED' : 'FAKE_FAILING');
        $value = [
            'kind' => 'featurevisor.test-execution',
            'schemaVersion' => 1,
            'tests' => json_decode(getenv($fixture), true),
        ];
    }
}
elseif (($args[0] ?? null) === 'build') {
    if (getenv('FAKE_MODE') === 'delegate-error') {
        fwrite(STDERR, "Syntax error at build staging\n");
        exit(17);
    }
    fwrite(STDERR, "Mutation order warning\n");
    $value = json_decode(getenv('FAKE_DATAFILE'), true);
}
else { fwrite(STDERR, 'unexpected arguments: '.json_encode($args)); exit(2); }
echo json_encode($value), "\n";
PHP;
        file_put_contents($npx, $script);
        chmod($npx, 0755);
        $environment = getenv();
        $environment['PATH'] = $directory.PATH_SEPARATOR.$environment['PATH'];
        $environment['FAKE_NPX_LOG'] = $log;
        $environment['FAKE_DATAFILE'] = json_encode($datafile, JSON_THROW_ON_ERROR);
        $environment['FAKE_PASSING'] = json_encode($passing, JSON_THROW_ON_ERROR);
        $environment['FAKE_FAILING'] = json_encode($failing, JSON_THROW_ON_ERROR);
        $environment['FAKE_MALFORMED'] = json_encode($malformed, JSON_THROW_ON_ERROR);

        try {
            $environment['FAKE_MODE'] = 'pass';
            [$status, $output] = $this->runCliProcess($environment, $directory);
            self::assertSame(0, $status, $output);
            self::assertStringContainsString('Total cases: 1 passed, 0 failed', $output);
            self::assertStringContainsString('Mutation order warning', $output);
            self::assertStringContainsString('--entityType=scenario', file_get_contents($log));
            self::assertStringContainsString('--set=staging', file_get_contents($log));

            // A CLI from before schema specs rejects the option, so the runner asks again without it.
            file_put_contents($log, '');
            $environment['FAKE_MODE'] = 'old-cli';
            [$status, $output] = $this->runCliProcess($environment, $directory);
            self::assertSame(1, $status, $output);
            $listings = array_values(array_filter(explode("\n", (string) file_get_contents($log)), static fn(string $line): bool => str_contains($line, 'list --tests')));
            self::assertCount(2, $listings);
            self::assertStringContainsString('--with-schemas', $listings[0]);
            self::assertStringNotContainsString('--with-schemas', $listings[1]);

            $environment['FAKE_MODE'] = 'fail';
            [$status, $output] = $this->runCliProcess($environment, $directory);
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('check 1', $output);
            self::assertStringContainsString('left="parent"', $output);

            $environment['FAKE_MODE'] = 'delegate-error';
            [$status, $output] = $this->runCliProcess($environment, $directory);
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('exit code 17', $output);
            self::assertStringContainsString('Syntax error at build staging', $output);

            $environment['FAKE_MODE'] = 'malformed';
            [$status, $output] = $this->runCliProcess($environment, $directory);
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('scenario spec requires assertions', $output);
            self::assertStringContainsString('requires exactly one of feature, variable, segment, scenario or schema', $output);

            file_put_contents($log, '');
            $environment['FAKE_MODE'] = 'protocol';
            [$status, $output] = $this->runCliProcess($environment, $directory);
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('test execution protocol', strtolower($output));
            $calls = file_get_contents($log);
            self::assertStringContainsString('list --tests --execution-protocol --json', $calls);
            self::assertStringNotContainsString('featurevisor build', $calls);
        } finally {
            if (file_exists($log)) unlink($log);
            unlink($npx);
            rmdir($directory);
        }
    }

    public function testNativeExecutableRunsSchemaSpecsWithStickyValuesAndExpectedConstraints(): void
    {
        $directory = sys_get_temp_dir().'/featurevisor-php-cli-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $npx = $directory.'/npx';
        $datafile = [
            'schemaVersion' => '4', 'revision' => 'schemas', 'segments' => new \stdClass(), 'features' => new \stdClass(),
            'variables' => ['limit' => ['type' => 'integer', 'defaultValue' => 10]],
            'schemas' => ['order' => [
                'hash' => 'order-1', 'type' => 'object',
                'properties' => ['quantity' => ['type' => 'integer', 'minimum' => ['variable' => 'limit']], 'note' => ['type' => 'string']],
                'required' => ['quantity'],
            ]],
        ];
        $assertion = static fn(array $more): array => array_merge(['description' => 'quantity', 'value' => ['quantity' => 7], 'stickyVariables' => ['limit' => 5]], $more);
        $passing = [[
            'key' => 'schemas/order.spec', 'schema' => 'order',
            'assertions' => [
                $assertion(['expectedToBeValid' => true, 'expectedConstraints' => [['path' => ['quantity'], 'required' => true, 'min' => 5, 'step' => 1], ['path' => ['note'], 'required' => false]]]),
                $assertion(['value' => ['quantity' => 3], 'expectedIssues' => [['path' => ['quantity'], 'code' => 'minimum', 'params' => ['minimum' => 5, 'value' => 3]]]]),
            ],
        ]];
        $failing = [[
            'key' => 'schemas/order.spec', 'schema' => 'order',
            'assertions' => [$assertion(['expectedConstraints' => [['path' => ['quantity'], 'min' => 10, 'minLength' => 2]]])],
        ]];
        $script = '#!'.PHP_BINARY."\n".<<<'PHP'
<?php
$args = array_slice($argv, 2);
if ($args === ['config', '--json']) $value = ['environments' => false];
elseif (array_slice($args, 0, 2) === ['list', '--targets'] || array_slice($args, 0, 2) === ['list', '--segments']) $value = [];
elseif (array_slice($args, 0, 2) === ['list', '--tests']) {
    $value = ['kind' => 'featurevisor.test-execution', 'schemaVersion' => 1, 'tests' => json_decode(getenv(getenv('FAKE_MODE') === 'pass' ? 'FAKE_PASSING' : 'FAKE_FAILING'), true)];
}
elseif (($args[0] ?? null) === 'build') $value = json_decode(getenv('FAKE_DATAFILE'), true);
else { fwrite(STDERR, 'unexpected arguments: '.json_encode($args)); exit(2); }
echo json_encode($value), "\n";
PHP;
        file_put_contents($npx, $script);
        chmod($npx, 0755);
        $environment = getenv();
        $environment['PATH'] = $directory.PATH_SEPARATOR.$environment['PATH'];
        $environment['FAKE_DATAFILE'] = json_encode($datafile, JSON_THROW_ON_ERROR);
        $environment['FAKE_PASSING'] = json_encode($passing, JSON_THROW_ON_ERROR);
        $environment['FAKE_FAILING'] = json_encode($failing, JSON_THROW_ON_ERROR);
        try {
            $environment['FAKE_MODE'] = 'pass';
            [$status, $output] = $this->runCliProcess($environment, $directory, 'schema');
            self::assertSame(0, $status, $output);
            self::assertStringContainsString('Total cases: 2 passed, 0 failed', $output);

            $environment['FAKE_MODE'] = 'fail';
            [$status, $output] = $this->runCliProcess($environment, $directory, 'schema');
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('The constraints differ from expectedConstraints:', $output);
            self::assertStringContainsString('["quantity"] min: expected 10, found 5', $output);
            self::assertStringContainsString('["quantity"] minLength: expected 2, found undefined', $output);
        } finally {
            unlink($npx);
            rmdir($directory);
        }
    }

    public function testSchemaSpecsFailAPathThatNamesNoFieldAndWalkTheRowsOfAList(): void
    {
        $text = ['type' => 'string'];
        $datafile = [
            'schemaVersion' => '4', 'revision' => 'schemas', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => [
                'order' => ['hash' => 'order-1', 'type' => 'object', 'properties' => [
                    'name' => $text,
                    'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['note' => $text]]],
                    'labels' => ['type' => 'object', 'additionalProperties' => $text],
                    'extras' => ['type' => 'object', 'additionalProperties' => true],
                    'payment' => ['type' => 'object', 'oneOf' => [
                        ['type' => 'object', 'properties' => ['method' => ['const' => 'card'], 'cardToken' => $text]],
                        ['type' => 'object', 'properties' => ['method' => ['const' => 'bank'], 'iban' => $text]],
                    ]],
                ]],
                'booking' => ['hash' => 'booking-1', 'type' => 'object', 'properties' => [
                    'code' => ['type' => 'string', 'excluded' => true],
                    'guests' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['kind' => $text, 'age' => ['type' => 'integer', 'excluded' => true]]]],
                ]],
                'guests' => ['hash' => 'guests-1', 'type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['kind' => $text, 'age' => ['type' => 'integer', 'excluded' => true]],
                    'mutations' => [['key' => 'child', 'conditions' => [['input' => 'kind', 'operator' => 'equals', 'value' => 'child']], 'operations' => [['op' => 'set', 'path' => ['properties', 'age', 'excluded'], 'value' => false]]]],
                ]],
            ],
        ];
        $order = ['name' => 'Ada', 'extras' => ['colour' => 'red'], 'payment' => ['method' => 'card']];
        $constraints = static fn(array $paths): array => [
            'environment' => false, 'value' => $order,
            'expectedConstraints' => array_map(static fn(array $path): array => ['path' => $path, 'required' => false], $paths),
        ];
        $named = [[], ['name'], ['items', 7, 'note'], ['labels', 'any'], ['extras', 'colour'], ['payment', 'cardToken'], ['payment', 'iban']];
        $unnamed = [['nmae'], ['items', 7, 'nte'], ['name', 0], ['name', 'first'], ['items', 'note'], ['extras', 'size'], ['payment', 'nope']];
        $guests = static fn($value, array $excluded): array => ['value' => $value, 'expectedExcluded' => $excluded];
        $tests = [
            ['key' => 'schemas/named.spec', 'schema' => 'order', 'assertions' => [$constraints($named)]],
            ['key' => 'schemas/unnamed.spec', 'schema' => 'order', 'assertions' => [$constraints($unnamed)]],
            ['key' => 'schemas/guests.spec', 'schema' => 'guests', 'assertions' => [
                $guests([['kind' => 'child', 'age' => 7], ['kind' => 'adult']], [[1, 'age']]),
                $guests([['kind' => 'adult']], []),
            ]],
            // An object holding a list, whose rows are walked too.
            ['key' => 'schemas/booking.spec', 'schema' => 'booking', 'assertions' => [
                $guests(['guests' => [['kind' => 'adult']]], [['code'], ['guests', 0, 'age']]),
            ]],
        ];
        $directory = sys_get_temp_dir().'/featurevisor-php-cli-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $npx = $directory.'/npx';
        file_put_contents($npx, '#!'.PHP_BINARY."\n".<<<'PHP'
<?php
$args = array_slice($argv, 2);
if ($args === ['config', '--json']) $value = ['environments' => false];
elseif (array_slice($args, 0, 2) === ['list', '--targets'] || array_slice($args, 0, 2) === ['list', '--segments']) $value = [];
elseif (array_slice($args, 0, 2) === ['list', '--tests']) $value = ['kind' => 'featurevisor.test-execution', 'schemaVersion' => 1, 'tests' => json_decode(getenv('FAKE_TESTS'), true)];
elseif (($args[0] ?? null) === 'build') $value = json_decode(getenv('FAKE_DATAFILE'));
else { fwrite(STDERR, 'unexpected arguments: '.json_encode($args)); exit(2); }
echo json_encode($value), "\n";
PHP);
        chmod($npx, 0755);
        $environment = getenv();
        $environment['PATH'] = $directory.PATH_SEPARATOR.$environment['PATH'];
        $environment['FAKE_DATAFILE'] = json_encode($datafile, JSON_THROW_ON_ERROR);
        $environment['FAKE_TESTS'] = json_encode($tests, JSON_THROW_ON_ERROR);
        try {
            [$status, $output] = $this->runCliProcess($environment, $directory, 'schema');
            self::assertSame(1, $status, $output);
            self::assertStringContainsString('Total cases: 3 passed, 2 failed', $output);
            foreach ($unnamed as $path) self::assertStringContainsString(json_encode($path).' names no field', $output);
            self::assertSame(count($unnamed), substr_count($output, 'names no field'));
            self::assertStringContainsString('unexpected: [0,"age"]', $output);
            self::assertStringNotContainsString('unexpected: [1,"age"]', $output);
        } finally {
            unlink($npx);
            rmdir($directory);
        }
    }

    /** @return array{int,string} */
    private function runCliProcess(array $environment, string $project, string $entityType = 'scenario'): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__).'/featurevisor', 'test', '--projectDirectoryPath='.$project, '--set=staging', '--entityType='.$entityType, '--onlyFailures'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $environment
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output];
    }
}
