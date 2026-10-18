<?php

namespace Featurevisor;

use PHPUnit\Framework\TestCase;

final class InitialLoadingTest extends TestCase
{
    public static int $indexEncodings = 0;

    private function initial(): array
    {
        return [
            'schemaVersion' => '4', 'revision' => 'initial',
            'segments' => [
                'audience' => ['conditions' => '{"variable":"source","operator":"notNull"}'],
                'alias' => ['conditions' => 'audience'],
                'broken' => ['conditions' => '{bad'],
            ],
            'features' => ['gate' => [
                'hash' => 'stable', 'bucketBy' => 'userId', 'conditions' => 'alias',
                'traffic' => [['key' => 'all', 'conditions' => '*', 'percentage' => 100000]],
            ]],
            'variables' => [
                'source' => ['hash' => 'one', 'type' => 'integer', 'defaultValue' => 1],
                'map' => ['hash' => 'stable', 'type' => 'object', 'compose' => [['key' => 'enabled', 'feature' => 'gate']]],
                'alias' => ['hash' => 'stable', 'type' => 'object', 'compose' => 'map'],
            ],
        ];
    }

    private function emptyDatafile(string $revision = 'empty'): array
    {
        return ['schemaVersion' => '4', 'revision' => $revision, 'features' => [], 'segments' => [], 'variables' => []];
    }

    private function assertCold(Featurevisor $sdk): void
    {
        $cache = new \ReflectionProperty($sdk, 'entityCache');
        $cache->setAccessible(true);
        self::assertSame([], $cache->getValue($sdk));
    }

    private function assertAffected(array $event, array $variables): void
    {
        self::assertSame(['gate'], $event['features']);
        self::assertEqualsCanonicalizing($variables, $event['variables']);
    }

    private function assertNoDiagnostics(array $diagnostics): void
    {
        self::assertSame([], $diagnostics);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testInitialEventDoesNotIndexButSegmentOnlyPreviousStateDoes(): void
    {
        // Observe graph identity encoding only in this isolated test process.
        require __DIR__.'/fixtures/initial-loading-index-probe.php';

        foreach ([false, true] as $replace) {
            $event = Events::getParamsForDatafileSetEvent($this->emptyDatafile(), $this->initial(), $replace);
            $this->assertAffected($event, ['source', 'map', 'alias']);
            self::assertSame('initial', $event['revision']);
            self::assertSame('empty', $event['previousRevision']);
            self::assertTrue($event['revisionChanged']);
            self::assertSame($replace, $event['replaced']);
            self::assertSame(0, self::$indexEncodings);
        }
        $previous = $this->emptyDatafile();
        $previous['segments'] = ['audience' => ['conditions' => '*']];
        Events::getParamsForDatafileSetEvent($previous, $this->initial());
        self::assertGreaterThan(0, self::$indexEncodings);
    }

    public function testFirstPartialUpdateBuildsGraphsWithoutWarmingEntitiesOrDiagnostics(): void
    {
        foreach ([false, true] as $json) {
            $diagnostics = [];
            $initial = $this->initial();
            $sdk = Featurevisor::createFeaturevisor([
                'datafile' => $json ? \json_encode($initial, JSON_THROW_ON_ERROR) : $initial,
                'logLevel' => 'error',
                'onDiagnostic' => static function ($item) use (&$diagnostics): void { $diagnostics[] = $item; },
            ]);
            try {
                $this->assertCold($sdk);
                $this->assertNoDiagnostics($diagnostics);
                $events = [];
                $sdk->on('datafile_set', static function ($event) use (&$events): void { $events[] = $event; });
                $partial = $this->emptyDatafile('partial');
                $partial['variables']['source'] = ['hash' => 'two', 'type' => 'integer', 'defaultValue' => 2];
                self::assertTrue($sdk->setDatafile($json ? \json_encode($partial, JSON_THROW_ON_ERROR) : $partial));
                $this->assertAffected($events[0], ['source', 'map', 'alias']);
                $this->assertCold($sdk);
                $this->assertNoDiagnostics($diagnostics);
                self::assertTrue($sdk->isEnabled('gate'));
                self::assertSame(['enabled' => true], $sdk->getVariable('alias'));
                $sdk->getSegment('broken'); $sdk->getSegment('broken');
                self::assertCount(1, $diagnostics);
                self::assertSame('conditions_parse_error', $diagnostics[0]['code']);
                self::assertSame('broken', $diagnostics[0]['details']['entityKey']);
            } finally { $sdk->close(); }
        }
    }

    public function testFirstUpdateUsesNewEdgesAndReplacementUsesRemovedEdges(): void
    {
        foreach ([false, true] as $replace) {
            $sdk = Featurevisor::createFeaturevisor(['datafile' => $this->initial(), 'logLevel' => 'fatal']);
            try {
                $events = [];
                $sdk->on('datafile_set', static function ($event) use (&$events): void { $events[] = $event; });
                if ($replace) {
                    $update = $this->initial();
                    unset($update['variables']['source']);
                    $update['features']['gate']['conditions'] = '*';
                } else {
                    $update = $this->emptyDatafile('partial');
                    $update['features']['gate'] = ['hash' => 'stable', 'conditions' => ['variable' => 'added', 'operator' => 'notNull']];
                    $update['variables']['added'] = ['hash' => 'new', 'type' => 'integer', 'defaultValue' => 2];
                }
                self::assertTrue($sdk->setDatafile($update, $replace));
                $this->assertAffected($events[0], [$replace ? 'source' : 'added', 'map', 'alias']);
            } finally { $sdk->close(); }
        }
    }
}
