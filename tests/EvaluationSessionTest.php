<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\EvaluationSession;
use PHPUnit\Framework\TestCase;

final class EvaluationSessionTest extends TestCase
{
    public function testLargeReadonlyStickyMapsDoNotBecomeMemoOperands(): void
    {
        foreach ([0, 100, 1000, 5000] as $size) {
            $unrelated = [];
            for ($i = 0; $i < $size; $i++) $unrelated['unrelated'.$i] = fopen('php://memory', 'r');
            $reads = ['flag' => 0, 'variable' => 0];
            $f = Featurevisor::createFeaturevisor([
                'logLevel' => 'fatal', 'stickyFeatures' => $unrelated, 'stickyVariables' => $unrelated,
                'datafile' => ['schemaVersion' => '2', 'revision' => 'sticky-work', 'segments' => [],
                    'features' => ['leafFlag' => ['bucketBy' => 'userId', 'traffic' => [[
                        'key' => 'all', 'segments' => '*', 'percentage' => 100000,
                    ]]]],
                    'variables' => [
                        'source' => ['type' => 'integer', 'defaultValue' => 1],
                        'root' => ['type' => 'integer', 'defaultValue' => 1,
                            'requiredFeatures' => ['leafFlag', 'leafFlag'],
                            'conditions' => [
                                ['variable' => 'source', 'operator' => 'equals', 'value' => 1],
                                ['variable' => 'source', 'operator' => 'equals', 'value' => 1],
                            ]],
                    ]],
                'modules' => [['beforeEvaluation' => static function (array $options) use (&$reads): array {
                    if (($options['featureKey'] ?? null) === 'leafFlag') $reads['flag']++;
                    if (($options['variableKey'] ?? null) === 'source') $reads['variable']++;
                    return $options;
                }]],
            ]);
            $child = $f->spawn([], ['stickyFeatures' => $unrelated, 'stickyVariables' => $unrelated]);
            try {
                foreach ([$f, $child] as $owner) {
                    $reads = ['flag' => 0, 'variable' => 0];
                    self::assertSame(1, $owner->getVariable('root', ['userId' => 'u']));
                    self::assertSame(['flag' => 1, 'variable' => 1], $reads, "size $size");
                }
                $child->setStickyVariables(['source' => 2]);
                self::assertSame('conditions_unmet', $child->evaluateVariable('root', ['userId' => 'u'])['reason']);
                self::assertSame(1, $f->getVariable('root', ['userId' => 'u']));
            } finally {
                $child->close();
                $f->close();
                foreach ($unrelated as $resource) fclose($resource);
            }
        }
    }

