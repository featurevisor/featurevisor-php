<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class StringifiedConditionsTest extends TestCase
{
    public static function membershipCases(): array
    {
        return [
            'object candidates' => ['["owner"]', '{}', null],
            'numeric key object candidates' => ['["owner"]', '{"0":"owner"}', null],
            'malformed after match' => ['["owner"]', '["owner",{}]', null],
            'malformed before match' => ['["owner"]', '[{},"owner"]', null],
            'nested array candidates' => ['["owner"]', '["owner",[]]', null],
            'null candidates' => ['["owner"]', 'null', null],
            'scalar candidates' => ['["owner"]', '"owner"', null],
            'empty candidate array' => ['["owner"]', '[]', false],
            'empty actual array' => ['[]', '["owner"]', false],
            'both empty arrays' => ['[]', '[]', false],
            'integer matches float' => ['[1]', '[1.0]', true],
            'float matches integer' => ['[1.0]', '[1]', true],
            'large finite number' => ['[1e30]', '[1e30]', true],
            'mixed structured actual' => ['[{},[],true,null,1,"owner"]', '[false,1.0]', true],
            'boolean is not number' => ['[true]', '[1]', false],
            'number is not boolean' => ['[1]', '[true]', false],
            'string is not number' => ['["1"]', '[1.0]', false],
            'null element' => ['[null]', '[null]', true],
            'object actual' => ['{}', '[]', null],
            'null actual' => ['null', '[]', null],
        ];
    }

    /** @dataProvider membershipCases */
    public function testHelperAndSdkShareStringifiedGroupAndSegmentSemantics(string $actualJson, string $candidateJson, ?bool $matched): void
    {
        $actual = json_decode($actualJson, false, 512, JSON_THROW_ON_ERROR);
        $candidate = json_decode($candidateJson, false, 512, JSON_THROW_ON_ERROR);
        $context = ['profile' => (object) ['values' => $actual], 'never' => false];
        $regex = static fn() => 'unused';
        foreach (['includesAny', 'notIncludesAny'] as $operator) {
            $leaf = ['attribute' => 'profile.values', 'operator' => $operator, 'value' => $candidate];
            $expected = $matched !== null && ($operator === 'includesAny' ? $matched : !$matched);
            $expressions = [
                [$leaf, $expected],
                [['and' => [$leaf, ['or' => [$leaf]]]], $expected],
                [['or' => [['attribute' => 'never', 'operator' => 'equals', 'value' => true], ['and' => [$leaf]]]], $expected],
                [['not' => [['or' => [$leaf]]]], !$expected],
            ];
            foreach ($expressions as [$expression, $result]) {
                $json = json_encode($expression, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                $parsed = Conditions::parseConditionsIfStringified($json);
                self::assertSame($json, json_encode($parsed, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
                self::assertSame($result, Conditions::allConditionsAreMatched($parsed, $context, $regex), $operator.' '.$json);
                $segment = ['conditions' => $json];
                $getSegment = static fn(string $key) => $key === 'membership' ? $segment : null;
                foreach (['membership', ['and' => [['or' => ['membership']]]]] as $selection) {
                    self::assertSame($result, Conditions::allSegmentsAreMatched($selection, $context, $getSegment, $regex), $operator.' '.$json);
                }
                $datafile = ['schemaVersion' => '2', 'revision' => 'stringified', 'segments' => ['membership' => $segment],
                    'features' => [
                        'segment' => ['bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'segments' => ['and' => [['or' => ['membership']]]], 'percentage' => 100000]]],
                        'force' => ['bucketBy' => 'userId', 'traffic' => [], 'force' => [['conditions' => $json, 'enabled' => true]]],
                    ]];
                foreach ([$datafile, json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)] as $input) {
                    $sdk = Featurevisor::createFeaturevisor(['datafile' => $input, 'logLevel' => 'fatal']);
                    try {
                        for ($attempt = 0; $attempt < 2; $attempt++) {
                            self::assertSame($result, $sdk->isEnabled('segment', $context));
                            self::assertSame($result, $sdk->isEnabled('force', $context));
                            self::assertSame($result, $sdk->evaluateFlag('segment', $context)['enabled'] ?? false);
                        }
                    } finally {
                        $sdk->close();
                    }
                }
            }
        }
    }

    public function testParserRetainsExistingScalarAndMetadataShapesAndDiagnostics(): void
    {
        foreach (['null', 'true', 'false', '0', '1', '1.0', '1e30', '"text"', '[]', '{}', '{"and":{}}'] as $json) {
            self::assertSame(json_decode($json, true, 512, JSON_THROW_ON_ERROR), Conditions::parseConditionsIfStringified($json));
        }
        foreach ([1, 1.0, 1e30, true, false, null, 'text', []] as $value) {
            $condition = ['attribute' => 'value', 'operator' => 'equals', 'value' => $value, 'regexFlags' => 'g', 'extra' => ['nested' => []]];
            $json = json_encode($condition, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $parsed = Conditions::parseConditionsIfStringified($json);
            self::assertSame($condition, $parsed);
            self::assertSame($condition, Conditions::parseConditionsIfStringified($condition));
            // A key the SDK does not know fails the conditions closed, so the instance reads them without it.
            unset($condition['extra']);
            $json = json_encode($condition, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $sdk = Featurevisor::createFeaturevisor(['datafile' => ['schemaVersion' => '2', 'revision' => 'scalars', 'segments' => [],
                'features' => ['subject' => ['bucketBy' => 'userId', 'traffic' => [], 'force' => [['conditions' => $json, 'enabled' => true]]]]], 'logLevel' => 'fatal']);
            try {
                self::assertSame(!is_array($value), $sdk->isEnabled('subject', ['value' => $value]));
            } finally {
                $sdk->close();
            }
        }
        $diagnostics = [];
        self::assertSame('{bad', Conditions::parseConditionsIfStringified('{bad', static function ($diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; }));
        self::assertCount(1, $diagnostics);
        self::assertSame('conditions_parse_error', $diagnostics[0]['code']);
        self::assertSame(['conditions' => '{bad'], $diagnostics[0]['details']);
        self::assertSame('*', Conditions::parseConditionsIfStringified('*'));
    }

    public function testNumericEqualityAndMembershipPreserveParsedNumberTypes(): void
    {
        foreach ([['1', '1.0', true], ['1.0', '1', true], ['1e30', '1e30', true], ['true', '1', false]] as [$left, $right, $expected]) {
            foreach (['equals', 'includes', 'includesAny'] as $operator) {
                $actualJson = $operator === 'equals' ? $left : '['.$left.']';
                $valueJson = $operator === 'includesAny' ? '['.$right.']' : $right;
                $json = '{"attribute":"value","operator":"'.$operator.'","value":'.$valueJson.'}';
                $parsed = Conditions::parseConditionsIfStringified($json);
                self::assertSame(json_decode($valueJson, false, 512, JSON_THROW_ON_ERROR), $parsed['value']);
                $context = ['value' => json_decode($actualJson, false, 512, JSON_THROW_ON_ERROR)];
                self::assertSame($expected, Conditions::allConditionsAreMatched($parsed, $context, static fn() => 'unused'));
                $sdk = Featurevisor::createFeaturevisor(['datafile' => ['schemaVersion' => '2', 'revision' => 'numbers',
                    'segments' => ['numbers' => ['conditions' => $json]], 'features' => ['subject' => ['bucketBy' => 'userId',
                        'traffic' => [['key' => 'all', 'segments' => 'numbers', 'percentage' => 100000]]]]], 'logLevel' => 'fatal']);
                try {
                    self::assertSame($expected, $sdk->isEnabled('subject', $context));
                } finally {
                    $sdk->close();
                }
            }
        }
    }
}
