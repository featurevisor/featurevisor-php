<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\EvaluationSession;
use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

/** Comparisons whose other side is read through valueFrom. */
final class ValueFromTest extends TestCase
{
    /** @param mixed $rule @return array<string, mixed> */
    private static function flag($rule): array
    {
        return ['bucketBy' => 'userId', 'traffic' => [
            ['key' => 'subject', 'conditions' => $rule, 'percentage' => 100000],
            ['key' => 'fallback', 'conditions' => '*', 'percentage' => 0],
        ]];
    }

    /**
     * A datafile with a global variable `limit` of 100, and a feature `off`, never
     * enabled, whose variable `limit` has no value.
     *
     * @param array<string, mixed> $features
     * @return array<string, mixed>
     */
    private static function datafile(array $features): array
    {
        return ['schemaVersion' => '4', 'revision' => '1', 'segments' => [], 'features' => array_merge([
            'off' => ['bucketBy' => 'userId', 'traffic' => [['key' => 'nobody', 'conditions' => '*', 'percentage' => 0]],
                'variablesSchema' => ['limit' => ['type' => 'integer']]],
        ], $features), 'variables' => [
            'limit' => ['type' => 'integer', 'defaultValue' => 100],
            'settings' => ['type' => 'object', 'defaultValue' => ['limits' => ['cart' => 50]]],
        ]];
    }

