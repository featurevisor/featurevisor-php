<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Evaluation;
use Featurevisor\Featurevisor;
use Featurevisor\Mutations;
use PHPUnit\Framework\TestCase;

final class V4RuntimeTest extends TestCase
{
    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__.'/../conformance/'.$name), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return mixed */
    private function normalizeValue($value)
    {
        if ($value instanceof \stdClass) {
            $result = [];
            foreach (get_object_vars($value) as $key => $item) $result[$key] = $this->normalizeValue($item);
            return $result;
        }
        if (is_array($value)) return array_map([$this, 'normalizeValue'], $value);
        return $value;
    }

    public function testEmptyOperatorsWorkForConditionsAndRequiredVariables(): void
    {
        $datafile = json_encode([
            'schemaVersion' => '2', 'revision' => 'empty-operators', 'segments' => (object) [],
            'features' => [
                'emptyContext' => [
                    'bucketBy' => 'userId', 'traffic' => [],
                    'force' => [[
                        'conditions' => [['attribute' => 'profile.items', 'operator' => 'empty']],
                        'enabled' => true,
                    ]],
                ],
                'nonemptyContext' => [
                    'bucketBy' => 'userId', 'traffic' => [],
                    'force' => [[
                        'conditions' => [['attribute' => 'profile.items', 'operator' => 'notEmpty']],
                        'enabled' => true,
                    ]],
                ],
            ],
            'variables' => [
                'emptyArray' => ['type' => 'array', 'defaultValue' => []],
                'emptyObject' => ['type' => 'object', 'defaultValue' => (object) []],
                'nonemptyObject' => ['type' => 'object', 'defaultValue' => (object) ['value' => null]],
                'nullValue' => ['type' => 'json', 'defaultValue' => null],
                'emptyArrayGate' => [
                    'type' => 'boolean', 'defaultValue' => true, 'disabledValue' => false,
                    'conditions' => [['variable' => 'emptyArray', 'operator' => 'empty']],
                ],
                'emptyObjectGate' => [
                    'type' => 'boolean', 'defaultValue' => true, 'disabledValue' => false,
                    'conditions' => [['variable' => 'emptyObject', 'operator' => 'empty']],
                ],
                'nonemptyObjectGate' => [
                    'type' => 'boolean', 'defaultValue' => true, 'disabledValue' => false,
                    'conditions' => [['variable' => 'nonemptyObject', 'operator' => 'notEmpty']],
                ],
                'nullGate' => [
                    'type' => 'boolean', 'defaultValue' => true, 'disabledValue' => false,
                    'conditions' => [['variable' => 'nullValue', 'operator' => 'notEmpty']],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']);

        self::assertTrue($f->isEnabled('emptyContext', ['profile' => ['items' => []]]));
        self::assertTrue($f->isEnabled('nonemptyContext', ['profile' => ['items' => [null]]]));
        self::assertTrue($f->getVariable('emptyArrayGate'));
        self::assertTrue($f->getVariable('emptyObjectGate'));
        self::assertTrue($f->getVariable('nonemptyObjectGate'));
        self::assertFalse($f->getVariable('nullGate'));
        $f->close();
    }

    public function testPortableV4CasesThroughGetterAndDetailedEvaluationTwice(): void
    {
        $fixturePath = __DIR__.'/../conformance/sdk-v4-cases.json';
        $fixture = json_decode(file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
        $rawFixture = json_decode(file_get_contents($fixturePath), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $fixture['version']);
        self::assertCount(255, $fixture['cases']);

        foreach ($fixture['cases'] as $caseIndex => $case) {
            $datafile = json_encode($rawFixture->cases[$caseIndex]->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $originalDatafile = $datafile;
            $options = $case['options'] ?? [];
            $unsupported = array_diff(array_keys($options), ['context', 'logLevel', 'stickyFeatures', 'stickyVariables']);
            self::assertSame([], $unsupported, $case['name'].' unsupported instance options');
            $featurevisor = Featurevisor::createFeaturevisor(array_merge(
                ['logLevel' => 'fatal'],
                $options,
                ['datafile' => $datafile]
            ));
            // A datafile that fails to load must never pass as an evaluation error.
            self::assertSame($case['datafile']['revision'], $featurevisor->getRevision(), $case['name'].' datafile loaded');

            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $context = $case['context'] ?? [];
                $expected = $case['expected'];

                self::assertSame(
                    $expected['value'],
                    $featurevisor->getVariable('subject', $context),
                    $case['name']." getter attempt {$attempt}"
                );

                $evaluation = $featurevisor->evaluateVariable('subject', $context);
                self::assertSame(
                    $expected['value'],
                    $this->normalizeValue($evaluation['variableValue'] ?? null),
                    $case['name']." value attempt {$attempt}"
                );
                foreach ($expected as $key => $value) {
                    if ($key === 'value') continue;
                    self::assertSame($value, $evaluation[$key] ?? null, $case['name']." {$key} attempt {$attempt}");
                }
            }

            self::assertSame($originalDatafile, $datafile, $case['name'].' input datafile unchanged');
            $featurevisor->close();
        }
    }

    public function testCanonicalFeatureAndVariableRequirementGroups(): void
    {
        $fixture = $this->fixture('sdk-v3.json');
        self::assertSame(16, $fixture['version']);

        foreach ($fixture['requiredFeatureGroups'] as $group) {
            foreach ($fixture['requiredFeatureGroupInputs'] as $index => $input) {
                $f = Featurevisor::createFeaturevisor([
                    'logLevel' => 'fatal',
                    'stickyFeatures' => [
                        'a' => ['enabled' => $input['a']],
                        'b' => ['enabled' => $input['b']],
                    ],
                    'datafile' => [
                        'schemaVersion' => '2', 'revision' => 'groups', 'segments' => [],
                        'features' => [
                            'a' => ['bucketBy' => 'userId', 'traffic' => []],
                            'b' => ['bucketBy' => 'userId', 'traffic' => []],
                            'subject' => [
                                'bucketBy' => 'userId',
                                'requiredFeatures' => $group['requirements'],
                                'traffic' => [['key' => 'all', 'segments' => '*', 'percentage' => 100000]],
                            ],
                        ],
                    ],
                ]);
                self::assertSame($group['results'][$index], $f->isEnabled('subject'), $group['name']);
                $f->close();
            }
        }

        $convert = function ($requirements) use (&$convert) {
            if (is_string($requirements)) return ['variable' => $requirements, 'operator' => 'equals', 'value' => true];
            if (isset($requirements[0]) || $requirements === []) return array_map($convert, $requirements);
            foreach (['and', 'or', 'not'] as $operator) {
                if (isset($requirements[$operator])) return [$operator => array_map($convert, $requirements[$operator])];
            }
            return $requirements;
        };
        foreach ($fixture['requiredVariables']['groups'] as $group) {
            foreach ($fixture['requiredVariables']['groupInputs'] as $index => $input) {
                $f = Featurevisor::createFeaturevisor([
                    'logLevel' => 'fatal',
                    'stickyVariables' => $input,
                    'datafile' => [
                        'schemaVersion' => '2', 'revision' => 'variable-groups', 'segments' => [], 'features' => [],
                        'variables' => [
                            'a' => ['type' => 'boolean', 'defaultValue' => false],
                            'b' => ['type' => 'boolean', 'defaultValue' => false],
                            'subject' => [
                                'type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss',
                                'conditions' => $convert($group['requirements']),
                            ],
                        ],
                    ],
                ]);
                $expected = $group['results'][$index] ? 'matched' : 'miss';
                self::assertSame($expected, $f->getVariable('subject'), $group['name']);
                $f->close();
            }
        }
    }

    public function testCanonicalRequiredVariableStickyAndAccumulationCases(): void
    {
        $fixturePath = __DIR__.'/../conformance/sdk-v3.json';
        $fixture = json_decode(file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR)['requiredVariables'];
        $rawFixture = json_decode(file_get_contents($fixturePath), false, 512, JSON_THROW_ON_ERROR);
        $datafile = json_encode($rawFixture->requiredVariables->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($fixture['stickyCases'] as $case) {
            $f = Featurevisor::createFeaturevisor([
                'datafile' => $datafile,
                'stickyFeatures' => $case['stickyFeatures'],
                'stickyVariables' => $case['stickyVariables'],
                'logLevel' => 'fatal',
            ]);
            self::assertSame($case['matched'], $f->isEnabled('gated'), $case['name']);
            self::assertSame($case['matched'] ? 'matched' : 'default', $f->getVariable('root'), $case['name']);
            self::assertSame($case['matched'] ? 'matched' : 'default', $f->getVariable('featureOverride', 'message'), $case['name']);
            self::assertSame($case['accumulated'], $f->getVariable('accumulated'), $case['name']);
            $f->close();
        }

        $f = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']);
        self::assertNull($f->getVariable('malformed'));
        self::assertSame('matched', $f->getVariable('nullGate'));
        $f->close();
    }

    public function testMutationNumericEqualityAndOrdinaryNullPresence(): void
    {
        self::assertSame([1], Mutations::apply([1], [['op' => 'appendUnique', 'path' => [], 'value' => 1.0]]));
        self::assertSame([true, 1], Mutations::apply([true], [['op' => 'appendUnique', 'path' => [], 'value' => 1]]));
        self::assertSame([], Mutations::apply([1.0, 1], [['op' => 'removeValue', 'path' => [], 'value' => 1]]));
        self::assertSame(
            [['id' => 1.0, 'value' => 'matched']],
            Mutations::apply([['id' => 1.0, 'value' => 'old']], [[
                'op' => 'set',
                'path' => [['select' => ['property' => 'id', 'values' => [1]]], 'value'],
                'value' => 'matched',
            ]])
        );

        $regex = static fn(string $pattern, string $flags): string => '~'.$pattern.'~'.$flags;
        self::assertFalse(Conditions::conditionIsMatched(['attribute' => 'missing', 'operator' => 'isNull'], [], $regex));
        self::assertFalse(Conditions::conditionIsMatched(['attribute' => 'missing', 'operator' => 'notNull'], [], $regex));
        self::assertTrue(Conditions::conditionIsMatched(['attribute' => 'present', 'operator' => 'isNull'], ['present' => null], $regex));
        self::assertFalse(Conditions::conditionIsMatched(['attribute' => 'present', 'operator' => 'notNull'], ['present' => null], $regex));

        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => [
                'schemaVersion' => '2', 'revision' => 'empty-program', 'segments' => [], 'features' => [],
                'variables' => [
                    'subject' => [
                        'type' => 'string',
                        'defaultValue' => 'default',
                        'overrideProgram' => [],
                        'overrides' => [['key' => 'legacy', 'segments' => '*', 'value' => 'wrong']],
                    ],
                    'emptyArray' => ['type' => 'json', 'defaultValue' => '[]'],
                    'emptyObject' => ['type' => 'json', 'defaultValue' => '{}'],
                ],
            ],
        ]);
        $evaluation = $f->evaluateVariable('subject');
        self::assertSame(Evaluation::VARIABLE_DEFAULT, $evaluation['reason']);
        self::assertSame('default', $evaluation['variableValue']);
        self::assertArrayNotHasKey('variableOverrideKey', $evaluation);
        self::assertArrayNotHasKey('variableOverridePaths', $evaluation);
        self::assertSame([], $f->getVariable('emptyArray'));
        self::assertSame([], $f->getVariable('emptyObject'));
        self::assertSame([], $f->getVariableJSON('emptyObject'));
        $f->close();
    }

    public function testSafeIntegralNumericPathComponents(): void
    {
        self::assertSame(
            ['zero', 'changed'],
            Mutations::apply(['zero', 'one'], [['op' => 'set', 'path' => [1.0], 'value' => 'changed']])
        );
        self::assertSame(
            ['zero'],
            Mutations::apply(['zero'], [['op' => 'set', 'path' => [9007199254740991.0], 'value' => 'ignored']])
        );
        foreach ([-1, 1.5, 9007199254740992, 9007199254740992.0, true, NAN, INF] as $part) {
            try {
                Mutations::apply(['zero', 'one'], [['op' => 'set', 'path' => [$part], 'value' => 'invalid']]);
                self::fail('Expected invalid numeric mutation path to fail');
            } catch (\RuntimeException $error) {
                self::assertSame('Invalid variable mutation path', $error->getMessage());
            }
        }

        $datafile = [
            'schemaVersion' => '2', 'revision' => 'numeric-paths', 'segments' => [], 'features' => [],
            'variables' => [
                'source' => ['type' => 'array', 'defaultValue' => ['zero', 'one']],
                'mutated' => [
                    'type' => 'array', 'defaultValue' => ['zero', 'one'],
                    'overrideProgram' => [[
                        'key' => 'raw', 'segments' => '*',
                        'operations' => [['op' => 'set', 'path' => [1.0], 'value' => 'changed']],
                        'onMatch' => 1, 'onMiss' => 1,
                    ]],
                ],
                'gate' => [
                    'type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss',
                    'conditions' => [[
                        'variable' => 'source', 'path' => [1.0], 'operator' => 'equals', 'value' => 'one',
                    ]],
                ],
            ],
        ];
        $raw = json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        self::assertStringContainsString('"path":[1.0]', $raw);
        $f = Featurevisor::createFeaturevisor(['datafile' => $raw, 'logLevel' => 'fatal']);
        self::assertSame(['zero', 'changed'], $f->getVariable('mutated'));
        self::assertSame('matched', $f->getVariable('gate'));
        $f->close();

        // A path part no list or object has reads nothing, so the comparison does not
        // match, and the evaluation goes on rather than failing.
        foreach ([-1, 1.5, 9007199254740992, 9007199254740992.0, true, NAN, INF] as $part) {
            $invalid = $datafile;
            $invalid['variables']['gate']['conditions'][0]['path'] = [$part];
            $f = Featurevisor::createFeaturevisor(['datafile' => $invalid, 'logLevel' => 'fatal']);
            $evaluation = $f->evaluateVariable('gate');
            self::assertSame(Evaluation::CONDITIONS_UNMET, $evaluation['reason']);
            self::assertSame('miss', $evaluation['variableValue']);
            $f->close();
        }
    }

    public function testRawJsonPreservesObjectAndArrayContainers(): void
    {
        $program = static function (array $operations): array {
            return [[
                'key' => 'mutation',
                'keyPath' => ['mutation'],
                'segments' => '*',
                'operations' => $operations,
                'onMatch' => 1,
                'onMiss' => 1,
            ]];
        };
        $gate = static function (string $source, array $path, string $operator, $expected = null): array {
            $requirement = ['variable' => $source, 'path' => $path, 'operator' => $operator];
            if ($operator !== 'notExists') $requirement['value'] = $expected;
            return [
                'type' => 'string',
                'defaultValue' => 'matched',
                'disabledValue' => 'miss',
                'conditions' => [$requirement],
            ];
        };

        $datafile = [
            'schemaVersion' => '2',
            'revision' => 'raw-json-containers',
            'segments' => [],
            'features' => [],
            'variables' => [
                'emptyObject' => [
                    'type' => 'object',
                    'defaultValue' => (object) [],
                    'overrideProgram' => $program([['op' => 'set', 'path' => ['created'], 'value' => true]]),
                ],
                'plainEmptyObject' => ['type' => 'object', 'defaultValue' => (object) []],
                'numericObject' => [
                    'type' => 'object',
                    'defaultValue' => (object) ['0' => 'object'],
                    'overrideProgram' => $program([['op' => 'set', 'path' => ['0'], 'value' => 'changed']]),
                ],
                'numericObjectWrongPath' => [
                    'type' => 'object',
                    'defaultValue' => (object) ['0' => 'object'],
                    'overrideProgram' => $program([['op' => 'set', 'path' => [0], 'value' => 'wrong']]),
                ],
                'actualArray' => [
                    'type' => 'array',
                    'defaultValue' => ['old'],
                    'overrideProgram' => $program([['op' => 'set', 'path' => [0], 'value' => 'changed']]),
                ],
                'actualArrayWrongPath' => [
                    'type' => 'array',
                    'defaultValue' => ['old'],
                    'overrideProgram' => $program([['op' => 'set', 'path' => ['0'], 'value' => 'wrong']]),
                ],
                'nestedSelection' => [
                    'type' => 'array',
                    'defaultValue' => [(object) ['id' => 1.0, 'details' => (object) []]],
                    'overrideProgram' => $program([[
                        'op' => 'set',
                        'path' => [['select' => ['property' => 'id', 'values' => [1]]], 'details', 'active'],
                        'value' => true,
                    ]]),
                ],
                'objectSource' => ['type' => 'object', 'defaultValue' => (object) ['0' => 'object']],
                'arraySource' => ['type' => 'array', 'defaultValue' => ['array']],
                'objectStringGate' => $gate('objectSource', ['0'], 'equals', 'object'),
                'objectNumericGate' => $gate('objectSource', [0], 'notExists'),
                'arrayStringGate' => $gate('arraySource', ['0'], 'equals', 'array'),
                'arrayNumericGate' => $gate('arraySource', [0], 'equals', 'array'),
                'arrayLengthGate' => $gate('arraySource', ['length'], 'equals', 1.0),
            ],
        ];
        $json = json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $f = Featurevisor::createFeaturevisor(['datafile' => $json, 'logLevel' => 'fatal']);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $empty = $f->getVariable('emptyObject');
            self::assertSame(['created' => true], $empty, "empty object mutation attempt {$attempt}");
            self::assertInstanceOf(
                \stdClass::class,
                $f->evaluateVariable('emptyObject')['variableValue'],
                "detailed empty object attempt {$attempt}"
            );
            self::assertSame(['created' => true], $f->getVariableObject('emptyObject'), "typed object attempt {$attempt}");
            self::assertSame([], $f->getVariableObject('plainEmptyObject'), "empty typed object attempt {$attempt}");
            self::assertInstanceOf(
                \stdClass::class,
                $f->evaluateVariable('plainEmptyObject')['variableValue'],
                "detailed plain empty object attempt {$attempt}"
            );
            self::assertSame(['0' => 'changed'], $f->getVariable('numericObject'), "numeric object attempt {$attempt}");
            self::assertSame(['changed'], $f->getVariable('actualArray'), "array numeric path attempt {$attempt}");
            $nested = $f->getVariable('nestedSelection');
            self::assertSame(
                [['id' => 1.0, 'details' => ['active' => true]]],
                $nested,
                "nested selector attempt {$attempt}"
            );
            $nestedDetailed = $f->evaluateVariable('nestedSelection')['variableValue'];
            self::assertSame(1.0, $nestedDetailed[0]->id, "selector numeric value attempt {$attempt}");
            self::assertInstanceOf(\stdClass::class, $nestedDetailed[0]->details, "nested object attempt {$attempt}");
            foreach (['objectStringGate', 'objectNumericGate', 'arrayStringGate', 'arrayNumericGate', 'arrayLengthGate'] as $key) {
                self::assertSame('matched', $f->getVariable($key), "{$key} attempt {$attempt}");
            }
            self::assertSame(Evaluation::ERROR, $f->evaluateVariable('numericObjectWrongPath')['reason']);
            self::assertSame(Evaluation::ERROR, $f->evaluateVariable('actualArrayWrongPath')['reason']);
        }

        $arrayPatch = [
            'schemaVersion' => '2',
            'revision' => 'array-patch',
            'segments' => [],
            'features' => [],
            'variables' => ['unrelatedArrayPatch' => ['type' => 'boolean', 'defaultValue' => true]],
        ];
        $f->setDatafile($arrayPatch);
        self::assertSame(Evaluation::ERROR, $f->evaluateVariable('actualArrayWrongPath')['reason']);
        self::assertSame(['0' => 'changed'], $f->getVariable('numericObject'));

        $jsonPatch = json_encode([
            'schemaVersion' => '2',
            'revision' => 'json-patch',
            'segments' => [],
            'features' => [],
            'variables' => ['unrelatedJsonPatch' => ['type' => 'boolean', 'defaultValue' => true]],
        ], JSON_THROW_ON_ERROR);
        $f->setDatafile($jsonPatch);
        self::assertSame(Evaluation::ERROR, $f->evaluateVariable('actualArrayWrongPath')['reason']);
        self::assertSame(['0' => 'changed'], $f->getVariable('numericObject'));

        self::assertSame($json, json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $f->close();
    }

    public function testAccumulationCallbacksLegacyAliasesAndMixedDependencyEvents(): void
    {
        $before = 0;
        $after = 0;
        $legacy = 0;
        $datafile = [
            'schemaVersion' => '2', 'revision' => 'one', 'segments' => [], 'features' => [
                'featureRoot' => [
                    'hash' => 'feature-root',
                    'bucketBy' => 'userId',
                    'conditions' => [['variable' => 'source', 'operator' => 'equals', 'value' => true]],
                    'traffic' => [['key' => 'all', 'segments' => '*', 'percentage' => 100000]],
                ],
                'owner' => [
                    'hash' => 'owner',
                    'bucketBy' => 'userId',
                    'variablesSchema' => ['message' => ['type' => 'string', 'defaultValue' => 'default']],
                    'traffic' => [[
                        'key' => 'all',
                        'segments' => '*',
                        'percentage' => 100000,
                        'variableOverrides' => [
                            'message' => [[
                                'key' => 'source',
                                'conditions' => [['variable' => 'source', 'operator' => 'equals', 'value' => true]],
                                'value' => 'matched',
                            ]],
                        ],
                    ]],
                ],
            ],
            'variables' => [
                'source' => ['hash' => 'source-one', 'type' => 'boolean', 'defaultValue' => true],
                'subject' => ['hash' => 'subject', 'type' => 'object', 'defaultValue' => (object) [], 'overrideProgram' => [
                    ['key' => 'first', 'keyPath' => ['first'], 'segments' => '*', 'operations' => [['op' => 'set', 'path' => ['first'], 'value' => true]], 'onMatch' => 1, 'onMiss' => 1],
                    ['key' => 'second', 'keyPath' => ['second'], 'segments' => '*', 'operations' => [['op' => 'set', 'path' => ['second'], 'value' => true]], 'onMatch' => 2, 'onMiss' => 2],
                ]],
                'programDependent' => ['hash' => 'program', 'type' => 'string', 'defaultValue' => 'default', 'overrideProgram' => [['key' => 'source', 'conditions' => [['variable' => 'source', 'operator' => 'equals', 'value' => true]], 'operations' => [['op' => 'set', 'path' => [], 'value' => 'matched']], 'onMatch' => 1, 'onMiss' => 1]]],
                'featureDependent' => ['hash' => 'feature-dependent', 'type' => 'string', 'defaultValue' => 'default', 'conditions' => [['feature' => 'owner', 'variable' => 'message', 'operator' => 'equals', 'value' => 'matched']]],
            ],
        ];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => $datafile,
            'logLevel' => 'fatal',
            'modules' => [[
                'name' => 'callbacks',
                'beforeEvaluation' => static function (array $options) use (&$before): array { $before++; return $options; },
                'afterEvaluation' => static function (array $evaluation) use (&$after): array { $after++; return $evaluation; },
                'before' => static function (array $options) use (&$legacy): array { $legacy++; return $options; },
                'after' => static function (array $evaluation) use (&$legacy): array { $legacy++; return $evaluation; },
            ]],
        ]);
        $evaluation = $f->evaluateVariable('subject');
        self::assertSame(['first' => true, 'second' => true], $this->normalizeValue($evaluation['variableValue']));
        self::assertSame([['first'], ['second']], $evaluation['variableOverridePaths']);
        self::assertSame(1, $before);
        self::assertSame(1, $after);
        self::assertSame(0, $legacy);

        $events = [];
        $f->on('datafile_set', static function (array $details) use (&$events): void { $events[] = $details; });
        $f->setDatafile([
            'schemaVersion' => '2', 'revision' => 'two', 'segments' => [], 'features' => [],
            'variables' => ['source' => ['hash' => 'source-two', 'type' => 'boolean', 'defaultValue' => false]],
        ]);
        sort($events[0]['features']);
        sort($events[0]['variables']);
        self::assertSame(['featureRoot', 'owner'], $events[0]['features']);
        self::assertSame(['featureDependent', 'programDependent', 'source'], $events[0]['variables']);
        self::assertFalse(method_exists($f, 'setSticky'));
        self::assertFalse(method_exists($f, 'getAllEvaluations'));
        $f->close();
    }

    public function testPrecomputedAndRuntimeFirstMatchTreesRemainEquivalentThroughChildAndDatafileState(): void
    {
        $fixture = $this->fixture('sdk-v4-cases.json');
        $names = [
            'first match precomputed parsed: child',
            'first match runtime parsed: child',
        ];
        $cases = [];
        foreach ($names as $name) {
            foreach ($fixture['cases'] as $case) {
                if ($case['name'] === $name) {
                    $cases[] = $case;
                    break;
                }
            }
        }
        self::assertCount(2, $cases);

        $childValue = [
            'stage' => 'parent',
            'rows' => [['id' => 0, 'tags' => []], ['id' => 1, 'tags' => ['parent', 'child']]],
            'flags' => ['a'],
        ];
        $fallbackValue = ['stage' => 'fallback', 'rows' => [], 'flags' => ['a']];
        $stickyValue = ['stage' => 'sticky', 'rows' => [], 'flags' => [null]];
        $replacementValue = ['stage' => 'replacement', 'rows' => [], 'flags' => []];

        foreach ($cases as $case) {
            $datafile = $case['datafile'];
            $originalVariables = json_encode($datafile['variables'], JSON_THROW_ON_ERROR);
            $f = Featurevisor::createFeaturevisor([
                'datafile' => json_encode($datafile, JSON_THROW_ON_ERROR),
                'context' => $case['context'],
                'logLevel' => 'fatal',
            ]);
            $child = $f->spawn(['country' => 'be', 'city' => 'rotterdam']);
            $stickyChild = $f->spawn([], ['stickyVariables' => ['subject' => $stickyValue]]);

            for ($attempt = 1; $attempt <= 2; $attempt++) {
                self::assertSame($childValue, $f->getVariable('subject'));
                self::assertSame($childValue, $this->normalizeValue($f->evaluateVariable('subject')['variableValue']));
                self::assertSame($fallbackValue, $child->getVariable('subject'));
                self::assertSame($stickyValue, $stickyChild->getVariable('subject'));
            }

            $stickyChild->setStickyVariables([], true);
            self::assertSame($childValue, $stickyChild->getVariable('subject'));

            $replacement = [
                'schemaVersion' => '2', 'revision' => 'replacement', 'segments' => [], 'features' => [],
                'variables' => ['subject' => ['type' => 'object', 'defaultValue' => (object) $replacementValue]],
            ];
            $f->setDatafile(json_encode($replacement, JSON_THROW_ON_ERROR), true);
            self::assertSame($replacementValue, $f->getVariable('subject'));
            self::assertSame($replacementValue, $child->getVariable('subject'));

            $f->setDatafile(json_encode($datafile, JSON_THROW_ON_ERROR));
            self::assertSame($childValue, $f->getVariable('subject'));
            self::assertSame($fallbackValue, $child->getVariable('subject'));
            self::assertSame($originalVariables, json_encode($datafile['variables'], JSON_THROW_ON_ERROR));

            $stickyChild->close();
            $child->close();
            $f->close();
        }
    }

    public function testRequiredVariableGetterErrorsAndArrayPropertyPaths(): void
    {
        $sourceCallbacks = 0;
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'modules' => [[
                'beforeEvaluation' => static function (array $options) use (&$sourceCallbacks): array {
                    if (($options['variableKey'] ?? null) === 'throwingSource') {
                        $sourceCallbacks++;
                        throw new \RuntimeException('source callback failed');
                    }
                    return $options;
                },
                'afterEvaluation' => static function (array $evaluation): array {
                    if (($evaluation['variableKey'] ?? null) === 'moduleArraySource') {
                        $evaluation['variableValue'] = ['module item'];
                    }
                    if (($evaluation['variableKey'] ?? null) === 'moduleObjectSource') {
                        $evaluation['variableValue'] = (object) ['item' => 'module object'];
                    }
                    return $evaluation;
                },
            ]],
            'stickyVariables' => ['stickyArraySource' => ['sticky item']],
            'datafile' => [
                'schemaVersion' => '2', 'revision' => 'paths', 'segments' => [], 'features' => [],
                'variables' => [
                    'throwingSource' => ['type' => 'string', 'defaultValue' => 'value'],
                    'arraySource' => ['type' => 'array', 'defaultValue' => ['first']],
                    'objectSource' => ['type' => 'object', 'defaultValue' => (object) ['0' => 'object value']],
                    'moduleArraySource' => ['type' => 'object', 'defaultValue' => (object) ['item' => 'default']],
                    'moduleObjectSource' => ['type' => 'array', 'defaultValue' => ['default']],
                    'stickyArraySource' => ['type' => 'object', 'defaultValue' => (object) ['item' => 'default']],
                    'throwGate' => ['type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss', 'conditions' => [[
                        'variable' => 'throwingSource', 'operator' => 'isNull',
                    ]]],
                    'stringIndexGate' => ['type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss', 'conditions' => [[
                        'variable' => 'arraySource', 'path' => ['0'], 'operator' => 'equals', 'value' => 'first',
                    ]]],
                    'lengthGate' => ['type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss', 'conditions' => [[
                        'variable' => 'arraySource', 'path' => ['length'], 'operator' => 'equals', 'value' => 1.0,
                    ]]],
                    'numericObjectGate' => ['type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss', 'conditions' => [[
                        'variable' => 'objectSource', 'path' => [0], 'operator' => 'notExists',
                    ]]],
                    'moduleArrayGate' => ['type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss', 'conditions' => [[
                        'variable' => 'moduleArraySource', 'path' => [0], 'operator' => 'equals', 'value' => 'module item',
                    ]]],
                    'moduleObjectGate' => ['type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss', 'conditions' => [[
                        'variable' => 'moduleObjectSource', 'path' => ['item'], 'operator' => 'equals', 'value' => 'module object',
                    ]]],
                    'stickyArrayGate' => ['type' => 'string', 'defaultValue' => 'matched', 'disabledValue' => 'miss', 'conditions' => [[
                        'variable' => 'stickyArraySource', 'path' => [0], 'operator' => 'equals', 'value' => 'sticky item',
                    ]]],
                ],
            ],
        ]);

        self::assertSame('matched', $f->getVariable('throwGate'));
        self::assertSame(1, $sourceCallbacks);
        self::assertSame('matched', $f->getVariable('stringIndexGate'));
        self::assertSame('matched', $f->getVariable('lengthGate'));
        self::assertSame('matched', $f->getVariable('numericObjectGate'));
        self::assertSame('matched', $f->getVariable('moduleArrayGate'));
        self::assertSame('matched', $f->getVariable('moduleObjectGate'));
        self::assertSame('matched', $f->getVariable('stickyArrayGate'));
        $f->close();
    }

    public function testFeatureVariableOverridePrerequisitesRunBeforeFalseSelectors(): void
    {
        $sourceCallbacks = 0;
        $requirement = ['variable' => 'source', 'operator' => 'equals', 'value' => true];
        $falseCondition = ['attribute' => 'country', 'operator' => 'equals', 'value' => 'never'];
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'modules' => [[
                'beforeEvaluation' => static function (array $options) use (&$sourceCallbacks): array {
                    if (($options['variableKey'] ?? null) === 'source') $sourceCallbacks++;
                    return $options;
                },
            ]],
            'datafile' => [
                'schemaVersion' => '2', 'revision' => 'feature-override-order', 'segments' => [],
                'features' => [
                    'owner' => [
                        'bucketBy' => 'userId',
                        'variablesSchema' => [
                            'ruleValue' => ['type' => 'string', 'defaultValue' => 'default'],
                            'variationValue' => ['type' => 'string', 'defaultValue' => 'default'],
                        ],
                        'variations' => [[
                            'value' => 'on',
                            'variableOverrides' => ['variationValue' => [[
                                'key' => 'variation', 'conditions' => [$falseCondition, $requirement], 'value' => 'wrong',
                            ]]],
                        ]],
                        'traffic' => [[
                            'key' => 'all', 'segments' => '*', 'percentage' => 100000, 'variation' => 'on',
                            'variableOverrides' => ['ruleValue' => [[
                                'key' => 'rule', 'conditions' => [$falseCondition, $requirement], 'value' => 'wrong',
                            ]]],
                        ]],
                    ],
                ],
                'variables' => ['source' => ['type' => 'boolean', 'defaultValue' => true]],
            ],
        ]);

        self::assertSame('default', $f->getVariable('owner', 'ruleValue', ['country' => 'other']));
        self::assertSame(0, $sourceCallbacks);
        self::assertSame('default', $f->getVariable('owner', 'variationValue', ['country' => 'other']));
        self::assertSame(0, $sourceCallbacks);
        $f->close();
    }
}
