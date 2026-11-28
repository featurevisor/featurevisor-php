<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;
use PHPUnit\Framework\TestCase;

/** matchConditions on the module API, as the JavaScript SDK's moduleConditions.spec.ts pins it. */
final class ModuleConditionsTest extends TestCase
{
    /** @var array<int, string> */
    private array $diagnostics = [];

    /** @param array<int, array<string, mixed>> $modules @return array<string, callable> */
    private function api(array $modules = []): array
    {
        $f = Featurevisor::createFeaturevisor([
            'datafile' => [
                'schemaVersion' => '4',
                'revision' => '1',
                'segments' => [
                    'dutch' => ['hash' => 'd1', 'conditions' => [['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']]],
                    'payingDutch' => ['hash' => 'p1', 'conditions' => ['and' => ['dutch', ['feature' => 'paid']]]],
                ],
                'features' => ['paid' => ['hash' => 'f1', 'bucketBy' => 'userId', 'traffic' => [['key' => 'everyone', 'conditions' => '*', 'percentage' => 100000]]]],
                'variables' => [],
            ],
            'logLevel' => 'error',
            'context' => ['country' => 'nl'],
            'onDiagnostic' => function (array $diagnostic): void { $this->diagnostics[] = $diagnostic['code']; },
        ]);
        foreach ($modules as $module) $f->addModule($module);
        $api = null;
        $f->addModule(['name' => '@featurevisor/schemas', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        return $api;
    }

    public function testAnswersAttributesSegmentsAndFeatureLeavesWithTheEngine(): void
    {
        $match = $this->api()['matchConditions'];
        self::assertTrue($match('*'));
        self::assertTrue($match([['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']]));
        self::assertFalse($match('dutch', ['country' => 'de']));
        self::assertTrue($match('payingDutch'));
        self::assertFalse($match(['not' => [['feature' => 'paid']]]));
        // Conditions as JSON text, as Core writes them by default, and as decoded JSON objects.
        self::assertTrue($match('["dutch"]'));
        self::assertTrue($match(json_decode('{"and":[{"attribute":"country","operator":"equals","value":"nl"},{"feature":"paid"}]}')));
        self::assertSame([], $this->diagnostics);
    }

    public function testReadsLeavesOnlyThePackageKnowsThroughItsReaders(): void
    {
        $match = $this->api()['matchConditions'];
        $value = ['accountType' => 'business', 'password' => 'a', 'confirm' => 'a', 'nothing' => null];
        $readers = ['readers' => ['input' => function (string $path) use (&$value) {
            return array_key_exists($path, $value) ? $value[$path] : Conditions::missingValue();
        }]];
        self::assertTrue($match(['and' => ['dutch', ['input' => 'accountType', 'operator' => 'equals', 'value' => 'business']]], [], $readers));
        $same = ['input' => 'confirm', 'operator' => 'equals', 'valueFrom' => ['input' => 'password']];
        self::assertTrue($match($same, [], $readers));
        $value['confirm'] = 'b';
        self::assertFalse($match($same, [], $readers));
        // value is always a value, even an object naming a reader.
        $value['confirm'] = 'a';
        self::assertFalse($match(['input' => 'confirm', 'operator' => 'equals', 'value' => ['input' => 'password']], [], $readers));
        // A pattern read from a value never runs, nor a source no reader answers.
        self::assertFalse($match(['input' => 'confirm', 'operator' => 'matches', 'valueFrom' => ['input' => 'password']], [], $readers));
        self::assertFalse($match(['input' => 'confirm', 'operator' => 'equals', 'valueFrom' => ['attribute' => 'country']], [], $readers));
        // Without a reader for its kind, a leaf does not match.
        self::assertFalse($match(['input' => 'accountType', 'operator' => 'equals', 'value' => 'business']));
        // Absent differs from null.
        self::assertTrue($match(['input' => 'missing', 'operator' => 'notExists'], [], $readers));
        self::assertFalse($match(['input' => 'missing', 'operator' => 'isNull'], [], $readers));
        self::assertTrue($match(['input' => 'nothing', 'operator' => 'isNull'], [], $readers));
        // An absent source equals nothing, not even null.
        self::assertFalse($match(['input' => 'nothing', 'operator' => 'equals', 'valueFrom' => ['input' => 'missing']], [], $readers));
        // Without a value to compare, JavaScript compares with undefined, which only an absent read equals.
        self::assertTrue($match(['input' => 'missing', 'operator' => 'equals'], [], $readers));
        self::assertFalse($match(['input' => 'nothing', 'operator' => 'equals'], [], $readers));
        self::assertTrue($match(['input' => 'nothing', 'operator' => 'notEquals'], [], $readers));
    }

    public function testGivesFeatureLeavesToModulesAsDependenciesOfThePackagesEntry(): void
    {
        $seen = [];
        $observer = ['name' => 'observer', 'afterEvaluation' => function (array $evaluation, array $options) use (&$seen): array {
            $seen[] = [$evaluation['featureKey'], $options['dependencyOf'] ?? null];
            return $evaluation;
        }];
        $api = $this->api([$observer]);
        self::assertTrue($api['matchConditions']([['feature' => 'paid']], [], ['type' => 'schema', 'key' => 'signUp']));
        self::assertSame([['paid', ['type' => 'schema', 'key' => 'signUp']]], $seen);
    }

    public function testEvaluatesTheEntryWithTheModulesAGetterRunsAndAnswersInOneSession(): void
    {
        $before = [];
        $after = [];
        $api = $this->api([[
            'name' => 'geo',
            'beforeEvaluation' => static function (array $options) use (&$before): array {
                if (isset($options['key'])) $before[] = [$options['type'], $options['key'], $options['context']['country'] ?? null];
                // A module that adds context, as one reading a request's country would.
                $options['context'] = array_merge($options['context'], ['country' => 'nl']);
                return $options;
            },
            'afterEvaluation' => static function (array $evaluation, array $options) use (&$after): array {
                $after[] = [$evaluation['featureKey'], $options['dependencyOf'] ?? null];
                return $evaluation;
            },
        ]]);

        $result = $api['evaluate'](['type' => 'schema', 'key' => 'signUp', 'context' => ['country' => 'de']], static fn(PackageEvaluationScope $scope): array => [
            'country' => $scope->getContext()['country'],
            'dutch' => $scope->matchConditions('dutch'),
            'paid' => $scope->matchConditions([['feature' => 'paid']]),
            'payingDutch' => $scope->matchConditions('payingDutch'),
        ]);

        self::assertSame(['country' => 'nl', 'dutch' => true, 'paid' => true, 'payingDutch' => true], $result);
        self::assertSame([['schema', 'signUp', 'de']], $before);
        // The feature is read once in the evaluation's session, for the entry.
        self::assertSame([['paid', ['type' => 'schema', 'key' => 'signUp']]], $after);
    }

    public function testReportsEvaluationErrorForAConditionThatCannotBeAnswered(): void
    {
        $api = $this->api();
        $broken = ['readers' => ['input' => function (string $path) { throw new \RuntimeException('broken reader'); }]];
        self::assertFalse($api['matchConditions'](['input' => 'x', 'operator' => 'equals', 'value' => 1], [], $broken));
        self::assertSame(['evaluation_error'], $this->diagnostics);
    }

    public function testReportsJsonTextThatDoesNotParseOnEveryCall(): void
    {
        $match = $this->api()['matchConditions'];
        self::assertFalse($match('{"attribute":'));
        self::assertFalse($match('{"attribute":'));
        self::assertSame(['conditions_parse_error', 'conditions_parse_error'], $this->diagnostics);
    }
}
