<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use Featurevisor\PackageEvaluationScope;
use PHPUnit\Framework\TestCase;

/** What a package's evaluation reads as a condition's valueFrom does. */
final class PackageReadsTest extends TestCase
{
    private const DATAFILE = [
        'schemaVersion' => '4',
        'revision' => '1',
        'segments' => [],
        'features' => [
            'checkout' => [
                'bucketBy' => 'userId',
                'traffic' => [['key' => 'everyone', 'conditions' => '*', 'percentage' => 100000]],
                'variablesSchema' => ['limits' => ['type' => 'object', 'defaultValue' => ['rows' => 5]]],
            ],
        ],
        'variables' => [
            'limit' => [
                'type' => 'integer',
                'defaultValue' => 10,
                'overrides' => [
                    ['key' => 'nl', 'conditions' => [['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']], 'value' => 20],
                ],
            ],
            'list' => ['type' => 'object', 'defaultValue' => ['items' => ['a', 'b']]],
            'loop' => [
                'type' => 'integer',
                'defaultValue' => 1,
                'overrides' => [
                    ['key' => 'self', 'conditions' => [['variable' => 'loop', 'operator' => 'equals', 'value' => 1]], 'value' => 2],
                ],
            ],
        ],
    ];

    /** @return array{0: Featurevisor, 1: array<string, callable>, 2: \stdClass} */
    private function create(): array
    {
        $reported = (object) ['codes' => []];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => self::DATAFILE,
            'context' => ['userId' => 'user-1', 'country' => 'nl', 'account' => ['plan' => 'paid']],
            'logLevel' => 'error',
            'onDiagnostic' => static function (array $diagnostic) use ($reported): void { $reported->codes[] = $diagnostic['code']; },
        ]);
        $api = null;
        $f->addModule(['name' => 'package', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        return [$f, $api, $reported];
    }

    /**
     * @param array<string, callable> $api
     * @param array<string, mixed> $source
     * @param array<string, mixed> $context
     * @return mixed
     */
    private function read(array $api, array $source, array $context = [])
    {
        return $api['read'](['type' => 'schema', 'key' => 'signUp', 'context' => $context],
            static fn(PackageEvaluationScope $scope) => $scope->read($source));
    }

    public function testReadsAttributesAndVariables(): void
    {
        [, $api] = $this->create();
        $none = Conditions::missingValue();
        self::assertSame('nl', $this->read($api, ['attribute' => 'country']));
        self::assertSame('paid', $this->read($api, ['attribute' => 'account.plan']));
        self::assertSame($none, $this->read($api, ['attribute' => 'missing']));
        self::assertSame(20, $this->read($api, ['variable' => 'limit']));
        self::assertSame(10, $this->read($api, ['variable' => 'limit'], ['country' => 'de']));
        self::assertSame('b', $this->read($api, ['variable' => 'list', 'path' => ['items', 1]]));
        self::assertSame(5, $this->read($api, ['feature' => 'checkout', 'variable' => 'limits', 'path' => ['rows']]));
        self::assertSame($none, $this->read($api, ['variable' => 'missing']));
    }

    public function testReadsStickyValues(): void
    {
        [$f, $api] = $this->create();
        $f->setStickyVariables(['limit' => 7]);
        self::assertSame(7, $this->read($api, ['variable' => 'limit']));
    }

    public function testAReadThatFailsAnswersNothingInReadAndFailsAllOfEvaluate(): void
    {
        [, $api, $reported] = $this->create();
        self::assertSame(Conditions::missingValue(), $this->read($api, ['variable' => 'loop']));
        self::assertSame(['evaluation_error'], $reported->codes);

        $evaluation = $api['evaluate'](['type' => 'schema', 'key' => 'signUp', 'context' => []], static function (PackageEvaluationScope $scope): array {
            try {
                $scope->read(['variable' => 'loop']);
            } catch (\Throwable $error) {
                // What the callback does with it changes nothing.
            }
            return ['reason' => 'valid', 'details' => []];
        });
        self::assertSame('error', $evaluation['reason']);
    }
}
