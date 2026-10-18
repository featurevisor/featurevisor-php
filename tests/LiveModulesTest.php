<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class LiveModulesTest extends TestCase
{
    public function testDiagnosticInstallsAfterHooksForInFlightDependencyAndRoot(): void
    {
        foreach ([false, true] as $global) foreach ([false, true] as $disableGate) {
            $trace = [];
            $sdk = null;
            $module = $this->module($trace, $disableGate);
            $sdk = Featurevisor::createFeaturevisor([
                'logLevel' => 'error', 'datafile' => $this->datafile(),
                'onDiagnostic' => static function ($diagnostic) use (&$sdk, $module): void {
                    if ($diagnostic['code'] === 'conditions_parse_error') $sdk->addModule($module);
                },
            ]);
            $evaluation = $global ? $sdk->evaluateVariable('subject') : $sdk->evaluateFlag('subject');
            self::assertSame($disableGate ? ($global ? null : false) : ($global ? 'matched' : true), $evaluation[$global ? 'variableValue' : 'enabled'] ?? null);
            if ($disableGate) self::assertSame('conditions_unmet', $evaluation['reason']);
            self::assertSame(['after:broken', 'before:gate', 'after:gate', 'after:subject'], $trace);
            $sdk->close();
        }
    }

    public function testDiagnosticRemovesHooksBeforeTheAfterPhase(): void
    {
        foreach ([false, true] as $global) {
            $trace = [];
            $remove = static function (): void { throw new \LogicException('Module not installed'); };
            $sdk = Featurevisor::createFeaturevisor([
                'logLevel' => 'error', 'datafile' => $this->datafile(),
                'onDiagnostic' => static function ($diagnostic) use (&$remove): void {
                    if ($diagnostic['code'] === 'conditions_parse_error') $remove();
                },
            ]);
            $remove = $sdk->addModule($this->module($trace));
            self::assertSame($global ? 'matched' : true, $global ? $sdk->getVariable('subject') : $sdk->isEnabled('subject'));
            self::assertSame(['before:subject', 'before:broken'], $trace);
            $sdk->close();
        }
    }

    private function module(array &$trace, bool $disableGate = false): array
    {
        return [
            'name' => 'live',
            'beforeEvaluation' => static function ($options) use (&$trace): array {
                $trace[] = 'before:' . ($options['featureKey'] ?? $options['variableKey']);
                return $options;
            },
            'afterEvaluation' => static function ($evaluation, $options) use (&$trace, $disableGate): array {
                $trace[] = 'after:' . ($options['featureKey'] ?? $options['variableKey']);
                if ($disableGate && ($options['featureKey'] ?? null) === 'gate') $evaluation['enabled'] = false;
                return $evaluation;
            },
        ];
    }

    private function datafile(): array
    {
        $feature = ['bucketBy' => 'id', 'traffic' => [['key' => 'all', 'conditions' => '*', 'percentage' => 100000]]];
        $conditions = ['or' => [['feature' => 'broken'], ['feature' => 'gate']]];
        return ['schemaVersion' => '4', 'revision' => 'live', 'segments' => [],
            'features' => ['broken' => array_merge($feature, ['conditions' => '[broken']),
                'gate' => $feature, 'subject' => array_merge($feature, ['conditions' => $conditions])],
            'variables' => ['subject' => ['type' => 'string', 'defaultValue' => 'matched', 'conditions' => $conditions]]];
    }
}