    /**
     * An instance counting the evaluations of each variable by key.
     *
     * @param array<string, mixed> $datafile
     * @param array<string, int> $counts
     */
    private static function counting(array $datafile, array &$counts): Featurevisor
    {
        return Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'warn', 'modules' => [[
            'name' => 'count',
            'beforeEvaluation' => static function (array $options) use (&$counts): array {
                if (($options['type'] ?? null) === 'variable') {
                    $key = ($options['featureKey'] ?? '').'.'.$options['variableKey'];
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
                return $options;
            },
        ]]]);
    }

    public function testTwoComparisonsReadingAVariableWithNoValueEvaluateItOnce(): void
    {
        $counts = [];
        $f = self::counting(self::datafile(['subject' => self::flag([
            ['attribute' => 'total', 'operator' => 'notEquals', 'valueFrom' => ['feature' => 'off', 'variable' => 'limit']],
            ['attribute' => 'total', 'operator' => 'notIn', 'valueFrom' => ['feature' => 'off', 'variable' => 'limit']],
            // A literal reads it as null, from the same evaluation.
            ['variable' => 'limit', 'feature' => 'off', 'operator' => 'isNull'],
        ])]), $counts);
        self::assertTrue($f->isEnabled('subject', ['total' => 10, 'userId' => 'user-1']));
        self::assertSame(['off.limit' => 1], $counts);
        self::assertTrue($f->isEnabled('subject', ['total' => 10, 'userId' => 'user-1']));
        self::assertSame(['off.limit' => 2], $counts);
    }

    public function testTheGetterMemoKeepsAVariableWithNoValue(): void
    {
        $session = new EvaluationSession();
        $session->run(['type' => 'flag', 'featureKey' => 'subject'], false, function () use ($session): array {
            $options = ['type' => 'variable', 'featureKey' => 'off', 'variableKey' => 'limit', 'context' => [], 'dependencyPurpose' => 'condition'];
            $reads = 0;
            $getValue = static function () use (&$reads) {
                $reads++;
                return Conditions::missingValue();
            };
            self::assertSame(Conditions::missingValue(), $session->memoizeGetter($options, $getValue));
            self::assertSame(Conditions::missingValue(), $session->memoizeGetter($options, $getValue));
            self::assertSame(1, $reads);
            return ['type' => 'flag'];
        });
    }

    public function testTheOtherSideIsNotReadWhenTheLeftSideIsMissing(): void
    {
        $counts = [];
        $f = self::counting(self::datafile(['subject' => self::flag(
            ['attribute' => 'total', 'operator' => 'notEquals', 'valueFrom' => ['variable' => 'limit']]
        )]), $counts);
        self::assertFalse($f->isEnabled('subject', ['userId' => 'user-1']));
        self::assertSame([], $counts);
        self::assertTrue($f->isEnabled('subject', ['total' => 10, 'userId' => 'user-1']));
        self::assertSame(['.limit' => 1], $counts);
    }

    public function testOperatorsThatTakeNoValueNeverCompareWithARead(): void
    {
        $context = ['total' => 10, 'items' => [], 'nothing' => null, 'userId' => 'user-1'];
        foreach (['exists', 'notExists', 'isNull', 'notNull', 'empty', 'notEmpty', 'matches', 'notMatches'] as $operator) {
            foreach ([['attribute' => 'total'], ['attribute' => 'missing'], ['variable' => 'limit']] as $source) {
                foreach (['total', 'items', 'nothing'] as $attribute) {
                    $f = Featurevisor::createFeaturevisor(['logLevel' => 'warn', 'datafile' => self::datafile(['subject' => self::flag(
                        ['attribute' => $attribute, 'operator' => $operator, 'valueFrom' => $source]
                    )])]);
                    self::assertFalse($f->isEnabled('subject', $context), "$attribute $operator ".json_encode($source));
                }
            }
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'warn', 'datafile' => self::datafile(['subject' => self::flag(
                ['variable' => 'limit', 'operator' => $operator, 'valueFrom' => ['attribute' => 'total']]
            )])]);
            self::assertFalse($f->isEnabled('subject', $context), "limit $operator");
        }
    }

    public function testAMissingSideIsNotNull(): void
    {
        $rule = static fn(string $operator): array => self::flag(['attribute' => 'left', 'operator' => $operator, 'valueFrom' => ['attribute' => 'other']]);
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'warn', 'datafile' => self::datafile([
            'equals' => $rule('equals'), 'notEquals' => $rule('notEquals'),
        ])]);
        self::assertTrue($f->isEnabled('equals', ['left' => null, 'other' => null, 'userId' => 'user-1']));
        self::assertFalse($f->isEnabled('equals', ['left' => null, 'userId' => 'user-1']));
        self::assertTrue($f->isEnabled('notEquals', ['left' => null, 'userId' => 'user-1']));
        self::assertFalse($f->isEnabled('notEquals', ['other' => null, 'userId' => 'user-1']));
    }

    public function testBothSidesReadIntoObjectsAndPaths(): void
    {
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'warn', 'datafile' => self::datafile([
            'cart' => self::flag(['attribute' => 'cart.total', 'operator' => 'greaterThan', 'valueFrom' => ['variable' => 'settings', 'path' => ['limits', 'cart']]]),
            'nested' => self::flag(['variable' => 'settings', 'path' => ['limits', 'cart'], 'operator' => 'lessThan', 'valueFrom' => ['attribute' => 'cart.total']]),
        ])]);
        self::assertTrue($f->isEnabled('cart', ['cart' => ['total' => 60], 'userId' => 'user-1']));
        self::assertTrue($f->isEnabled('cart', ['cart' => (object) ['total' => 60], 'userId' => 'user-1']));
        self::assertFalse($f->isEnabled('cart', ['cart' => ['total' => 40], 'userId' => 'user-1']));
        self::assertTrue($f->isEnabled('nested', ['cart' => ['total' => 60], 'userId' => 'user-1']));
        self::assertFalse($f->isEnabled('nested', ['cart' => [], 'userId' => 'user-1']));
    }

    public function testSegmentTestsCheckWhatValueFromReadsIsInTheDatafile(): void
    {
        require_once dirname(__DIR__).'/cli/Segments.php';
        $datafile = self::datafile([]);
        $segment = static fn(array $from): array => ['conditions' => [['attribute' => 'total', 'operator' => 'lessThan', 'valueFrom' => $from]]];
        \FeaturevisorCLI\Segments::preflight('cart', $datafile, ['cart' => $segment(['variable' => 'limit'])]);
        \FeaturevisorCLI\Segments::preflight('cart', $datafile, ['cart' => $segment(['feature' => 'off', 'variable' => 'limit'])]);
        foreach ([
            [['variable' => 'absent'], 'variable "absent" is absent'],
            [['feature' => 'absent', 'variable' => 'limit'], 'feature "absent" is absent'],
            [['feature' => 'off', 'variable' => 'absent'], 'variable "absent" is absent from feature "off"'],
        ] as [$from, $message]) {
            try {
                \FeaturevisorCLI\Segments::preflight('cart', $datafile, ['cart' => $segment($from)]);
                self::fail('A missing '.json_encode($from).' was accepted');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    public function testAnAttributeComparisonThatFailsReportsAndDoesNotMatch(): void
    {
        $diagnostics = [];
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'warn', 'datafile' => self::datafile([
            'subject' => self::flag(['attribute' => 'email', 'operator' => 'matches', 'value' => '(unclosed']),
        ]), 'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; }]);
        self::assertFalse($f->isEnabled('subject', ['email' => 'a@example.com', 'userId' => 'user-1']));
        self::assertSame(['condition_match_error'], array_column($diagnostics, 'code'));
        self::assertSame('warn', $diagnostics[0]['level']);
        self::assertSame(['condition', 'context'], array_keys($diagnostics[0]['details']));
    }

    public function testTheConditionMatcherComparesTwoAttributes(): void
    {
        $regex = static fn(string $pattern, string $flags): string => '~'.$pattern.'~';
        $condition = ['attribute' => 'shipping', 'operator' => 'notEquals', 'valueFrom' => ['attribute' => 'billing']];
        self::assertTrue(Conditions::allConditionsAreMatched($condition, ['shipping' => 'nl', 'billing' => 'de'], $regex));
        self::assertFalse(Conditions::allConditionsAreMatched($condition, ['shipping' => 'nl', 'billing' => 'nl'], $regex));
        self::assertTrue(Conditions::allConditionsAreMatched($condition, ['shipping' => 'nl'], $regex));
        self::assertFalse(Conditions::allConditionsAreMatched($condition, ['billing' => 'nl'], $regex));
        // Anything else on the other side needs the instance.
        self::assertFalse(Conditions::allConditionsAreMatched(['attribute' => 'a', 'operator' => 'notEquals', 'valueFrom' => ['variable' => 'v']], ['a' => 1], $regex));
    }

    public function testASchema2DatafileComparesTwoReads(): void
    {
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'warn', 'datafile' => [
            'schemaVersion' => '2', 'revision' => '1', 'segments' => [
                'abroad' => ['key' => 'abroad', 'conditions' => json_encode([['attribute' => 'shipping', 'operator' => 'notEquals', 'valueFrom' => ['attribute' => 'billing']]])],
            ],
            'features' => ['subject' => ['key' => 'subject', 'bucketBy' => 'userId', 'traffic' => [
                ['key' => 'abroad', 'segments' => 'abroad', 'percentage' => 100000, 'allocation' => []],
            ]]],
        ]]);
        self::assertTrue($f->isEnabled('subject', ['shipping' => 'nl', 'billing' => 'de', 'userId' => 'user-1']));
        self::assertFalse($f->isEnabled('subject', ['shipping' => 'nl', 'billing' => 'nl', 'userId' => 'user-1']));
    }
}
