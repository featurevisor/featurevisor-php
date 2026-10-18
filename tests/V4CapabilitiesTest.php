<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class V4CapabilitiesTest extends TestCase
{
    public function testStrictComparisonRejectsMutatedGetterExpectations(): void
    {
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => '{"schemaVersion":"4","revision":"mutation","features":{},"segments":{},"variables":{"nil":{"type":"boolean","defaultValue":null},"object":{"type":"object","defaultValue":{}}}}']);
        try {
            foreach ([['nil', false], ['nil', 0], ['object', []]] as [$key, $mutated]) {
                foreach ([$f->getVariable($key, [], ['__featurevisorPreserveJsonObjects' => true]), $f->evaluateVariable($key)['variableValue']] as $actual) {
                    self::assertJsonSame($key === 'nil' ? null : new \stdClass(), $actual);
                    $rejected = false;
                    try { self::assertJsonSame($mutated, $actual); }
                    catch (\PHPUnit\Framework\AssertionFailedError $error) { $rejected = true; }
                    self::assertTrue($rejected, 'adapter accepted mutated '.$key);
                }
            }
            self::assertJsonSame((object) ['a' => 1.0, 'b' => false], (object) ['b' => false, 'a' => 1]);
        } finally { $f->close(); }
    }

    public static function assertJsonSame($expected, $actual, string $label = ''): void
    {
        self::assertSame(self::normalizedJson($expected), self::normalizedJson($actual), $label);
    }

    private static function normalizedJson($value)
    {
        $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        if ($value instanceof \stdClass) {
            $entries = get_object_vars($value);
            ksort($entries);
            return ['object', array_map([self::class, 'normalizedJson'], $entries)];
        }
        if (is_array($value)) return ['list', array_map([self::class, 'normalizedJson'], $value)];
        return $value;
    }

    public static function options(\stdClass $options): array
    {
        $result = (array) $options;
        foreach (['context', 'stickyFeatures', 'stickyVariables'] as $key) {
            if (isset($result[$key])) $result[$key] = (array) $result[$key];
        }
        foreach ($result['stickyFeatures'] ?? [] as $key => $feature) {
            $result['stickyFeatures'][$key] = (array) $feature;
            if (isset($feature->variables)) $result['stickyFeatures'][$key]['variables'] = (array) $feature->variables;
        }
        return $result;
    }

    public function testEveryConditionsCaseTwice(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../conformance/sdk-conditions.json'), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $fixture->version);
        self::assertSame('unified-conditions', $fixture->capability);
        self::assertNotEmpty($fixture->cases);
        $executed = 0;
        foreach ($fixture->cases as $rawCase) {
            $case = (array) $rawCase;
            $case['context'] = (array) ($rawCase->context ?? new \stdClass());
            $case['expected'] = (array) $rawCase->expected;
            $dependencies = [];
            $before = static function (array $options) use (&$dependencies): array {
                if (isset($options['dependencyPurpose'])) {
                    $entry = [];
                    if (isset($options['featureKey'])) $entry['feature'] = $options['featureKey'];
                    if (isset($options['variableKey'])) $entry['variable'] = $options['variableKey'];
                    $entry['dependencyPurpose'] = $options['dependencyPurpose'];
                    $dependencies[] = $entry;
                }
                return $options;
            };
            $original = serialize($case);
            $f = Featurevisor::createFeaturevisor(array_merge(['datafile' => json_encode($case['datafile'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'logLevel' => 'fatal'], self::options($rawCase->options ?? new \stdClass()), ['modules' => [['beforeEvaluation' => $before]]]));
            try {
                for ($run = 0; $run < 2; $run++) {
                    $dependencies = [];
                    $evaluation = $case['type'] === 'flag' ? $f->evaluateFlag($case['feature'], $case['context'])
                        : $f->evaluateVariable($case['variable'], $case['context']);
                    foreach ($case['expected'] as $key => $value) {
                        if ($key !== 'value') {
                            self::assertArrayHasKey($key, $evaluation, $case['name'].' '.$key);
                            self::assertJsonSame($value, $evaluation[$key], $case['name'].' '.$key);
                        }
                    }
                    if (isset($case['dependencies'])) self::assertJsonSame($case['dependencies'], $dependencies, $case['name']);
                    if (array_key_exists('value', $case['expected'])) self::assertJsonSame($case['expected']['value'], $f->getVariable($case['variable'], $case['context'], ['__featurevisorPreserveJsonObjects' => true]), $case['name']);
                    if ($case['type'] === 'flag') self::assertSame(($case['expected']['enabled'] ?? false) === true, $f->isEnabled($case['feature'], $case['context']), $case['name']);
                    $executed++;
                }
                self::assertSame($original, serialize($case));
            } finally { $f->close(); }
        }
        self::assertSame(count($fixture->cases) * 2, $executed);
    }

    public function testEveryCompositionCaseTwice(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../conformance/sdk-composition.json'), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $fixture->version);
        self::assertSame('composition-and-overrides', $fixture->capability);
        self::assertNotEmpty($fixture->cases);
        $executed = 0;
        foreach ($fixture->cases as $rawCase) {
            $case = (array) $rawCase;
            $case['context'] = (array) ($rawCase->context ?? new \stdClass());
            $f = Featurevisor::createFeaturevisor(array_merge(self::options((object) [
                'stickyFeatures' => $rawCase->stickyFeatures ?? new \stdClass(),
                'stickyVariables' => $rawCase->stickyVariables ?? new \stdClass(),
            ]), ['datafile' => json_encode($fixture->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'logLevel' => 'fatal']));
            try {
                for ($run = 0; $run < 2; $run++) {
                    self::assertJsonSame($case['expectedValue'], $f->getVariable($case['variable'], $case['context'], ['__featurevisorPreserveJsonObjects' => true]), $case['name']);
                    $evaluation = $f->evaluateVariable($case['variable'], $case['context']);
                    foreach ($case['expectedEvaluation'] as $key => $value) {
                        self::assertArrayHasKey($key, $evaluation, $case['name'].' '.$key);
                        self::assertJsonSame($value, $evaluation[$key], $case['name'].' '.$key);
                    }
                    $executed++;
                }
                self::assertJsonSame(property_exists($rawCase->stickyVariables ?? new \stdClass(), 'policy') && $rawCase->stickyVariables->policy === null
                    ? null : (object) ['limit' => 50, 'methods' => ['card']], $f->getVariable('policy'));
            } finally { $f->close(); }
        }
        self::assertSame(count($fixture->cases) * 2, $executed);
    }
}
