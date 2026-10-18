<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use FeaturevisorCLI\TestChecks;
use PHPUnit\Framework\TestCase;

final class IncludesAnyTest extends TestCase
{
    public function testRuntimeRequirementsAndChecks(): void
    {
        require_once __DIR__.'/../cli/TestChecks.php';
        $cases = json_decode(<<<'JSON'
[
  ["strings",["read","write"],["admin","write"],true],
  ["no match",["read"],["write"],false],
  ["mixed primitives",["one",2,true,null],["missing",2,false],true],
  ["null",[null],[null],true],
  ["true",[true],[true],true],
  ["false",[false],[false],true],
  ["numeric equality",[1],[1],true],
  ["number not boolean",[1],[true],false],
  ["boolean not number",[true],[1],false],
  ["zero not false",[0],[false],false],
  ["false not zero",[false],[0],false],
  ["number not string",[1],["1"],false],
  ["string not number",["1"],[1],false],
  ["null not false",[null],[false],false],
  ["duplicates",["write","write"],["write","write"],true],
  ["candidate order",["read","write"],["write","read"],true],
  ["empty candidate",["read"],[],false],
  ["empty actual",[],["read"],false],
  ["both empty",[],[],false],
  ["structured actual ignored",[{},[],{"x":1},"read"],["read"],true],
  ["only structured actual",[{},[],{"x":1}],[null,1],false],
  ["null actual",null,[],null],
  ["string actual","read",["read"],null],
  ["number actual",1,[1],null],
  ["boolean actual",true,[true],null],
  ["object actual",{},[],null],
  ["numeric object actual",{"0":"read"},["read"],null],
  ["null candidate",["read"],null,null],
  ["scalar candidate",["read"],"read",null],
  ["object candidate",["read"],{},null],
  ["nested candidate after match",["read"],["read",[]],null],
  ["object candidate after match",["read"],["read",{}],null],
  ["invalid before match",["read"],[{},"read"],null],
  ["invalid candidate empty actual",[],[{}],null]
]
JSON
        , false, 512, JSON_THROW_ON_ERROR);
        self::assertCount(34, $cases);
        foreach ($cases as [$name, $actual, $candidate, $matched]) {
            foreach (['includesAny', 'notIncludesAny'] as $operator) {
                $label = $name.' '.$operator;
                $expected = $matched !== null && ($operator === 'includesAny' ? $matched : !$matched);
                $requirement = ['variable' => 'source', 'path' => ['items'], 'operator' => $operator, 'value' => $candidate];
                $traffic = [['key' => 'all', 'segments' => '*', 'percentage' => 100000, 'allocation' => []]];
                $source = ['type' => 'object', 'defaultValue' => (object) ['items' => $actual]];
                $datafile = [
                    'schemaVersion' => '2', 'revision' => 'any', 'segments' => [],
                    'features' => [
                        'sourceFeature' => ['bucketBy' => 'userId', 'traffic' => $traffic, 'variablesSchema' => ['source' => $source]],
                        'condition' => ['bucketBy' => 'userId', 'traffic' => [], 'force' => [[
                            'conditions' => ['attribute' => 'profile.items', 'operator' => $operator, 'value' => $candidate], 'enabled' => true,
                        ]]],
                    ],
                    'variables' => ['source' => $source, 'other' => ['type' => 'object', 'defaultValue' => (object) ['items' => $candidate]]],
                ];
                foreach ([false, true] as $featureSource) {
                    $selected = array_merge($requirement, $featureSource ? ['feature' => 'sourceFeature'] : []);
                    foreach (['direct', 'not', 'or'] as $group) {
                        $requirements = $group === 'direct' ? [$selected] : [[$group => [$selected]]];
                        $key = 'gate'.(int) $featureSource.$group;
                        $datafile['variables'][$key] = ['type' => 'boolean', 'defaultValue' => true, 'disabledValue' => false, 'conditions' => $requirements];
                        $datafile['features'][$key] = ['bucketBy' => 'userId', 'traffic' => $traffic, 'conditions' => $requirements];
                    }
                }
                $sdk = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR), 'logLevel' => 'fatal']);
                try {
                    self::assertSame($expected, $sdk->isEnabled('condition', ['profile' => ['items' => $actual]]), $label);
                    self::assertFalse($sdk->isEnabled('condition', ['profile' => []]), $label);
                    $condition = $datafile['features']['condition']['force'][0]['conditions'];
                    foreach ([null, 'not', 'or'] as $group) {
                        $expression = $group === null ? $condition : [$group => [$condition]];
                        $datafile['features']['condition']['force'][0]['conditions'] = json_encode($expression, JSON_THROW_ON_ERROR);
                        $sdk->setDatafile(json_encode($datafile, JSON_THROW_ON_ERROR), true);
                        self::assertSame($group === 'not' ? !$expected : $expected, $sdk->isEnabled('condition', ['profile' => ['items' => $actual]]), $label);
                    }
                    foreach ([false, true] as $featureSource) {
                        $selected = array_merge($requirement, $featureSource ? ['feature' => 'sourceFeature'] : []);
                        foreach (['direct', 'not', 'or'] as $group) {
                            $key = 'gate'.(int) $featureSource.$group;
                            self::assertSame($group === 'not' ? !$expected : $expected, $sdk->getVariable($key), $label);
                            self::assertSame($group === 'not' ? !$expected : $expected, $sdk->isEnabled($key), $label);
                        }
                        foreach ([false, true] as $compareTo) {
                            $check = $selected;
                            if ($compareTo) {
                                unset($check['value']);
                                $check['compareTo'] = ['variable' => 'other', 'path' => ['items']];
                            }
                            foreach (['direct', 'not', 'or'] as $group) {
                                $node = $group === 'direct' ? $check : [$group => [$check]];
                                $diagnostics = [];
                                $report = TestChecks::evaluateResult($sdk, $datafile, [$node], null, $diagnostics);
                                self::assertSame($matched === null, $report['error'], $label);
                                self::assertSame($matched !== null && ($group === 'not' ? !$expected : $expected), $report['passed'], $label);
                                if ($matched === null) {
                                    self::assertSame('check', $report['errors'][0]['type'], $label);
                                    self::assertContains($report['errors'][0]['expected'], ['valid checks', 'successful comparison'], $label);
                                    if ($compareTo) self::assertNotEmpty($report['errors'][0]['details']['evaluated'], $label);
                                }
                            }
                        }
                    }
                    $check = ['variable' => 'source', 'path' => ['absent'], 'operator' => $operator, 'value' => []];
                    $diagnostics = [];
                    $report = TestChecks::evaluateResult($sdk, $datafile, [$check], null, $diagnostics);
                    self::assertFalse($report['error'], $label);
                    self::assertFalse($report['passed'], $label);
                    $malformed = ['variable' => 'source', 'path' => ['items'], 'operator' => $operator, 'compareTo' => ['variable' => 'other', 'path' => ['items']]];
                    $report = TestChecks::evaluateResult($sdk, $datafile, [['or' => [['variable' => 'source', 'operator' => 'exists'], $malformed]]], null, $diagnostics);
                    self::assertTrue($report['passed'], $label);
                    self::assertFalse($report['error'], $label);
                } finally {
                    $sdk->close();
                }
            }
        }
    }
}
