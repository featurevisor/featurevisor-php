<?php

namespace Featurevisor\Tests;

use Featurevisor\EvaluationSession;
use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;
use PHPUnit\Framework\TestCase;

/**
 * The evaluation contract: every evaluation runs beforeEvaluation, the evaluation,
 * afterEvaluation and observeEvaluation once each. These hold what no fixture carries.
 */
final class EvaluationContractTest extends TestCase
{
    /** @var array<int, string> */
    private array $diagnostics = [];
    /** @var array<string, callable>|null */
    private ?array $api = null;

    /** @return array<string, mixed> */
    private static function datafile(string $revision = '1'): array
    {
        $everyone = ['key' => 'everyone', 'conditions' => '*', 'percentage' => 100000];
        return [
            'schemaVersion' => '4',
            'revision' => $revision,
            'segments' => [],
            'features' => [
                'paid' => ['hash' => 'f1', 'bucketBy' => 'userId', 'traffic' => [$everyone]],
                'plain' => [
                    'hash' => 'f2',
                    'bucketBy' => 'userId',
                    'variations' => [['value' => 'control'], ['value' => 'treatment']],
                    'variablesSchema' => ['limit' => ['type' => 'integer', 'defaultValue' => 5]],
                    'traffic' => [$everyone],
                ],
                'checkout' => ['hash' => 'f3', 'bucketBy' => 'userId', 'traffic' => [['key' => 'paying', 'conditions' => [['feature' => 'paid']], 'percentage' => 100000]]],
                'beta' => ['hash' => 'f4', 'bucketBy' => 'userId', 'traffic' => [[
                    'key' => 'light',
                    'conditions' => [['variable' => 'theme', 'operator' => 'equals', 'value' => 'light']],
                    'percentage' => 100000,
                ]]],
                'loop' => ['hash' => 'f5', 'bucketBy' => 'userId', 'traffic' => [['key' => 'self', 'conditions' => [['feature' => 'loop']], 'percentage' => 100000]]],
            ],
            'variables' => ['theme' => ['type' => 'string', 'defaultValue' => 'light']],
            'tests' => ['first' => ['value' => $revision]],
        ];
    }

