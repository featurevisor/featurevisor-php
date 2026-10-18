<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class SharedDiagnosticsTest extends TestCase
{
    public function testEverySharedDiagnosticOperationTwice(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../conformance/sdk-diagnostics.json'), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.sdk-diagnostics', $fixture->kind);
        self::assertSame(1, $fixture->version);
        self::assertNotEmpty($fixture->cases);
        foreach ($fixture->cases as $case) for ($run = 0; $run < 2; $run++) {
            $f = null;
            $captured = [];
            $state = (object) ['reentering' => false];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'error', 'onDiagnostic' => static function ($item) use (&$f, &$captured, $state): void {
                if ($item['code'] !== 'conditions_parse_error') return;
                $captured[] = ['code' => $item['code'], 'level' => $item['level'], 'details' => $item['details'], 'revision' => $f->getRevision()];
                if ($item['details']['entityType'] !== 'feature' || $state->reentering) return;
                $state->reentering = true;
                try {
                    $count = count($captured);
                    $f->isEnabled($item['details']['entityKey']);
                    self::assertCount($count, $captured, 'reentry must not diagnose again');
                } finally { $state->reentering = false; }
            }]);
            try {
                $executed = 0;
                foreach ($case->operations as $operation) {
                    $start = count($captured);
                    if ($operation->action === 'setDatafile') {
                        $result = $f->setDatafile(json_encode($operation->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $operation->replace);
                    } else {
                        self::assertSame('isEnabled', $operation->action);
                        $result = $f->isEnabled($operation->feature);
                    }
                    self::assertSame($operation->expectedResult, $result, $case->name);
                    $actual = array_slice($captured, $start);
                    self::assertCount(count($operation->diagnostics), $actual, $case->name);
                    foreach ($operation->diagnostics as $expected) {
                        $found = false;
                        foreach ($actual as $index => $diagnostic) {
                            try { V4CapabilitiesTest::assertJsonSame($expected, $diagnostic); }
                            catch (\PHPUnit\Framework\AssertionFailedError $error) { continue; }
                            unset($actual[$index]);
                            $found = true;
                            break;
                        }
                        self::assertTrue($found, $case->name.' missing diagnostic '.json_encode($expected));
                    }
                    self::assertSame([], $actual);
                    $executed++;
                }
                self::assertSame(count($case->operations), $executed);
            } finally { $f->close(); }
        }
    }
}
