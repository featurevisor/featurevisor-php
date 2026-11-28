<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Events;
use PHPUnit\Framework\TestCase;

final class IncrementalDependencyIndexTest extends TestCase
{
    /**
     * The dependency index these tests inspect exists for datafile_set details, which a
     * listener reads, so every instance here has one.
     *
     * @param array<string, mixed> $options
     */
    private static function create(array $options): Featurevisor
    {
        $sdk = Featurevisor::createFeaturevisor($options);
        $sdk->on('datafile_set', function (array $details): void {});
        return $sdk;
    }

    public function testReplacementReusePreservesOrderRemovalsAndSameHashEdgesInBothSchemas(): void
    {
        foreach (['2', '4'] as $schema) {
            $datafile = $this->datafile();
            $datafile['schemaVersion'] = $schema;
            $entity = ['hash' => 'same', 'conditions' => ['variable' => 'source', 'operator' => 'notNull']];
            $datafile['features'] = ['first' => $entity, 'second' => $entity, 'removed' => $entity];
            $datafile['variables'] = ['source' => ['hash' => '1', 'type' => 'integer', 'defaultValue' => 1],
                'other' => ['hash' => '1', 'type' => 'integer', 'defaultValue' => 1],
                'alias' => ['hash' => 'same', 'compose' => 'source'],
                'hashless' => ['type' => 'integer', 'defaultValue' => 0]];
            $sdk = self::create(['datafile' => $datafile, 'logLevel' => 'fatal']);
            try {
                self::assertTrue($sdk->setDatafile($datafile));
                $events = [];
                $sdk->on('datafile_set', static function ($event) use (&$events): void { $events[] = $event; });
                $datafile['features'] = ['second' => $entity, 'first' => $entity];
                $datafile['revision'] = 'replacement';
                self::assertTrue($sdk->setDatafile($datafile, true));
                self::assertSame(['removed'], $events[0]['features']);
                self::assertSame(['hashless'], $events[0]['variables']);
                $index = new \ReflectionProperty($sdk, 'dependencyIndex');
                $index->setAccessible(true);
                self::assertArrayNotHasKey('["feature","removed"]', $index->getValue($sdk)['owners']);
                $patch = $this->datafile();
                $patch['variables']['source'] = ['hash' => '2', 'type' => 'integer', 'defaultValue' => 2];
                self::assertTrue($sdk->setDatafile($patch));
                self::assertSame(['second', 'first'], $events[1]['features']);
                self::assertSame(['source', 'hashless', 'alias'], $events[1]['variables']);
                $datafile['variables']['source'] = $patch['variables']['source'];
                $datafile['variables']['alias']['compose'] = 'other';
                $datafile['features']['second']['conditions']['variable'] = 'other';
                self::assertTrue($sdk->setDatafile($datafile, true));
                $patch['variables']['source']['hash'] = '3';
                self::assertTrue($sdk->setDatafile($patch));
                self::assertSame(['first'], $events[3]['features']);
                self::assertSame(['source', 'hashless'], $events[3]['variables']);
            } finally { $sdk->close(); }
        }
    }

    public function testReuseDoesNotRetainDiagnosticsOrRemovedEntityCaches(): void
    {
        foreach (['2', '4'] as $schema) foreach ([false, true] as $replace) {
            $diagnostics = [];
            $datafile = $this->datafile();
            $datafile['schemaVersion'] = $schema;
            $datafile['segments']['broken'] = ['conditions' => '{bad'];
            $datafile['features']['removed'] = ['hash' => 'same', 'conditions' => '*'];
            $datafile['variables']['removedVariable'] = ['type' => 'integer', 'defaultValue' => 1];
            $sdk = self::create(['datafile' => $datafile, 'logLevel' => 'error',
                'onDiagnostic' => static function ($item) use (&$diagnostics): void { $diagnostics[] = $item; }]);
            try {
                $sdk->getSegment('broken');
                $sdk->getFeature('removed');
                $sdk->getVariable('removedVariable');
                self::assertCount(1, $diagnostics);
                self::assertTrue($sdk->setDatafile($datafile, $replace));
                $sdk->getSegment('broken');
                $sdk->getSegment('broken');
                self::assertSame(['conditions_parse_error', 'conditions_parse_error'], array_column($diagnostics, 'code'));
                self::assertTrue($sdk->setDatafile($this->datafile(), true));
                $cache = new \ReflectionProperty($sdk, 'entityCache');
                $cache->setAccessible(true);
                self::assertSame([], $cache->getValue($sdk));
                $index = new \ReflectionProperty($sdk, 'dependencyIndex');
                $index->setAccessible(true);
                self::assertSame(['reverse' => [], 'owners' => []], $index->getValue($sdk));
            } finally { $sdk->close(); }
        }
    }

