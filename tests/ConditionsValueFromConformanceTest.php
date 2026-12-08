<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Helpers;
use PHPUnit\Framework\TestCase;

/**
 * Runs conformance/conditions-value-from.json: comparisons whose other side is
 * read through valueFrom, and conditions this SDK does not know failing closed.
 */
final class ConditionsValueFromConformanceTest extends TestCase
{
    /** @return array<string, array{0: bool}> */
    public function modes(): array
    {
        // Each datafile as JSON text, and as PHP arrays, as json_decode with true gives it.
        return ['JSON text' => [false], 'arrays' => [true]];
    }

    /** @dataProvider modes */
    public function testEveryCase(bool $arrays): void
    {
        $text = (string) file_get_contents(__DIR__.'/../conformance/conditions-value-from.json');
        $fixture = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $raw = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $fixture['version']);
        self::assertCount(81, $fixture['cases']);
        $groups = array_values(array_unique(array_column($fixture['cases'], 'group')));
        self::assertSame(['unsupported', 'attribute', 'variable', 'feature', 'known'], $groups);

        foreach ($fixture['cases'] as $index => $case) {
            $name = $case['name'];
            $diagnostics = [];
            $datafile = $arrays ? $case['datafile'] : json_encode($raw->cases[$index]->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $f = Featurevisor::createFeaturevisor([
                'datafile' => $datafile,
                'logLevel' => 'warn',
                'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; },
            ]);
            // A datafile that fails to load must never pass as an evaluation error.
            self::assertSame($case['datafile']['revision'], $f->getRevision(), $name);
            $expected = $case['expected'];
            // Twice, so a cached answer is the answer and each diagnostic comes once.
            for ($round = 0; $round < 2; $round++) {
                $evaluation = $case['type'] === 'flag'
                    ? $f->evaluateFlag('subject', $case['context'])
                    : $f->evaluateVariable('subject', $case['context']);
                foreach ($expected as $field => $value) {
                    self::assertSame($value, Helpers::objectValueToArray($evaluation[$field] ?? null), "$name: $field");
                }
            }
            $unsupported = array_values(array_filter($diagnostics, static fn(array $item): bool => $item['code'] === 'condition_unsupported'));
            self::assertCount(count($case['diagnostics']), $unsupported, $name);
            foreach ($case['diagnostics'] as $position => $wanted) {
                $actual = $unsupported[$position];
                self::assertSame($wanted['code'], $actual['code'], $name);
                self::assertSame($wanted['level'], $actual['level'], $name);
                foreach ($wanted['details'] as $detail => $value) {
                    self::assertSame($value, $actual['details'][$detail] ?? null, "$name: $detail");
                }
                // The construct is free text, but always there.
                self::assertIsString($actual['details']['construct'] ?? null, $name);
            }
            // No other warning or error, except an error where the evaluation is one.
            $others = array_filter($diagnostics, static fn(array $item): bool => $item['code'] !== 'condition_unsupported'
                && !($item['level'] === 'error' && ($expected['reason'] ?? null) === 'error'));
            self::assertSame([], array_column($others, 'code'), $name);
            if (!$arrays) self::assertSame($datafile, json_encode($raw->cases[$index]->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $name);
            $f->close();
        }
    }
}
