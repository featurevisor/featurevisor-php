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
        self::assertSame(3, $fixture['version']);
        self::assertNotEmpty($fixture['cases']);
        self::assertCount(count($fixture['cases']), array_unique(array_column($fixture['cases'], 'name')));
        $groups = array_values(array_unique(array_column($fixture['cases'], 'group')));
        self::assertSame(['unsupported', 'attribute', 'variable', 'feature', 'known', 'malformed', 'update'], $groups);

        $updates = 0;
        $cases = 0;
        foreach ($fixture['cases'] as $index => $case) {
            $name = $case['name'];
            // Warnings the case tolerates, which an SDK may make any number of times, or never.
            $tolerated = $case['tolerated'] ?? [];
            // Diagnostics go to the step running now: the case itself, then each of its updates.
            $step = (object) ['expected' => $case['expected'], 'unsupported' => [], 'others' => []];
            $datafile = $arrays ? $case['datafile'] : self::text($raw->cases[$index]->datafile);
            $f = Featurevisor::createFeaturevisor([
                'datafile' => $datafile,
                'logLevel' => 'warn',
                'onDiagnostic' => static function (array $diagnostic) use ($step, $tolerated): void {
                    if ($diagnostic['code'] === 'condition_unsupported') {
                        $step->unsupported[] = $diagnostic;
                    } elseif ($diagnostic['level'] === 'warn' && in_array($diagnostic['code'], $tolerated, true)) {
                        return;
                    // No other warning or error, except an error where the evaluation is one.
                    } elseif (!($diagnostic['level'] === 'error' && ($step->expected['reason'] ?? null) === 'error')) {
                        $step->others[] = $diagnostic['code'];
                    }
                },
            ]);
            // A datafile that fails to load must never pass as an evaluation error.
            self::assertSame($case['datafile']['revision'], $f->getRevision(), $name);
            $this->check($f, $case, $step, $case['diagnostics'], "$name: first datafile");
            foreach ($case['updates'] ?? [] as $position => $update) {
                $label = "$name: update $position";
                $step->expected = $update['expected'];
                $step->unsupported = [];
                // Merged, or replacing, as the update says, its loading reported with it.
                $incoming = $arrays ? $update['datafile'] : self::text($raw->cases[$index]->updates[$position]->datafile);
                self::assertTrue($f->setDatafile($incoming, $update['replace']), $label);
                self::assertSame($update['datafile']['revision'], $f->getRevision(), $label);
                $this->check($f, $case, $step, $update['diagnostics'], $label);
                $updates++;
            }
            self::assertSame([], $step->others, $name);
            if (!$arrays) self::assertSame($datafile, self::text($raw->cases[$index]->datafile), $name);
            $f->close();
            $cases++;
        }
        self::assertSame(count($fixture['cases']), $cases);
        self::assertSame(array_sum(array_map(static fn(array $case): int => count($case['updates'] ?? []), $fixture['cases'])), $updates);
        self::assertGreaterThan(0, $updates);
    }

    /**
     * Evaluates the subject twice, so a cached answer is the answer and each
     * diagnostic comes once, and compares what the step expects and what it reported.
     *
     * @param array<string, mixed> $case
     * @param list<array<string, mixed>> $diagnostics
     */
    private function check(Featurevisor $f, array $case, \stdClass $step, array $diagnostics, string $label): void
    {
        for ($round = 0; $round < 2; $round++) {
            $evaluation = $case['type'] === 'flag'
                ? $f->evaluateFlag('subject', $case['context'])
                : $f->evaluateVariable('subject', $case['context']);
            foreach ($step->expected as $field => $value) {
                self::assertSame($value, Helpers::objectValueToArray($evaluation[$field] ?? null), "$label: $field");
            }
        }
        self::assertCount(count($diagnostics), $step->unsupported, $label);
        foreach ($diagnostics as $position => $wanted) {
            $actual = $step->unsupported[$position];
            self::assertSame($wanted['code'], $actual['code'], $label);
            self::assertSame($wanted['level'], $actual['level'], $label);
            foreach ($wanted['details'] as $detail => $value) {
                self::assertSame($value, $actual['details'][$detail] ?? null, "$label: $detail");
            }
            // The construct is free text, but always there.
            self::assertIsString($actual['details']['construct'] ?? null, $label);
        }
    }

    /** A datafile as JSON text, as an application reads it, its numbers spelled as written. */
    private static function text(\stdClass $datafile): string
    {
        return json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
