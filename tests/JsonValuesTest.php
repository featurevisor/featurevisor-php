<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class JsonValuesTest extends TestCase
{
    public static function dictionaryNames(): array
    {
        return array_map(static fn($name) => [$name], ['value', 'defaultValue', 'disabledValue', 'variables']);
    }

    /** @dataProvider dictionaryNames */
    public function testJsonConstructorDistinguishesDictionaryKeysFromPayloadFields(string $name): void
    {
        $payload = (object) ['value' => (object) [], 'defaultValue' => [], 'disabledValue' => null,
            'variables' => (object) ['0' => [], 'nested' => [(object) [], []]]];
        $property = ['type' => 'object', 'properties' => ['value' => ['type' => 'string'],
            'defaultValue' => ['type' => 'array'], 'disabledValue' => ['type' => 'null']]];
        $schema = ['type' => 'object', 'defaultValue' => $payload, 'properties' => [$name => $property]];
        $datafile = ['schemaVersion' => '2', 'revision' => 'dictionary-names',
            'segments' => [$name => ['conditions' => '*']],
            'features' => [$name => ['bucketBy' => 'userId', 'variablesSchema' => [$name => $schema],
                'traffic' => [['key' => 'all', 'segments' => [$name], 'percentage' => 100000]]]],
            'variables' => [$name => $schema]];
        $sdk = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR), 'logLevel' => 'fatal']);
        try {
            self::assertTrue($sdk->isEnabled($name, ['userId' => 'member']));
            self::assertSame([$name], $sdk->getFeatureKeys());
            self::assertSame([$name], $sdk->getVariableKeys());
            self::assertSame([$name], $sdk->getVariableKeys($name));
            self::assertSame(['conditions' => '*'], $sdk->getSegment($name));
            $feature = $sdk->getFeature($name);
            self::assertIsArray($feature['variablesSchema'][$name]);
            self::assertSame($property, $feature['variablesSchema'][$name]['properties'][$name]);
            $global = $sdk->evaluateVariable($name);
            $local = $sdk->evaluateVariable($name, $name, ['userId' => 'member']);
            foreach ([$global['variableValue'], $local['variableValue']] as $value) {
                self::assertInstanceOf(\stdClass::class, $value);
                self::assertSame(json_encode($payload), json_encode($value));
                self::assertInstanceOf(\stdClass::class, $value->value);
                self::assertSame([], $value->defaultValue);
                self::assertNull($value->disabledValue);
            }
            self::assertSame($property, $global['variable']['properties'][$name]);
            self::assertSame($property, $local['variableSchema']['properties'][$name]);
        } finally {
            $sdk->close();
        }
    }

    public function testJsonRuntimePayloadsRemainDistinctInDefaultsOverridesAndMutations(): void
    {
        $payload = (object) ['value' => (object) [], 'defaultValue' => [], 'disabledValue' => null];
        $leaf = ['attribute' => 'permissions', 'operator' => 'notIncludesAny', 'value' => (object) []];
        $datafile = ['schemaVersion' => '2', 'revision' => 'payloads', 'segments' => ['invalid' => ['conditions' => ['and' => [$leaf]]]],
            'features' => [
                'value' => ['bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'segments' => '*', 'percentage' => 100000,
                    'variableOverrides' => ['value' => [['segments' => '*', 'value' => $payload]]]]],
                    'variablesSchema' => ['value' => ['type' => 'object', 'defaultValue' => (object) []]]],
                'defaultValue' => ['bucketBy' => 'userId', 'traffic' => [], 'variablesSchema' => ['value' => ['type' => 'object', 'defaultValue' => $payload]],
                    'force' => [['conditions' => '*', 'enabled' => true, 'variables' => ['value' => $payload]]]],
                'invalid' => ['bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'segments' => 'invalid', 'percentage' => 100000]]],
            ],
            'variables' => [
                'value' => ['type' => 'object', 'defaultValue' => (object) [], 'overrides' => [['segments' => '*', 'value' => $payload]]],
                'defaultValue' => ['type' => 'object', 'defaultValue' => $payload, 'overrideProgram' => [['key' => 'set', 'segments' => '*',
                    'operations' => [['op' => 'set', 'path' => ['value'], 'value' => (object) []],
                        ['op' => 'set', 'path' => ['added'], 'value' => [(object) [], []]]], 'onMatch' => 1, 'onMiss' => 1]]],
                'disabledValue' => ['type' => 'object', 'defaultValue' => (object) [], 'disabledValue' => $payload,
                    'requiredFeatures' => [['feature' => 'invalid']]],
            ]];
        $sdk = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR), 'logLevel' => 'fatal']);
        try {
            self::assertFalse($sdk->isEnabled('invalid', ['permissions' => []]));
            foreach ([$sdk->evaluateVariable('value'), $sdk->evaluateVariable('disabledValue'),
                $sdk->evaluateVariable('value', 'value', ['userId' => 'member']),
                $sdk->evaluateVariable('defaultValue', 'value')] as $evaluation) {
                self::assertInstanceOf(\stdClass::class, $evaluation['variableValue']);
                self::assertSame(json_encode($payload), json_encode($evaluation['variableValue']));
            }
            $mutated = $sdk->evaluateVariable('defaultValue');
            self::assertSame('variable_override_rule', $mutated['reason']);
            self::assertInstanceOf(\stdClass::class, $mutated['variableValue']->value);
            self::assertInstanceOf(\stdClass::class, $mutated['variableValue']->added[0]);
            self::assertSame([], $mutated['variableValue']->added[1]);
        } finally {
            $sdk->close();
        }
    }
}
