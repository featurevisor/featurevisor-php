<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

class ModulePhaseSnapshotTest extends TestCase
{
    private function module(string $name, array &$trace, callable $action): array
    {
        return [
            'name' => $name,
            'beforeEvaluation' => static function (array $options) use ($name, &$trace, $action): array {
                $trace[] = "$name:before";
                $action('before');
                return $options;
            },
            'bucketKey' => static function (array $options) use ($name, &$trace, $action): string {
                $trace[] = "$name:key";
                $action('key');
                return $options['bucketKey'];
            },
            'bucketValue' => static function (array $options) use ($name, &$trace, $action): int {
                $trace[] = "$name:value";
                $action('value');
                return $options['bucketValue'];
            },
            'afterEvaluation' => static function (array $evaluation, array $options) use ($name, &$trace, $action): array {
                $trace[] = "$name:after";
                $action('after');
                return $evaluation;
            },
        ];
    }

    public function testEveryPhaseUsesStartingMembershipForFeatureAndGlobalEvaluations(): void
    {
        foreach ([false, true] as $global) {
            $phases = $global ? ['before', 'after'] : ['before', 'key', 'value', 'after'];
            foreach ($phases as $targetIndex => $target) {
                foreach (['add', 'removeAdd', 'remove'] as $mode) {
                    $trace = [];
                    $changed = false;
                    $closed = 0;
                    $sdk = Featurevisor::createFeaturevisor([
                        'datafile' => [
                            'schemaVersion' => '4', 'revision' => 'phase', 'segments' => [],
                            'features' => ['subject' => [
                                'bucketBy' => 'userId',
                                'traffic' => [['key' => 'all', 'conditions' => '*', 'percentage' => 100000]],
                            ]],
                            'variables' => ['subject' => ['type' => 'string', 'defaultValue' => 'ok']],
                        ],
                        'logLevel' => 'fatal',
                    ]);
                    $late = $this->module('late', $trace, static function (): void {});
                    $actor = $this->module('actor', $trace, static function (string $phase) use ($target, $mode, &$changed, $sdk, $late): void {
                        if ($phase !== $target || $changed) return;
                        $changed = true;
                        if ($mode !== 'add') $sdk->removeModule('other');
                        if ($mode !== 'remove') $sdk->addModule($late);
                    });
                    $other = $this->module('other', $trace, static function (): void {});
                    $other['close'] = static function () use (&$closed): void { $closed++; };
                    $sdk->addModule($actor);
                    $sdk->addModule($other);
                    $expected = [];
                    foreach ($phases as $index => $phase) {
                        $expected[] = "actor:$phase";
                        if ($index <= $targetIndex || $mode === 'add') $expected[] = "other:$phase";
                        if ($index > $targetIndex && $mode !== 'remove') $expected[] = "late:$phase";
                    }
                    for ($pass = 0; $pass < 2; $pass++) {
                        $result = $global ? $sdk->evaluateVariable('subject') : $sdk->evaluateFlag('subject', ['userId' => 'u']);
                        self::assertSame($global ? 'ok' : true, $result[$global ? 'variableValue' : 'enabled']);
                        self::assertSame($expected, $trace, "$global/$target/$mode/$pass");
                        self::assertSame($mode === 'add' ? 0 : 1, $closed);
                        $trace = [];
                        $expected = [];
                        foreach ($phases as $phase) {
                            $expected[] = "actor:$phase";
                            if ($mode === 'add') $expected[] = "other:$phase";
                            if ($mode !== 'remove') $expected[] = "late:$phase";
                        }
                    }
                    $sdk->close();
                    self::assertSame(1, $closed);
                }
            }
        }
    }
}