    public function testModuleStickyReplacementsReachNestedPrerequisites(): void
    {
        $reads = ['flag' => 0, 'variable' => 0];
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'replacement', 'segments' => [],
                'features' => [
                    'leafFlag' => ['bucketBy' => 'userId', 'traffic' => []],
                    'rootFlag' => ['bucketBy' => 'userId', 'traffic' => [[
                        'key' => 'all', 'segments' => '*', 'percentage' => 100000,
                    ]], 'requiredFeatures' => ['leafFlag', 'leafFlag'],
                        'conditions' => [
                            ['variable' => 'source', 'operator' => 'equals', 'value' => 2],
                            ['variable' => 'source', 'operator' => 'equals', 'value' => 2],
                        ]],
                ], 'variables' => ['source' => ['type' => 'integer', 'defaultValue' => 1]]],
        ]);
        $activeOwner = $f;
        $f->addModule(['beforeEvaluation' => static function (array $options) use (&$reads, &$activeOwner): array {
            if (($options['featureKey'] ?? null) === 'rootFlag') {
                $options['stickyFeatures'] = ['leafFlag' => ['enabled' => true]];
                $options['stickyVariables'] = ['source' => 2];
                $activeOwner->setStickyFeatures(['leafFlag' => ['enabled' => false]], true);
                $activeOwner->setStickyVariables(['source' => 1], true);
            }
            if (($options['featureKey'] ?? null) === 'leafFlag') $reads['flag']++;
            if (($options['variableKey'] ?? null) === 'source') $reads['variable']++;
            return $options;
        }]);
        $child = $f->spawn();
        try {
            foreach ([$f, $child] as $owner) {
                $activeOwner = $owner;
                $reads = ['flag' => 0, 'variable' => 0];
                self::assertTrue($owner->isEnabled('rootFlag', ['userId' => 'u']));
                self::assertSame(['flag' => 1, 'variable' => 1], $reads);
                self::assertFalse($owner->isEnabled('leafFlag', ['userId' => 'u']));
                self::assertSame(1, $owner->getVariable('source'));
            }
        } finally {
            $child->close();
            $f->close();
        }
    }

    public function testEqualContentModuleStickyArraysFollowOwnerSetters(): void
    {
        $f = null;
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'stickyFeatures' => ['leafFlag' => ['enabled' => true]],
            'stickyVariables' => ['source' => 2],
            'datafile' => ['schemaVersion' => '2', 'revision' => 'equal-sticky', 'segments' => [],
                'features' => [
                    'leafFlag' => ['bucketBy' => 'userId', 'traffic' => []],
                    'featureGate' => ['bucketBy' => 'userId', 'traffic' => [],
                        'requiredFeatures' => ['leafFlag']],
                    'variableGate' => ['bucketBy' => 'userId', 'traffic' => [],
                        'conditions' => [[
                            'variable' => 'source', 'operator' => 'equals', 'value' => 2,
                        ]]],
                ], 'variables' => ['source' => ['type' => 'integer', 'defaultValue' => 0]]],
            'modules' => [['beforeEvaluation' => static function (array $options) use (&$f): array {
                if (($options['featureKey'] ?? null) === 'featureGate') {
                    // A newly built array with the same value is not an identity replacement in PHP.
                    $options['stickyFeatures'] = ['leafFlag' => ['enabled' => true]];
                    $f->setStickyFeatures(['leafFlag' => ['enabled' => false]], true);
                }
                if (($options['featureKey'] ?? null) === 'variableGate') {
                    $options['stickyVariables'] = ['source' => 2];
                    $f->setStickyVariables(['source' => 1], true);
                }
                return $options;
            }]],
        ]);
        try {
            self::assertSame('conditions_unmet', $f->evaluateFlag('featureGate', ['userId' => 'u'])['reason']);
            self::assertFalse($f->isEnabled('leafFlag', ['userId' => 'u']));
            self::assertSame('conditions_unmet', $f->evaluateFlag('variableGate', ['userId' => 'u'])['reason']);
            self::assertSame(1, $f->getVariable('source'));
        } finally {
            $f->close();
        }
    }

    /** @dataProvider distinctContextValues */
    public function testMemoIdentityPreservesJsonContainerKinds($first, $second): void
    {
        $session = new EvaluationSession();
        $calls = 0;
        $session->run(['type' => 'variable', 'variableKey' => 'root'], false, function () use ($session, &$calls, $first, $second): array {
            foreach ([$first, $second] as $value) {
                $options = ['type' => 'variable', 'variableKey' => 'leaf', 'context' => ['value' => $value]];
                $session->run($options, true, function () use (&$calls): array {
                    $calls++;
                    return ['type' => 'variable', 'variableValue' => 1];
                });
            }
            return ['type' => 'variable', 'variableValue' => 1];
        });
        self::assertSame(2, $calls);
    }

    public static function distinctContextValues(): array
    {
        return [
            'empty object versus array' => [(object) [], []],
            'object versus entry list' => [(object) ['a' => 1], [['a', 1]]],
            'object versus associative array' => [(object) ['a' => 1], ['a' => 1]],
            'tag shaped array' => [(object) [], ['object', []]],
            'tag shaped object' => [(object) [], ['object' => []]],
            'boolean versus number' => [false, 0],
            'number versus string' => [1, '1'],
            'sparse numeric map versus list' => [[0 => 'a', 2 => 'b'], ['a', 'b']],
            'out of order numeric map versus list' => [[1 => 'b', 0 => 'a'], ['a', 'b']],
        ];
    }

    public function testRepeatedListContextMemoKeepsReturnedObjectsPrivate(): void
    {
        $session = new EvaluationSession();
        $calls = 0;
        $session->run(['type' => 'variable', 'variableKey' => 'root'], false, function () use ($session, &$calls): array {
            $options = ['type' => 'variable', 'variableKey' => 'leaf', 'context' => ['values' => [false, 0, null, (object) []]]];
            $read = function () use (&$calls): array {
                $calls++;
                return ['type' => 'variable', 'variableValue' => (object) ['items' => [1]]];
            };
            $first = $session->run($options, true, $read);
            $first['variableValue']->items[0] = 2;
            $second = $session->run($options, true, $read);
            self::assertSame([1], $second['variableValue']->items);
            return ['type' => 'variable'];
        });
        self::assertSame(1, $calls);
    }

    public function testNestedFeatureGroupsSeeSetterChangesBetweenLeaves(): void
    {
        $reads = [];
        $f = null;
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'stickyFeatures' => ['first' => ['enabled' => true]],
            'datafile' => ['schemaVersion' => '2', 'revision' => 'groups', 'segments' => [],
                'features' => [
                    'root' => ['bucketBy' => 'userId', 'traffic' => [[
                        'key' => 'all', 'segments' => '*', 'percentage' => 100000,
                    ]], 'requiredFeatures' => [
                        ['and' => ['first', ['or' => ['second', 'unused']]]],
                        ['not' => ['blocked']],
                    ]],
                    'first' => ['bucketBy' => 'userId', 'traffic' => []],
                    'second' => ['bucketBy' => 'userId', 'traffic' => []],
                    'unused' => ['bucketBy' => 'userId', 'traffic' => []],
                    'blocked' => ['bucketBy' => 'userId', 'traffic' => []],
                ], 'variables' => []],
            'modules' => [['afterEvaluation' => static function (array $evaluation) use (&$f, &$reads): array {
                if (($evaluation['type'] ?? null) === 'flag' && ($evaluation['featureKey'] ?? null) !== 'root') {
                    $reads[] = $evaluation['featureKey'];
                    if ($evaluation['featureKey'] === 'first') {
                        $f->setStickyFeatures(['second' => ['enabled' => true]]);
                    }
                }
                return $evaluation;
            }]],
        ]);
        try {
            self::assertTrue($f->isEnabled('root', ['userId' => 'u']));
            self::assertSame(['first', 'second', 'blocked'], $reads);
        } finally {
            $f->close();
        }
    }

    public function testRecursiveHostInputsBypassMemoWithoutRecursingForever(): void
    {
        $recursive = [];
        $recursive['self'] = &$recursive;
        $session = new EvaluationSession();
        $calls = 0;
        $session->run(['type' => 'variable', 'variableKey' => 'root'], false, function () use ($session, &$calls, $recursive): array {
            for ($i = 0; $i < 2; $i++) {
                $session->run(['type' => 'variable', 'variableKey' => 'leaf', 'context' => $recursive], true, function () use (&$calls): array {
                    $calls++;
                    return ['type' => 'variable', 'variableValue' => 1];
                });
            }
            return ['type' => 'variable', 'variableValue' => 1];
        });
        self::assertSame(2, $calls);
    }

    public function testHookContextReplacementDoesNotRestoreStoredContextForDependencies(): void
    {
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal', 'context' => ['country' => 'nl'],
            'datafile' => ['schemaVersion' => '2', 'revision' => 'context', 'segments' => [], 'features' => [],
                'variables' => [
                    'leaf' => ['type' => 'integer', 'defaultValue' => 1, 'overrides' => [[
                        'key' => 'nl', 'conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'], 'value' => 2,
                    ]]],
                    'root' => $this->variable([$this->requirement('leaf')]),
                ]],
            'modules' => [['beforeEvaluation' => static function (array $options): array {
                if (($options['variableKey'] ?? null) === 'root') $options['context'] = [];
                return $options;
            }]],
        ]);
        self::assertSame(1, $f->getVariable('root'));
        $f->close();
    }

    public function testNestedPrerequisitePathErrorsCannotSatisfyNullOrNegatedChecks(): void
    {
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'paths', 'segments' => [], 'features' => [],
                'variables' => [
                    'leaf' => $this->variable(),
                    'invalid' => $this->variable([['variable' => 'leaf', 'path' => ['constructor'], 'operator' => 'notExists']]),
                    'nullable' => $this->variable([['variable' => 'invalid', 'operator' => 'isNull']]),
                    'negated' => $this->variable([['not' => [['variable' => 'invalid', 'operator' => 'notNull']]]]),
                ]],
        ]);
        foreach (['invalid', 'nullable', 'negated'] as $key) {
            self::assertSame('error', $f->evaluateVariable($key)['reason']);
            self::assertNull($f->getVariable($key));
        }
        $f->close();
    }

    public function testMutatedAndRestoredContextDoesNotReuseAnObsoleteInput(): void
    {
        $contextValue = (object) ['mode' => 'a'];
        $calls = 0;
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'mutation', 'segments' => [], 'features' => [],
                'variables' => [
                    'leaf' => $this->variable(), 'restore' => $this->variable(),
                    'root' => $this->variable([
                        $this->requirement('leaf'), $this->requirement('restore'), $this->requirement('leaf'),
                    ]),
                ]],
            'modules' => [['beforeEvaluation' => static function (array $options) use (&$calls): array {
                if (($options['variableKey'] ?? null) === 'leaf') {
                    $calls++;
                    $options['context']['value']->mode = 'b';
                }
                if (($options['variableKey'] ?? null) === 'restore') $options['context']['value']->mode = 'a';
                return $options;
            }]],
        ]);
        self::assertSame(1, $f->getVariable('root', ['value' => $contextValue]));
        self::assertSame(2, $calls);
        $f->close();
    }

    public function testRetainedModuleOptionsDoNotExposePrivateSessionState(): void
    {
        $retained = [];
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'retained', 'segments' => [],
                'features' => ['root' => ['bucketBy' => 'id', 'conditions' => [$this->requirement('leaf')], 'traffic' => []]],
                'variables' => ['leaf' => $this->variable()]],
            'modules' => [['beforeEvaluation' => static function (array $options) use (&$retained): array {
                $retained[] = $options;
                return $options;
            }, 'afterEvaluation' => static function (array $evaluation, array $options) use (&$retained): array {
                $retained[] = $options;
                return $evaluation;
            }]],
        ]);
        $f->isEnabled('root');
        self::assertCount(4, $retained);
        foreach ($retained as $options) {
            self::assertSame([], array_filter(array_keys($options), static fn($key) => str_starts_with($key, '__featurevisor')));
        }
        $f->close();
    }

    private function requirement(string $key): array
    {
        return ['variable' => $key, 'operator' => 'equals', 'value' => 1];
    }

    private function variable(?array $requirements = null): array
    {
        return ['type' => 'integer', 'defaultValue' => 1, 'disabledValue' => 0]
            + ($requirements === null ? [] : ['conditions' => $requirements]);
    }

    public function testCompletedVariableDiamondsAreRequestLocalAndExposeImmediateRequester(): void
    {
        $variables = ['leaf' => $this->variable()];
        $previous = 'leaf';
        for ($i = 0; $i < 12; $i++) {
            $variables['level'.$i] = $this->variable([$this->requirement($previous), $this->requirement($previous)]);
            $previous = 'level'.$i;
        }
        $seen = [];
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'session', 'segments' => [], 'features' => [], 'variables' => $variables],
            'modules' => [[
                'beforeEvaluation' => static function (array $options) use (&$seen): array {
                    $seen[] = [$options['variableKey'] ?? null, $options['dependencyOf'] ?? null];
                    return array_merge([], $options);
                },
            ]],
        ]);

        self::assertSame(1, $f->getVariable($previous));
        self::assertCount(13, $seen);
        self::assertNull($seen[0][1]);
        self::assertSame(['type' => 'variable', 'variableKey' => $previous], $seen[1][1]);
        $seen = [];
        self::assertSame(1, $f->getVariable($previous));
        self::assertCount(13, $seen);
        $f->close();
    }

    public function testCyclesAreErrorsAndOrdinaryMissingValuesAreNot(): void
    {
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'cycle', 'segments' => [], 'features' => [],
                'variables' => [
                    'root' => $this->variable([$this->requirement('root')]),
                    'outer' => $this->variable([$this->requirement('root')]),
                    'ordinary' => $this->variable([$this->requirement('missing')]),
                ]],
        ]);
        self::assertStringContainsString('Circular', $f->evaluateVariable('root')['error']->getMessage());
        self::assertStringContainsString('Circular', $f->evaluateVariable('outer')['error']->getMessage());
        self::assertSame('conditions_unmet', $f->evaluateVariable('ordinary')['reason']);
        $f->close();
    }

    public function testImmediateRequesterDependentHooksDoNotShareCachedValues(): void
    {
        $observed = [];
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'parents', 'segments' => [], 'features' => [],
                'variables' => [
                    'leaf' => $this->variable(),
                    'left' => $this->variable([$this->requirement('leaf'), $this->requirement('leaf')]),
                    'right' => $this->variable([['variable' => 'leaf', 'operator' => 'equals', 'value' => 2]]),
                    'root' => $this->variable([$this->requirement('left'), $this->requirement('right')]),
                ]],
            'modules' => [[
                'afterEvaluation' => static function (array $evaluation, array $options) use (&$observed): array {
                    if (($options['variableKey'] ?? null) === 'leaf') {
                        $parent = $options['dependencyOf']['variableKey'] ?? null;
                        $observed[] = $parent;
                        $evaluation['variableValue'] = $parent === 'right' ? 2 : 1;
                    }
                    return $evaluation;
                },
            ]],
        ]);
        self::assertSame(1, $f->getVariable('root'));
        self::assertSame(['left', 'right'], $observed);
        $f->close();
    }

    public function testStickySetterInsideHookInvalidatesCompletedPrerequisite(): void
    {
        $reads = 0;
        $f = null;
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'state', 'segments' => [], 'features' => [],
                'variables' => [
                    'leaf' => $this->variable(),
                    'mutator' => $this->variable(),
                    'root' => $this->variable([
                        $this->requirement('leaf'), $this->requirement('mutator'),
                        ['variable' => 'leaf', 'operator' => 'equals', 'value' => 2],
                    ]),
                ]],
            'modules' => [[
                'afterEvaluation' => static function (array $evaluation, array $options) use (&$f, &$reads): array {
                    if (($options['variableKey'] ?? null) === 'leaf') $reads++;
                    if (($options['variableKey'] ?? null) === 'mutator') $f->setStickyVariables(['leaf' => 2]);
                    return $evaluation;
                },
            ]],
        ]);
        self::assertSame(1, $f->getVariable('root'));
        self::assertSame(2, $reads);
        $f->close();
    }

    public function testOrdinaryNullOperandFromFailingModuleIsMemoised(): void
    {
        $reads = 0;
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'errors', 'segments' => [], 'features' => [],
                'variables' => [
                    'broken' => $this->variable(),
                    'root' => $this->variable([
                        ['variable' => 'broken', 'operator' => 'isNull'],
                        ['variable' => 'broken', 'operator' => 'isNull'],
                    ]),
                ]],
            'modules' => [[
                'beforeEvaluation' => static function (array $options) use (&$reads): array {
                    if (($options['variableKey'] ?? null) === 'broken') {
                        $reads++;
                        throw new \RuntimeException('Circular is merely text in an ordinary module failure');
                    }
                    return $options;
                },
            ]],
        ]);
        self::assertSame(1, $f->getVariable('root'));
        self::assertSame(1, $reads);
        $f->close();
    }

    public function testTransformedIdentityParticipatesInCycleDetection(): void
    {
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'aliases', 'segments' => [], 'features' => [],
                'variables' => ['actual' => $this->variable([$this->requirement('alias')]), 'alias' => $this->variable()]],
            'modules' => [[
                'beforeEvaluation' => static function (array $options): array {
                    if (in_array($options['variableKey'] ?? null, ['root', 'alias'], true)) $options['variableKey'] = 'actual';
                    return $options;
                },
            ]],
        ]);
        self::assertStringContainsString('Circular', $f->evaluateVariable('root')['error']->getMessage());
        $f->close();
    }

    public function testPublicReentrantCallbackReadStartsFreshSession(): void
    {
        $f = null;
        $entered = false;
        $reads = 0;
        $markers = [];
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'reentrant', 'segments' => [], 'features' => [],
                'variables' => [
                    'leaf' => $this->variable(),
                    'root' => $this->variable([$this->requirement('leaf'), $this->requirement('leaf')]),
                ]],
            'modules' => [[
                'beforeEvaluation' => static function (array $options) use (&$f, &$entered, &$reads, &$markers): array {
                    if (($options['variableKey'] ?? null) === 'root') $markers[] = $options['dependencyOf'] ?? null;
                    if (($options['variableKey'] ?? null) === 'leaf') {
                        $reads++;
                        if (!$entered) {
                            $entered = true;
                            self::assertSame(1, $f->getVariable('root'));
                        }
                    }
                    return $options;
                },
            ]],
        ]);
        self::assertSame(1, $f->getVariable('root'));
        self::assertSame(2, $reads);
        self::assertSame([null, null], $markers);
        $f->close();
    }

    public function testFeatureAndMixedCyclesPropagateButCheapSelectorsSkipThem(): void
    {
        $flag = ['bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'segments' => '*', 'percentage' => 100000]]];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => ['schemaVersion' => '2', 'revision' => 'mixed', 'segments' => [],
                'features' => [
                    'self' => $flag + ['requiredFeatures' => ['self']],
                    'mixed' => $flag + ['conditions' => [['variable' => 'mixed', 'operator' => 'notNull']]],
                ],
                'variables' => [
                    'mixed' => ['type' => 'integer', 'defaultValue' => 1, 'requiredFeatures' => ['mixed']],
                    'skipped' => ['type' => 'integer', 'defaultValue' => 1, 'overrides' => [[
                        'key' => 'unmatched', 'conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'],
                        'requiredFeatures' => ['self'], 'value' => 2,
                    ]]],
                ]],
        ]);
        self::assertSame('error', $f->evaluateFlag('self')['reason']);
        self::assertSame('error', $f->evaluateFlag('mixed')['reason']);
        self::assertSame('error', $f->evaluateVariable('mixed')['reason']);
        self::assertSame(1, $f->getVariable('skipped', ['country' => 'gb']));
        self::assertSame('error', $f->evaluateVariable('skipped', ['country' => 'nl'])['reason']);
        $f->close();
    }

    public function testMemoOwnsValuesAndDoesNotRetainWholeDefinitions(): void
    {
        $session = new EvaluationSession();
        $calls = 0;
        $session->run(['type' => 'variable', 'variableKey' => 'root'], false, function () use ($session, &$calls): array {
            $options = ['type' => 'variable', 'variableKey' => 'leaf', 'stickyFeatures' => ['flag' => ['enabled' => true]]];
            $evaluate = static function () use (&$calls): array {
                $calls++;
                return ['type' => 'variable', 'variableValue' => (object) ['nested' => (object) ['value' => 1]],
                    'variable' => ['type' => 'object', 'defaultValue' => (object) ['unused' => true], 'overrides' => []]];
            };
            $first = $session->run($options, true, $evaluate);
            $first['variableValue']->nested->value = 2;
            $second = $session->run($options, true, $evaluate);
            self::assertSame(1, $second['variableValue']->nested->value);
            self::assertSame(['type' => 'object'], $second['variable']);
            $second['variableValue']->nested->value = 3;
            self::assertSame(1, $session->run($options, true, $evaluate)['variableValue']->nested->value);
            return ['type' => 'variable', 'variableValue' => 1];
        });
        self::assertSame(1, $calls);
    }

    /** @dataProvider moduleChanges */
    public function testModuleChangesInvalidatePrerequisites(string $change): void
    {
        $f = null;
        $remove = static function (): void { throw new \LogicException('Module was not registered'); };
        $reads = 0;
        $module = ['name' => 'change-value', 'afterEvaluation' => static function (array $evaluation, array $options): array {
            if (($options['variableKey'] ?? null) === 'leaf') $evaluation['variableValue'] = 2;
            return $evaluation;
        }];
        $initial = $change === 'add' ? 1 : 2;
        $expected = $change === 'add' ? 2 : 1;
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'fatal',
            'datafile' => ['schemaVersion' => '2', 'revision' => 'modules', 'segments' => [], 'features' => [],
                'variables' => [
                    'leaf' => $this->variable(), 'mutator' => $this->variable(),
                    'root' => $this->variable([
                        ['variable' => 'leaf', 'operator' => 'equals', 'value' => $initial],
                        $this->requirement('mutator'),
                        ['variable' => 'leaf', 'operator' => 'equals', 'value' => $expected],
                    ]),
                ]],
            'modules' => [['beforeEvaluation' => static function (array $options) use (&$f, &$remove, &$reads, $change, $module): array {
                if (($options['variableKey'] ?? null) === 'leaf') $reads++;
                if (($options['variableKey'] ?? null) === 'mutator') {
                    if ($change === 'add') $f->addModule($module);
                    elseif ($change === 'remove') $f->removeModule('change-value');
                    elseif ($change === 'unsubscribe') $remove();
                    else $f->close();
                }
                return $options;
            }]],
        ]);
        if ($change !== 'add') $remove = $f->addModule($module);
        self::assertSame(1, $f->getVariable('root'));
        self::assertSame($change === 'close' ? 1 : 2, $reads);
        $f->close();
    }

    public static function moduleChanges(): array
    {
        return [['add'], ['remove'], ['unsubscribe'], ['close']];
    }
}
