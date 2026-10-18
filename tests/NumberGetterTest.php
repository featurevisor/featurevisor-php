<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

class NumberGetterTest extends TestCase
{
    private function createInstance(): Featurevisor
    {
        return Featurevisor::createFeaturevisor([
            'datafile' => [
                'schemaVersion' => '4',
                'revision' => '1',
                'segments' => [],
                'features' => [],
                'variables' => [
                    'rate' => ['type' => 'number', 'defaultValue' => 2.5],
                    // Earlier datafiles say double. Both spellings read the same.
                    'ratio' => ['type' => 'double', 'defaultValue' => 1.5],
                    'count' => ['type' => 'number', 'defaultValue' => 3],
                ],
            ],
            'logLevel' => 'fatal',
        ]);
    }

    public function testReadsNumberAndEarlierDoubleVariablesTheSameWay(): void
    {
        $sdk = $this->createInstance();
        self::assertSame(2.5, $sdk->getVariableNumber('rate'));
        self::assertSame(1.5, $sdk->getVariableNumber('ratio'));
        self::assertSame(3.0, $sdk->getVariableNumber('count'));
        self::assertSame(2.5, $sdk->spawn([])->getVariableNumber('rate'));
        $sdk->close();
    }

    public function testNoLongerHasTheDoubleGettersRemovedInV4(): void
    {
        $sdk = $this->createInstance();
        self::assertFalse(method_exists($sdk, 'getVariableDouble'));
        self::assertFalse(method_exists($sdk->spawn([]), 'getVariableDouble'));
        $sdk->close();
    }
}