    public function testOnlyIncomingSelectorsAreParsedAfterTheFirstUpdate(): void
    {
        foreach ([10, 500] as $size) {
            $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/support/dependency-index-probe.php') . ' ' . $size);
            self::assertSame([0, 2 * $size + 1, 1, 0, 0, 1, 1], json_decode($output, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function testFullMergeReusesIdenticalDefinitionsButRefreshesSameHashEdges(): void
    {
        $datafile = $this->datafile();
        $datafile['variables'] = [
            'old' => ['hash' => '1', 'type' => 'integer', 'defaultValue' => 1],
            'new' => ['hash' => '1', 'type' => 'integer', 'defaultValue' => 1],
            'alias' => ['hash' => 'same', 'compose' => 'old'],
            'hashless' => ['type' => 'integer', 'defaultValue' => 1],
        ];
        $datafile['segments'] = ['gate' => ['conditions' => ['variable' => 'old', 'operator' => 'equals', 'value' => 1]]];
        $datafile['features'] = ['dependent' => ['hash' => 'same', 'conditions' => 'gate']];
        $sdk = self::create(['datafile' => $datafile, 'logLevel' => 'fatal']);
        $events = [];
        $sdk->on('datafile_set', static function ($event) use (&$events): void { $events[] = $event; });
        self::assertTrue($sdk->setDatafile($datafile));
        self::assertSame([], $events[0]['features']);
        self::assertSame(['hashless'], $events[0]['variables']);
        $datafile['segments']['gate']['conditions']['variable'] = 'new';
        $datafile['variables']['alias']['compose'] = 'new';
        self::assertTrue($sdk->setDatafile($datafile));
        self::assertSame(['dependent'], $events[1]['features']);
        self::assertSame(['hashless'], $events[1]['variables']);
        $patch = $this->datafile();
        $patch['variables'] = ['old' => ['hash' => '2', 'type' => 'integer', 'defaultValue' => 2]];
        self::assertTrue($sdk->setDatafile($patch));
        self::assertSame([], $events[2]['features']);
        self::assertSame(['old', 'hashless'], $events[2]['variables']);
        $patch['variables'] = ['new' => ['hash' => '2', 'type' => 'integer', 'defaultValue' => 2]];
        self::assertTrue($sdk->setDatafile($patch));
        self::assertSame(['dependent'], $events[3]['features']);
        self::assertSame(['new', 'hashless', 'alias'], $events[3]['variables']);
        $sdk->close();
    }

    public function testTraversalRetainsStrictNumericKeysAndDuplicateSeedCounts(): void
    {
        $previous = $this->datafile();
        $previous['features'] = [0 => ['hash' => 'old'], 'dependent' => ['hash' => 'same', 'conditions' => ['feature' => '0']]];
        $previous['variables'] = [0 => ['hash' => 'old'], 'alias' => ['hash' => 'same', 'compose' => '0']];
        $current = $previous;
        $current['features'][0]['hash'] = 'new';
        $current['variables'][0]['hash'] = 'new';
        $cache = null;
        $event = Events::getParamsForDatafileSetEvent($previous, $current, false, $cache, $current);
        self::assertSame([0, '0', 'dependent'], $event['features']);
        self::assertSame([0, '0', 'alias'], $event['variables']);
        $replacement = $current;
        $replacement['features']['added'] = ['hash' => 'same', 'conditions' => ['feature' => '0']];
        $event = Events::getParamsForDatafileSetEvent($current, $replacement, true, $cache, $replacement);
        self::assertSame(['added'], $event['features']);
        $replacement['features'][0]['hash'] = 'next';
        $event = Events::getParamsForDatafileSetEvent($current, $replacement, true, $cache, $replacement);
        self::assertSame([0, 'added', '0', 'dependent'], $event['features']);
        $traverse = new \ReflectionMethod(Events::class, 'addDependencyChanges');
        $traverse->setAccessible(true);
        $features = ['same', 'same', 0];
        $variables = ['same', 'same', 0];
        $traverse->invokeArgs(null, [&$features, &$variables, [], []]);
        self::assertSame(['same', 'same', 0, '0'], $features);
        self::assertSame(['same', 'same', 0, '0'], $variables);
    }

    public function testMergeDoesNotRequireComparableMetadataOrReuseCallerObjects(): void
    {
        $first = [];
        $first['self'] = &$first;
        $second = [];
        $second['self'] = &$second;
        $datafile = $this->datafile();
        $datafile['variables'] = ['value' => ['type' => 'object', 'defaultValue' => (object) ['items' => []], 'metadata' => $first]];
        $sdk = self::create(['datafile' => $datafile, 'logLevel' => 'fatal']);
        $datafile['variables']['value']['metadata'] = $second;
        self::assertTrue($sdk->setDatafile($datafile));
        $replacement = (object) ['items' => []];
        $datafile['variables']['value']['defaultValue'] = $replacement;
        self::assertTrue($sdk->setDatafile($datafile));
        $stored = new \ReflectionProperty($sdk, 'datafile');
        $stored->setAccessible(true);
        self::assertSame($replacement, $stored->getValue($sdk)['variables']['value']['defaultValue']);
        $value = $sdk->evaluateVariable('value')['variableValue'];
        self::assertInstanceOf(\stdClass::class, $value);
        self::assertNotSame($replacement, $value);
        self::assertSame([], $value->items);
        $sdk->close();
    }

    public function testReusedEdgesRetainIncomingTraversalOrder(): void
    {
        $datafile = $this->datafile();
        $entity = ['hash' => 'same', 'conditions' => ['variable' => 'source', 'operator' => 'equals', 'value' => 1]];
        $datafile['features'] = ['first' => $entity, 'second' => $entity];
        $datafile['variables'] = ['source' => ['hash' => '1', 'type' => 'integer', 'defaultValue' => 1],
            'hashless' => ['type' => 'integer', 'defaultValue' => 1]];
        $sdk = self::create(['datafile' => $datafile, 'logLevel' => 'fatal']);
        self::assertTrue($sdk->setDatafile($datafile));
        $datafile['features'] = ['second' => $entity, 'first' => $entity];
        self::assertTrue($sdk->setDatafile($datafile));
        $events = [];
        $sdk->on('datafile_set', static function ($event) use (&$events): void { $events[] = $event; });
        $patch = $this->datafile();
        $patch['variables'] = ['source' => ['hash' => '2', 'type' => 'integer', 'defaultValue' => 2]];
        self::assertTrue($sdk->setDatafile($patch));
        self::assertSame(['second', 'first'], $events[0]['features']);
        self::assertSame(['source', 'hashless'], $events[0]['variables']);
        $sdk->close();
    }

    public function testLargeFanoutAndCyclesKeepExactKeysAcrossReentrantUpdates(): void
    {
        $datafile = $this->datafile();
        $datafile['variables'] = ['source' => ['hash' => '1', 'type' => 'integer', 'defaultValue' => 1]];
        for ($i = 0; $i < 500; $i++) {
            $datafile['features']['f'.$i] = ['hash' => 'same', 'conditions' => ['variable' => 'source', 'operator' => 'equals', 'value' => 1]];
            $datafile['variables']['v'.$i] = ['hash' => 'same', 'compose' => $i === 0 ? 'source' : 'v'.($i - 1)];
        }
        $sdk = self::create(['datafile' => $datafile, 'logLevel' => 'fatal']);
        $events = [];
        $sdk->on('datafile_set', function ($event) use (&$events, $sdk): void {
            $events[] = $event;
            if (count($events) === 1) {
                self::assertSame('2', $sdk->getRevision());
                $patch = $this->datafile();
                $patch['revision'] = '3';
                $patch['variables'] = ['v0' => ['hash' => 'same', 'compose' => 'v499']];
                self::assertTrue($sdk->setDatafile($patch));
            }
        });
        $patch = $this->datafile();
        $patch['revision'] = '2';
        $patch['variables'] = ['source' => ['hash' => '2', 'type' => 'integer', 'defaultValue' => 2]];
        self::assertTrue($sdk->setDatafile($patch));
        self::assertSame(array_keys($datafile['features']), $events[0]['features']);
        self::assertSame(array_keys($datafile['variables']), $events[0]['variables']);
        self::assertSame([], $events[1]['features']);
        self::assertSame([], $events[1]['variables']);
        $patch['variables']['source']['hash'] = '3';
        self::assertTrue($sdk->setDatafile($patch));
        self::assertSame(array_keys($datafile['features']), $events[2]['features']);
        self::assertSame(['source'], $events[2]['variables']);
        $sdk->close();
    }

    public function testOldThenNewTraversalDoesNotMixGraphGenerations(): void
    {
        $old = $this->datafile();
        $old['features'] = [
            'bridge' => ['hash' => 'same', 'conditions' => '*'],
            'unaffected' => ['hash' => 'same', 'conditions' => ['feature' => 'bridge']],
        ];
        $sdk = self::create(['datafile' => $old, 'logLevel' => 'fatal']);
        $events = [];
        $sdk->on('datafile_set', static function ($event) use (&$events): void { $events[] = $event; });
        $patch = $this->datafile();
        $patch['variables'] = ['source' => ['hash' => 'new', 'type' => 'integer', 'defaultValue' => 1]];
        $patch['features'] = [
            'bridge' => ['hash' => 'same', 'conditions' => ['variable' => 'source', 'operator' => 'equals', 'value' => 1]],
            'unaffected' => ['hash' => 'same', 'conditions' => '*'],
        ];
        self::assertTrue($sdk->setDatafile($patch));
        self::assertSame(['bridge'], $events[0]['features']);
        self::assertTrue($sdk->setDatafile($this->datafile(), true));
        self::assertSame(['bridge', 'unaffected'], $events[1]['features']);
        $index = new \ReflectionProperty($sdk, 'dependencyIndex');
        $index->setAccessible(true);
        self::assertSame(['reverse' => [], 'owners' => []], $index->getValue($sdk));
        $sdk->close();
        self::assertNull($index->getValue($sdk));
    }

    private function datafile(): array
    {
        return ['schemaVersion' => '4', 'revision' => 'test', 'features' => [], 'segments' => [], 'variables' => []];
    }
}