    /**
     * An instance with the modules given, then one that reaches the module API.
     *
     * @param array<int, array<string, mixed>> $modules
     */
    private function create(array $modules = [], array $context = ['userId' => 'user-1', 'user' => ['country' => 'nl']]): Featurevisor
    {
        $this->diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => self::datafile(),
            'logLevel' => 'error',
            'context' => $context,
            'onDiagnostic' => function (array $diagnostic): void { $this->diagnostics[] = $diagnostic['code']; },
        ]);
        foreach ($modules as $module) self::assertNotNull($f->addModule($module));
        $f->addModule(['name' => '@featurevisor/test', 'setup' => function (array $api): void { $this->api = $api; }]);
        return $f;
    }

    /**
     * A module that records what it observes as "type key reason source".
     *
     * @param array<int, string> $seen
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function observer(array &$seen, array $extra = []): array
    {
        return $extra + [
            'name' => 'audit',
            'observeEvaluation' => static function (array $evaluation, array $options) use (&$seen): void {
                $seen[] = $evaluation['type'].' '.($evaluation['key'] ?? '-').' '.$evaluation['reason'].' '.$options['source'];
            },
        ];
    }

    /** @return array<int, string> */
    private function codes(string $code): array
    {
        return array_values(array_filter($this->diagnostics, static fn(string $one): bool => $one === $code));
    }

    public function testSeesEveryApplicationReadOnceWithItsKeyAndTheContextAfterBeforeEvaluation(): void
    {
        $seen = [];
        $regions = [];
        $f = $this->create([self::observer($seen, [
            'beforeEvaluation' => static function (array $options): array {
                $options['context'] = array_merge($options['context'], ['region' => 'eu']);
                return $options;
            },
            'observeEvaluation' => static function (array $evaluation, array $options) use (&$seen, &$regions): void {
                $seen[] = $evaluation['type'].' '.$evaluation['key'].' '.$evaluation['reason'].' '.$options['source'];
                $regions[] = $options['context']['region'] ?? null;
            },
        ])]);

        self::assertTrue($f->isEnabled('paid'));
        $f->getVariation('plain');
        self::assertSame(5, $f->getVariable('plain', 'limit'));
        self::assertSame('light', $f->getVariable('theme'));

        self::assertSame([
            'flag paid rule application',
            'variation plain no_match application',
            'variable plain variable_default application',
            'variable theme variable_default application',
        ], $seen);
        self::assertSame(['eu', 'eu', 'eu', 'eu'], $regions);
    }

    public function testSeesDependenciesAsTheirOwnEvaluationsBeforeTheOneThatAskedForThem(): void
    {
        $seen = [];
        $f = $this->create([self::observer($seen)]);

        self::assertTrue($f->isEnabled('checkout'));
        self::assertTrue($f->isEnabled('beta'));

        self::assertSame([
            'flag paid rule dependency',
            'flag checkout rule application',
            'variable theme variable_default dependency',
            'flag beta rule application',
        ], $seen);
    }

    /** @return array<string, array{0: mixed}> */
    public function hostValues(): array
    {
        return [
            'NaN' => [NAN],
            'an infinity' => [INF],
            'a negative infinity' => [-INF],
            'negative zero' => [-0.0],
            'a date' => [new \DateTimeImmutable('2026-12-09T00:00:00Z')],
            'a mutable date' => [new \DateTime('2026-12-09T00:00:00+01:00')],
            'an object' => [(object) ['plan' => 'pro', 'seats' => [1, 2.5]]],
            // Twice over, inside the memo's bound.
            'a list of 4000 numbers' => [range(1, 4000)],
        ];
    }

    /**
     * @dataProvider hostValues
     * @param mixed $value
     */
    public function testObservesADependencyReadTwiceOnceWhateverTheContextHolds($value): void
    {
        $seen = [];
        $this->create([self::observer($seen)]);
        $api = $this->api;
        self::assertNotNull($api);

        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first', 'context' => ['held' => $value, 'nested' => ['held' => $value]]], static fn(PackageEvaluationScope $scope): array => [
            'reason' => 'answered',
            'details' => [$scope->matchConditions([['feature' => 'paid']]), $scope->matchConditions([['feature' => 'paid']])],
        ]);

        self::assertSame([true, true], $evaluation['details']);
        self::assertSame(['flag paid rule dependency', 'test first answered application'], $seen);
    }

    public function testObservesADependencyReadTwiceOnceWithAnEnumInTheContext(): void
    {
        if (\PHP_VERSION_ID < 80100) self::markTestSkipped('Enums need PHP 8.1');
        if (!class_exists('Featurevisor\Tests\ContractPlan')) eval('namespace Featurevisor\Tests; enum ContractPlan { case Pro; }');
        $this->testObservesADependencyReadTwiceOnceWhateverTheContextHolds(constant('Featurevisor\Tests\ContractPlan::Pro'));
    }

    public function testTellsNegativeZeroNaNAndTheInfinitiesApartInTheMemo(): void
    {
        $session = new EvaluationSession();
        $key = new \ReflectionMethod(EvaluationSession::class, 'fingerprint');
        $key->setAccessible(true);
        $keys = [];
        foreach ([0.0, -0.0, NAN, INF, -INF, 0, 0.1 + 0.2, 0.3, '0', null, false] as $value) {
            $keys[] = $key->invoke($session, ['type' => 'flag', 'featureKey' => 'paid'], null, ['context' => ['value' => $value]], '');
        }
        self::assertNotContains(null, $keys);
        self::assertCount(count($keys), array_unique($keys));
        // A key such as "1" is the integer 1 in a PHP array, read alike by the conditions and the memo.
        self::assertSame(
            $key->invoke($session, ['type' => 'flag'], null, ['context' => ['1' => 'a', 'b' => 2]], ''),
            $key->invoke($session, ['type' => 'flag'], null, ['context' => [1 => 'a', 'b' => 2]], '')
        );
    }

    public function testNamesAContextOfPlainValuesByItsPositionSoAReadCostsNothingForItsSize(): void
    {
        $key = new \ReflectionMethod(EvaluationSession::class, 'fingerprint');
        $key->setAccessible(true);
        $contexts = new \ReflectionProperty(EvaluationSession::class, 'contexts');
        $contexts->setAccessible(true);
        $small = ['userId' => 'user-1'];
        $large = ['userId' => 'user-1', 'ids' => range(1, 4000)];
        $first = new EvaluationSession();
        $second = new EvaluationSession();

        $smallKey = $key->invoke($first, ['type' => 'flag'], null, ['context' => $small], '');
        $largeKey = $key->invoke($second, ['type' => 'flag'], null, ['context' => $large], '');
        // The key names the context, never reads it, so it is as long for 4,000 values as for one.
        self::assertSame(strlen($smallKey), strlen($largeKey));
        for ($read = 0; $read < 10; $read++) self::assertSame($largeKey, $key->invoke($second, ['type' => 'flag'], null, ['context' => $large], ''));
        self::assertCount(1, $contexts->getValue($second));

        // An object, which can change in place, or a float zero, which === takes for its other
        // sign, makes the key read the context instead.
        foreach ([['user' => (object) ['plan' => 'pro']], ['score' => 0.0], ['score' => -0.0]] as $context) {
            self::assertStringStartsWith('@', $key->invoke(new EvaluationSession(), ['type' => 'flag'], null, ['context' => $context], ''));
        }
    }

    public function testGivesUpTheMemoPastItsBoundRatherThanWalkingTheContext(): void
    {
        $session = new EvaluationSession();
        $key = new \ReflectionMethod(EvaluationSession::class, 'fingerprint');
        $key->setAccessible(true);
        $within = range(1, EvaluationSession::MEMO_VALUES_LIMIT - 10);
        self::assertNotNull($key->invoke($session, ['type' => 'flag'], null, ['context' => ['ids' => $within]], ''));
        self::assertNull($key->invoke($session, ['type' => 'flag'], null, ['context' => ['ids' => range(1, 400000)]], ''));
        self::assertNull($key->invoke($session, ['type' => 'flag'], null, ['context' => ['a' => $within, 'b' => $within]], ''));

        // Past the bound a dependency read twice is evaluated, and observed, twice, with the same answer.
        $seen = [];
        $this->create([self::observer($seen)]);
        $api = $this->api;
        self::assertNotNull($api);
        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first', 'context' => ['ids' => range(1, 20000)]], static fn(PackageEvaluationScope $scope): array => [
            'reason' => 'answered',
            'details' => [$scope->matchConditions([['feature' => 'paid']]), $scope->matchConditions([['feature' => 'paid']])],
        ]);
        self::assertSame([true, true], $evaluation['details']);
        self::assertSame(['flag paid rule dependency', 'flag paid rule dependency', 'test first answered application'], $seen);
    }

    public function testSeesTheBulkGettersReadsAsBulkAndAChildsOtherReadsAsApplication(): void
    {
        $seen = [];
        $f = $this->create([self::observer($seen)]);

        $f->getFeatureEvaluations([], ['paid']);
        $f->getVariableEvaluations([], ['theme']);
        $f->spawn(['userId' => 'user-2'])->isEnabled('paid');
        $f->spawn(['userId' => 'user-2'])->getFeatureEvaluations([], ['paid']);
        $f->spawn(['userId' => 'user-2'])->getVariableEvaluations([], ['theme']);

        self::assertSame([
            'flag paid rule bulk',
            'variable theme variable_default bulk',
            'flag paid rule application',
            'flag paid rule bulk',
            'variable theme variable_default bulk',
        ], $seen);
    }

    public function testSeesWhatAnObserverReadsDuringABulkReadAsApplication(): void
    {
        $seen = [];
        $state = (object) ['reading' => false];
        $f = null;
        $f = $this->create([[
            'name' => 'reader',
            'observeEvaluation' => static function (array $evaluation, array $options) use (&$seen, $state, &$f): void {
                $seen[] = $evaluation['type'].' '.$evaluation['key'].' '.$options['source'];
                // An observer that reads sees its own read, so it guards against reading again.
                if ($state->reading === true) return;
                $state->reading = true;
                $f->isEnabled('paid');
                $f->getVariable('theme');
                $state->reading = false;
            },
        ]]);

        $f->getFeatureEvaluations([], ['paid']);

        self::assertSame(['flag paid bulk', 'flag paid application', 'variable theme application'], $seen);
    }

    public function testSeesWhatABeforeEvaluationReadsDuringABulkReadAsApplication(): void
    {
        $seen = [];
        $f = null;
        $f = $this->create([self::observer($seen, [
            'beforeEvaluation' => static function (array $options) use (&$f): array {
                if (($options['featureKey'] ?? null) === 'plain') $f->getVariable('theme');
                return $options;
            },
        ])]);

        $f->getFeatureEvaluations([], ['plain']);

        self::assertSame([
            'variable theme variable_default application',
            'flag plain rule bulk',
            'variable theme variable_default application',
            'variation plain no_match bulk',
            'variable theme variable_default application',
            'variable plain variable_default bulk',
        ], $seen);
    }

    public function testReadsTheObserversWhenObservingBeginsSoOneRemovedDuringAfterEvaluationDoesNotObserve(): void
    {
        $calls = [];
        $f = null;
        $f = $this->create([
            ['name' => 'remover', 'afterEvaluation' => static function (array $evaluation) use (&$f): array {
                $f->removeModule('removed');
                return $evaluation;
            }],
            [
                'name' => 'removed',
                'close' => static function () use (&$calls): void { $calls[] = 'close'; },
                'observeEvaluation' => static function () use (&$calls): void { $calls[] = 'observe'; },
            ],
        ]);

        $f->isEnabled('paid');

        self::assertSame(['close'], $calls);
    }

    public function testAModuleAddedDuringBeforeEvaluationObservesThatEvaluation(): void
    {
        $seen = [];
        $f = null;
        $late = self::observer($seen, ['name' => 'late']);
        $f = $this->create([['name' => 'adder', 'beforeEvaluation' => static function (array $options) use (&$f, $late): array {
            static $added = false;
            if (!$added) {
                $added = true;
                $f->addModule($late);
            }
            return $options;
        }]]);

        $f->isEnabled('paid');

        self::assertSame(['flag paid rule application'], $seen);
    }

    public function testSeesWhatAfterEvaluationReturnedAndErrorsWhichAfterEvaluationNeverGets(): void
    {
        $after = [];
        $seen = [];
        $f = $this->create([[
            'name' => 'kill switch',
            'beforeEvaluation' => static function (array $options): array {
                if ($options['type'] === 'flag' && ($options['featureKey'] ?? null) === 'plain') throw new \RuntimeException('boom');
                return $options;
            },
            'afterEvaluation' => static function (array $evaluation) use (&$after): array {
                $after[] = $evaluation['type'].' '.$evaluation['key'];
                return $evaluation['type'] === 'flag' ? array_merge($evaluation, ['enabled' => false]) : $evaluation;
            },
            'observeEvaluation' => static function (array $evaluation, array $options) use (&$seen): void {
                $seen[] = [$evaluation['key'], $evaluation['reason'], $evaluation['enabled'] ?? null];
            },
        ]]);

        self::assertFalse($f->isEnabled('paid'));
        self::assertFalse($f->isEnabled('plain'));

        self::assertSame(['flag paid'], $after);
        self::assertSame([['paid', 'rule', false], ['plain', 'error', null]], $seen);
    }

    public function testIgnoresWhatAnObserverReturnsAndReportsOneThatThrowsOncePerModuleAndDatafile(): void
    {
        $seen = [];
        $f = null;
        $f = $this->create([
            ['name' => 'broken', 'observeEvaluation' => static function (array $evaluation) {
                if ($evaluation['key'] === 'paid') throw new \RuntimeException('observer failed');
                return array_merge($evaluation, ['enabled' => false]);
            }],
            self::observer($seen),
        ]);

        self::assertTrue($f->isEnabled('paid'));
        self::assertTrue($f->isEnabled('paid'));
        self::assertSame('light', $f->getVariable('theme'));
        // The observers after it still see every evaluation.
        self::assertSame(['flag paid rule application', 'flag paid rule application', 'variable theme variable_default application'], $seen);
        self::assertCount(1, $this->codes('module_observer_error'));

        // A read while the new datafile is announced fails for the new datafile, and is not forgotten.
        $f->on('datafile_set', static function () use (&$f): void { $f->isEnabled('paid'); });
        $f->setDatafile(self::datafile('2'), true);
        $f->isEnabled('paid');
        self::assertCount(2, $this->codes('module_observer_error'));
    }

    public function testCatchesErrorsAsWellAsExceptionsInEveryPhase(): void
    {
        foreach (['beforeEvaluation', 'bucketKey', 'afterEvaluation', 'observeEvaluation'] as $phase) {
            $seen = [];
            $module = self::observer($seen);
            $module[$phase === 'observeEvaluation' ? 'observeEvaluation' : $phase] = static function () {
                // An Error, as a TypeError or a failed intdiv throws, rather than an Exception.
                return intdiv(1, 0);
            };
            $f = $this->create($phase === 'observeEvaluation' ? [$module, self::observer($seen, ['name' => 'second'])] : [$module]);

            self::assertSame($phase === 'observeEvaluation', $f->isEnabled('paid'), $phase);
            // A global variable never buckets.
            self::assertSame(in_array($phase, ['observeEvaluation', 'bucketKey'], true) ? 'light' : null, $f->getVariable('theme'), $phase);
            self::assertSame(
                $phase === 'observeEvaluation' ? ['module_observer_error'] : ($phase === 'bucketKey' ? ['evaluation_error'] : ['evaluation_error', 'evaluation_error']),
                $this->diagnostics,
                $phase
            );
        }
    }

    public function testAnAfterEvaluationThatReturnsNothingFailsTheEvaluationAGettersAndAPackagesAlike(): void
    {
        $seen = [];
        $f = $this->create([
            ['name' => 'forgetful', 'afterEvaluation' => static function () { return null; }],
            self::observer($seen),
        ]);
        $api = $this->api;
        self::assertNotNull($api);

        $flag = $f->evaluateFlag('paid');
        self::assertSame(['paid', 'paid', 'error'], [$flag['key'], $flag['featureKey'], $flag['reason']]);
        self::assertStringContainsString('forgetful returned no evaluation', $flag['error']->getMessage());
        self::assertNull($f->getVariable('theme'));
        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], static fn(): array => ['reason' => 'answered', 'details' => []]);
        self::assertSame(['test', 'first', 'error'], [$evaluation['type'], $evaluation['key'], $evaluation['reason']]);
        self::assertStringContainsString('forgetful returned no evaluation', $evaluation['error']->getMessage());

        self::assertCount(3, $this->codes('evaluation_error'));
        self::assertSame(['flag paid error application', 'variable theme error application', 'test first error application'], $seen);
    }

    public function testABeforeEvaluationThatReturnsNoOptionsFailsTheEvaluationOnEveryPath(): void
    {
        $seen = [];
        $f = $this->create([
            ['name' => 'careless', 'beforeEvaluation' => static function () { return 'options'; }],
            self::observer($seen),
        ]);
        $api = $this->api;
        self::assertNotNull($api);

        $flag = $f->evaluateFlag('paid');
        self::assertSame(['paid', 'error'], [$flag['key'], $flag['reason']]);
        self::assertStringContainsString('careless returned no options', $flag['error']->getMessage());
        self::assertNull($f->getVariable('theme'));
        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], static fn(): array => ['reason' => 'answered']);
        self::assertSame('error', $evaluation['reason']);
        self::assertStringContainsString('careless returned no options', $evaluation['error']->getMessage());
        // read reports it and reads on with the options from before the modules.
        self::assertTrue($api['read'](['type' => 'test', 'key' => 'first'], static fn(PackageEvaluationScope $scope): bool => $scope->matchConditions('*')));

        self::assertCount(4, $this->codes('evaluation_error'));
        self::assertSame(['flag paid error application', 'variable theme error application', 'test first error application'], $seen);

        // Nothing at all, as a hook that forgets to return gives.
        $this->create([['name' => 'forgetful', 'beforeEvaluation' => static function (array $options): void {}]]);
        self::assertSame('error', $this->api['evaluate'](['type' => 'test', 'key' => 'first'], static fn(): array => ['reason' => 'answered'])['reason']);
    }

    public function testAnEvaluationThatFailsWhileEvaluatingKeepsItsDefaultAndReportsOnce(): void
    {
        $after = [];
        $f = $this->create([[
            'name' => 'broken bucket',
            'bucketKey' => static function (): string { throw new \RuntimeException('bucketKey failed'); },
            'afterEvaluation' => static function (array $evaluation) use (&$after): array {
                $after[] = $evaluation['type'];
                return $evaluation;
            },
        ]]);

        self::assertSame('fallback', $f->getVariation('plain', [], ['defaultVariationValue' => 'fallback']));
        self::assertSame(7, $f->getVariable('plain', 'limit', [], ['defaultVariableValue' => 7]));
        $evaluation = $f->evaluateVariable('plain', 'limit');
        self::assertSame(['plain', 'error'], [$evaluation['key'], $evaluation['reason']]);
        self::assertSame('bucketKey failed', $evaluation['error']->getMessage());

        self::assertSame([], $after);
        // One per read, though a variation and a variable read their flag first.
        self::assertCount(3, $this->codes('evaluation_error'));
    }

    public function testAFailedVariationOrVariableAnswersTheCallsDefaultWhateverFailedInTheDetailedGettersToo(): void
    {
        $f = $this->create([[
            'name' => 'failing',
            'beforeEvaluation' => static function (array $options): array {
                if ($options['type'] === 'variable' && empty($options['featureKey'])) throw new \RuntimeException('before failed');
                return $options;
            },
            'afterEvaluation' => static function (array $evaluation): array {
                if ($evaluation['type'] === 'variation' || ($evaluation['featureKey'] ?? null) === 'plain') throw new \RuntimeException('after failed');
                return $evaluation;
            },
        ]]);

        // afterEvaluation fails a feature's variation and variable, beforeEvaluation a global variable.
        $variation = $f->evaluateVariation('plain', [], ['defaultVariationValue' => 'fallback']);
        self::assertSame('error', $variation['reason']);
        self::assertSame('fallback', $variation['variationValue']);
        self::assertSame('fallback', $f->getVariation('plain', [], ['defaultVariationValue' => 'fallback']));
        self::assertNull($f->getVariation('plain'));

        $theme = $f->evaluateVariable('theme', [], ['defaultVariableValue' => 'dark']);
        self::assertSame('error', $theme['reason']);
        self::assertSame('dark', $theme['variableValue']);
        self::assertSame('dark', $f->getVariable('theme', [], ['defaultVariableValue' => 'dark']));
        self::assertNull($f->getVariable('theme'));

        $limit = $f->evaluateVariable('plain', 'limit', [], ['defaultVariableValue' => 3]);
        self::assertSame(['error', 3], [$limit['reason'], $limit['variableValue']]);
        self::assertSame(3, $f->getVariable('plain', 'limit', [], ['defaultVariableValue' => 3]));
        self::assertSame(3, $f->getVariableInteger('plain', 'limit', [], ['defaultVariableValue' => 3]));
        self::assertCount(9, $this->codes('evaluation_error'));
    }

    public function testSetsKeyOnEveryEvaluationTheRedirectedFeatureIncludedOnFailureToo(): void
    {
        $f = $this->create([[
            'name' => 'redirect',
            'beforeEvaluation' => static function (array $options): array {
                if ($options['type'] === 'flag' && ($options['featureKey'] ?? null) === 'old') $options['featureKey'] = 'paid';
                if ($options['type'] === 'flag' && ($options['featureKey'] ?? null) === 'gone') $options['featureKey'] = 'loop';
                return $options;
            },
        ]]);

        self::assertSame('paid', $f->evaluateFlag('paid')['key']);
        self::assertSame(['paid', 'paid'], [$f->evaluateFlag('old')['key'], $f->evaluateFlag('old')['featureKey']]);
        self::assertSame('plain', $f->evaluateVariable('plain', 'limit')['key']);
        self::assertSame('plain', $f->evaluateVariation('plain')['key']);
        self::assertSame('theme', $f->evaluateVariable('theme')['key']);
        self::assertArrayNotHasKey('featureKey', $f->evaluateVariable('theme'));
        $missing = $f->evaluateFlag('missing');
        self::assertSame(['missing', 'feature_not_found'], [$missing['key'], $missing['reason']]);
        // A failed evaluation is named as a successful one would be, after the redirect.
        $failed = $f->evaluateFlag('gone');
        self::assertSame(['loop', 'loop', 'error'], [$failed['key'], $failed['featureKey'], $failed['reason']]);
    }

    public function testFillsKeyInTheEvaluationsDiagnosticsCarry(): void
    {
        $evaluations = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => self::datafile(),
            'logLevel' => 'debug',
            'context' => ['userId' => 'user-1'],
            'onDiagnostic' => static function (array $diagnostic) use (&$evaluations): void {
                // Details without fields are an empty object.
                if (is_array($diagnostic['details']) && isset($diagnostic['details']['evaluation'])) $evaluations[] = $diagnostic['details']['evaluation'];
            },
        ]);
        $evaluation = $f->evaluateFlag('paid');
        $f->isEnabled('missing');

        self::assertNotEmpty($evaluations);
        foreach ($evaluations as $one) self::assertArrayHasKey('key', $one);
        self::assertSame($evaluation['key'], $evaluations[0]['key']);
    }

    public function testHoldsNoReferenceFromAModuleToItsInstancesSoAnUnclosedInstanceIsCollected(): void
    {
        $seen = [];
        $module = self::observer($seen, ['afterEvaluation' => static fn(array $evaluation): array => $evaluation]);
        $f = Featurevisor::createFeaturevisor(['datafile' => self::datafile(), 'logLevel' => 'fatal', 'context' => ['userId' => 'user-1']]);
        $f->addModule($module);
        $f->isEnabled('paid');
        $reference = \WeakReference::create($f);
        unset($f);
        gc_collect_cycles();

        self::assertNull($reference->get());
        // The module lives on and can be added to another instance.
        $g = Featurevisor::createFeaturevisor(['datafile' => self::datafile(), 'logLevel' => 'fatal', 'context' => ['userId' => 'user-1']]);
        $g->addModule($module);
        $g->isEnabled('paid');
        self::assertSame(['flag paid rule application', 'flag paid rule application'], $seen);
    }

    public function testEvaluateAnswersThroughEveryPhaseWithAnEvaluationBuiltFromTheAnswer(): void
    {
        $calls = [];
        $observed = [];
        $this->create([[
            'name' => 'phases',
            'beforeEvaluation' => static function (array $options) use (&$calls): array {
                $calls[] = 'before '.$options['type'];
                $options['context'] = array_merge($options['context'], ['region' => 'eu']);
                return $options;
            },
            'afterEvaluation' => static function (array $evaluation) use (&$calls): array {
                $calls[] = 'after '.$evaluation['type'];
                return $evaluation['type'] === 'test' ? array_merge($evaluation, ['reason' => 'answered']) : $evaluation;
            },
            'observeEvaluation' => static function (array $evaluation, array $options) use (&$calls, &$observed): void {
                $calls[] = 'observe '.$evaluation['type'];
                $observed[] = [$evaluation, $options['source'], $options['context']['region'], $options['context']['plan']];
            },
        ]]);
        $api = $this->api;
        self::assertNotNull($api);

        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first', 'context' => ['plan' => 'pro']], static function (PackageEvaluationScope $scope) use (&$calls): array {
            $calls[] = 'callback';
            return ['reason' => 'answered', 'details' => ['value' => [$scope->getContext()['region'], $scope->getContext()['plan'], $scope->matchConditions('*')]]];
        });

        self::assertSame(['type' => 'test', 'key' => 'first', 'reason' => 'answered', 'details' => ['value' => ['eu', 'pro', true]]], $evaluation);
        self::assertSame(['before test', 'callback', 'after test', 'observe test'], $calls);
        self::assertSame([[$evaluation, 'application', 'eu', 'pro']], $observed);
    }

    public function testEvaluateNamesTheEvaluationByTheRequestWhateverOptionsAModuleReturns(): void
    {
        $seen = [];
        $this->create([self::observer($seen, ['beforeEvaluation' => static function (array $options): array {
            if (($options['type'] ?? null) === 'test') return ['type' => 'other', 'key' => 'renamed', 'context' => $options['context']];
            return $options;
        }])]);
        $api = $this->api;
        self::assertNotNull($api);

        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], static fn(): array => ['reason' => 'answered']);

        self::assertSame(['type' => 'test', 'key' => 'first', 'reason' => 'answered'], $evaluation);
        self::assertSame(['test first answered application'], $seen);
    }

    public function testAFailedDependencyFailsTheAnswerOnceEvenWhenTheCallbackCatchesIt(): void
    {
        $seen = [];
        $later = [];
        $this->create([self::observer($seen)]);
        $api = $this->api;
        self::assertNotNull($api);

        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], static function (PackageEvaluationScope $scope) use (&$later): array {
            try {
                $scope->matchConditions([['feature' => 'loop']]);
            } catch (\Throwable $error) {
                // A package that catches broadly cannot answer in part.
            }
            try {
                $scope->matchConditions('*');
            } catch (\Throwable $error) {
                $later[] = $error->getMessage();
            }
            return ['reason' => 'answered'];
        });

        self::assertSame(['test', 'first', 'error'], [$evaluation['type'], $evaluation['key'], $evaluation['reason']]);
        self::assertStringContainsString('Circular', $evaluation['error']->getMessage());
        self::assertSame([$evaluation['error']->getMessage()], $later);
        self::assertCount(1, $this->codes('evaluation_error'));
        self::assertSame(['test first error application'], $seen);
    }

    public function testAnExceptionInTheCallbackInBeforeEvaluationOrInAfterEvaluationAnswersErrorObserved(): void
    {
        $seen = [];
        $state = (object) ['failIn' => ''];
        $this->create([self::observer($seen, [
            'beforeEvaluation' => static function (array $options) use ($state): array {
                if ($state->failIn === 'before') throw new \RuntimeException('before failed');
                return $options;
            },
            'afterEvaluation' => static function (array $evaluation) use ($state): array {
                if ($state->failIn === 'after') throw new \RuntimeException('after failed');
                return $evaluation;
            },
        ])]);
        $api = $this->api;
        self::assertNotNull($api);

        $answers = [];
        foreach (['callback', 'before', 'after'] as $phase) {
            $state->failIn = $phase;
            $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], static function () use ($phase): array {
                if ($phase === 'callback') throw new \Error('callback failed');
                return ['reason' => 'answered'];
            });
            $answers[] = [$evaluation['reason'], $evaluation['error']->getMessage()];
        }

        self::assertSame([['error', 'callback failed'], ['error', 'before failed'], ['error', 'after failed']], $answers);
        self::assertCount(3, $this->codes('evaluation_error'));
        self::assertSame(['test first error application', 'test first error application', 'test first error application'], $seen);
    }

    public function testEvaluateAnswersErrorWhenTheCallbackAnswersNoReasonAsOneWrittenForReadWould(): void
    {
        $seen = [];
        $this->create([self::observer($seen)]);
        $api = $this->api;
        self::assertNotNull($api);

        foreach ([static fn(PackageEvaluationScope $scope): bool => $scope->matchConditions('*'), static fn(): array => ['details' => []], static fn(): array => ['reason' => 1]] as $callback) {
            $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], $callback);
            self::assertSame('error', $evaluation['reason']);
            self::assertInstanceOf(\TypeError::class, $evaluation['error']);
            self::assertStringContainsString('use read', $evaluation['error']->getMessage());
        }
        self::assertCount(3, $this->codes('evaluation_error'));
        self::assertSame(['test first error application', 'test first error application', 'test first error application'], $seen);
    }

    public function testEvaluateTreatsAnAnsweredErrorAsAThrownOne(): void
    {
        $seen = [];
        $after = [];
        $this->create([self::observer($seen, ['afterEvaluation' => static function (array $evaluation) use (&$after): array {
            $after[] = $evaluation['reason'];
            return $evaluation;
        }])]);
        $api = $this->api;
        self::assertNotNull($api);

        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], static fn(): array => ['reason' => 'error', 'details' => []]);

        self::assertSame(['test', 'first', 'error'], [$evaluation['type'], $evaluation['key'], $evaluation['reason']]);
        self::assertStringContainsString('Throw the error instead', $evaluation['error']->getMessage());
        self::assertCount(1, $this->codes('evaluation_error'));
        self::assertSame([], $after);
        self::assertSame(['test first error application'], $seen);
    }

    public function testAPackagesFailureReachesItsOwnModulesDiagnosticSubscriptionToo(): void
    {
        $own = [];
        $api = null;
        $f = Featurevisor::createFeaturevisor(['datafile' => self::datafile(), 'logLevel' => 'fatal', 'context' => ['userId' => 'user-1']]);
        $f->addModule(['name' => 'package', 'setup' => static function (array $moduleApi) use (&$api, &$own): void {
            $api = $moduleApi;
            $moduleApi['onDiagnostic'](static function (array $diagnostic) use (&$own): void { $own[] = $diagnostic['code']; }, ['logLevel' => 'error']);
        }]);
        self::assertIsArray($api);

        $api['evaluate'](['type' => 'test', 'key' => 'first'], static function (): array { throw new \RuntimeException('failed'); });
        self::assertFalse($api['read'](['type' => 'test', 'key' => 'first'], static fn(PackageEvaluationScope $scope): bool => $scope->matchConditions([['feature' => 'loop']])));
        self::assertFalse($api['matchConditions']([['feature' => 'loop']], [], ['type' => 'test', 'key' => 'first']));

        self::assertSame(['evaluation_error', 'evaluation_error', 'evaluation_error'], $own);
    }

    public function testReadReturnsTheCallbacksResultAsReleasedWithNoAfterEvaluationAndNothingObserved(): void
    {
        $calls = [];
        $this->create([[
            'name' => 'audit',
            'afterEvaluation' => static function (array $evaluation) use (&$calls): array {
                $calls[] = 'after';
                return $evaluation;
            },
            'observeEvaluation' => static function () use (&$calls): void { $calls[] = 'observe'; },
        ]]);
        $api = $this->api;
        self::assertNotNull($api);

        $result = $api['read'](['type' => 'schema', 'key' => 'signUp', 'context' => ['region' => 'eu']], static fn(PackageEvaluationScope $scope): array => [
            'matched' => $scope->matchConditions('*'),
            'region' => $scope->getContext()['region'],
        ]);

        self::assertSame(['matched' => true, 'region' => 'eu'], $result);
        self::assertSame([], $calls);
    }

    public function testReadFailsOnlyTheConditionThatFailedWithOneEvaluationError(): void
    {
        $this->create();
        $api = $this->api;
        self::assertNotNull($api);

        $result = $api['read'](['type' => 'test', 'key' => 'first'], static fn(PackageEvaluationScope $scope): array => [
            $scope->matchConditions([['feature' => 'loop']]),
            $scope->matchConditions('*'),
        ]);

        self::assertSame([false, true], $result);
        self::assertCount(1, $this->codes('evaluation_error'));
    }

    public function testAnEvaluationAModuleReturnsNewWithoutAKeyKeepsTheKeyBeforeAnythingObservesIt(): void
    {
        $keys = [];
        $f = $this->create([[
            'name' => 'rebuilder',
            'afterEvaluation' => static function (array $evaluation): array {
                unset($evaluation['key']);
                return $evaluation;
            },
            'observeEvaluation' => static function (array $evaluation) use (&$keys): void { $keys[] = $evaluation['key'] ?? null; },
        ]]);
        $api = $this->api;
        self::assertNotNull($api);

        self::assertSame('paid', $f->evaluateFlag('paid')['key'] ?? null);
        self::assertSame('theme', $f->evaluateVariable('theme')['key'] ?? null);
        self::assertSame('first', $api['evaluate'](['type' => 'test', 'key' => 'first'], static fn(): array => ['reason' => 'answered'])['key'] ?? null);
        self::assertSame(['paid', 'theme', 'first'], $keys);
    }

    public function testAModuleThatLeavesAContextThatIsNotAnArrayFailsTheEvaluationOnce(): void
    {
        $seen = [];
        $f = $this->create([self::observer($seen, ['beforeEvaluation' => static function (array $options): array {
            $options['context'] = 'not a context';
            return $options;
        }])]);

        $evaluation = $f->evaluateFlag('paid');

        self::assertSame(['paid', 'error'], [$evaluation['key'], $evaluation['reason']]);
        self::assertSame(['evaluation_error'], $this->diagnostics);
        self::assertSame(['flag paid error application'], $seen);
    }

    public function testAnObserverAddedDuringABulkReadSeesTheRestOfItAsBulk(): void
    {
        $seen = [];
        $f = null;
        $late = self::observer($seen, ['name' => 'late']);
        $f = $this->create([['name' => 'adder', 'beforeEvaluation' => static function (array $options) use (&$f, $late): array {
            static $added = false;
            if (!$added) {
                $added = true;
                $f->addModule($late);
            }
            return $options;
        }]]);

        $f->getFeatureEvaluations([], ['paid', 'checkout']);
        $f->getVariableEvaluations([], ['theme']);

        self::assertSame([
            'flag paid rule bulk',
            'flag paid rule dependency',
            'flag checkout rule bulk',
            'variable theme variable_default bulk',
        ], $seen);
    }

    public function testForgetsAnObserverThatThrewOnceItsModuleIsRemoved(): void
    {
        $broken = ['id' => 'broken', 'name' => 'broken', 'observeEvaluation' => static function (): void {
            throw new \RuntimeException('observer failed');
        }];
        $f = $this->create();
        $remove = $f->addModule($broken);
        self::assertNotNull($remove);
        $f->isEnabled('paid');
        $remove();
        $failures = new \ReflectionProperty(\Featurevisor\ModulesManager::class, 'failedObservers');
        $failures->setAccessible(true);
        $manager = new \ReflectionProperty(Featurevisor::class, 'modulesManager');
        $manager->setAccessible(true);
        self::assertSame([], $failures->getValue($manager->getValue($f)));

        // Added again for the same datafile, it is reported again.
        $f->addModule($broken);
        $f->isEnabled('paid');
        self::assertCount(2, $this->codes('module_observer_error'));

        $f->close();
        self::assertSame([], $failures->getValue($manager->getValue($f)));
    }

    public function testHoldsAModulesNameWhileItsSetupRunsSoNothingAddedMeanwhileCanTakeIt(): void
    {
        $setups = [];
        $f = null;
        $f = $this->create();
        $f->addModule(['name' => 'only', 'setup' => static function () use (&$setups, &$f): void {
            $setups[] = 'first';
            $f->addModule(['name' => 'only', 'setup' => static function () use (&$setups): void { $setups[] = 'second'; }]);
        }]);

        self::assertSame(['first'], $setups);
        self::assertSame(['duplicate_module'], $this->diagnostics);
    }

    public function testAModuleCopiesAnEvaluationWholeThePackagesReasonTextIncluded(): void
    {
        $this->create([['name' => 'copier', 'afterEvaluation' => static function (array $evaluation): array {
            $copy = [];
            foreach ($evaluation as $field => $value) $copy[$field] = $value;
            return $copy;
        }]]);
        $api = $this->api;
        self::assertNotNull($api);

        $evaluation = $api['evaluate'](['type' => 'test', 'key' => 'first'], static fn(): array => ['reason' => 'answered', 'details' => ['value' => 1]]);

        self::assertSame(['type' => 'test', 'key' => 'first', 'reason' => 'answered', 'details' => ['value' => 1]], $evaluation);
    }
}
