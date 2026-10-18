<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

class DeprecationDiagnosticsTest extends TestCase
{
    public function testReportsDeprecatedFeaturesAndVariablesWithOneCodePerKind(): void
    {
        $captured = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => [
                'schemaVersion' => '4',
                'revision' => '1',
                'segments' => [],
                'features' => [
                    'legacy' => [
                        'deprecated' => true,
                        'bucketBy' => 'userId',
                        'variablesSchema' => [
                            'old' => ['type' => 'string', 'defaultValue' => 'x', 'deprecated' => true],
                        ],
                        'traffic' => [
                            ['key' => 'all', 'conditions' => '*', 'percentage' => 100000, 'allocation' => []],
                        ],
                    ],
                ],
                'variables' => [
                    'oldGlobal' => ['type' => 'string', 'defaultValue' => 'y', 'deprecated' => true],
                ],
            ],
            'logLevel' => 'warn',
            'onDiagnostic' => function (array $diagnostic) use (&$captured): void {
                if (str_contains((string) $diagnostic['code'], 'deprecated')) {
                    $captured[] = $diagnostic['code'];
                }
            },
        ]);

        $f->isEnabled('legacy');
        $this->assertSame(['deprecated_feature'], array_values(array_unique($captured)));

        $captured = [];
        $f->getVariable('legacy', 'old');
        $codes = array_values(array_unique($captured));
        sort($codes);
        $this->assertSame(['deprecated_feature', 'deprecated_variable'], $codes);

        $captured = [];
        $f->getVariable('oldGlobal');
        $this->assertSame(['deprecated_variable'], $captured);

        $f->close();
    }
}
