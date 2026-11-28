<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

/** Runs conformance/sdk-events.json: the keys of context_set and the segments of datafile_set. */
final class EventsConformanceTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../conformance/sdk-events.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.sdk-events', $fixture['kind']);
        self::assertSame(1, $fixture['schemaVersion']);
        return $fixture;
    }

    /**
     * Event details read as JSON, with their lists sorted, since key order differs across
     * platforms, and their maps by key.
     *
     * @param mixed $details
     * @return mixed
     */
    private static function unordered($details)
    {
        $copy = json_decode(json_encode($details, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        foreach (['keys', 'features', 'variables', 'segments'] as $field) {
            if (isset($copy[$field]) && is_array($copy[$field])) sort($copy[$field]);
        }
        if (isset($copy['sections']) && is_array($copy['sections'])) {
            foreach ($copy['sections'] as &$entries) sort($entries);
            unset($entries);
        }
        return self::byKey($copy);
    }

    /** @param mixed $value @return mixed */
    private static function byKey($value)
    {
        if (!is_array($value)) return $value;
        if ($value !== [] && array_keys($value) !== range(0, count($value) - 1)) ksort($value);
        return array_map([self::class, 'byKey'], $value);
    }

    public function testContextSetListsTheKeysItChanged(): void
    {
        foreach (self::fixture()['contextCases'] as $case) {
            $root = Featurevisor::createFeaturevisor(['context' => $case['context'], 'logLevel' => 'fatal']);
            $child = $root->spawn($case['childContext'] ?? []);
            $events = [];
            $root->on('context_set', function (array $details) use (&$events): void { $events[] = $details; });
            $child->on('context_set', function (array $details) use (&$events): void { $events[] = $details; });

            foreach ($case['operations'] as $index => $operation) {
                $events = [];
                $target = $operation['target'] === 'child' ? $child : $root;
                $target->setContext($operation['context'], $operation['replace']);
                self::assertSame([self::unordered($operation['expect'])], array_map([self::class, 'unordered'], $events),
                    $case['name'].': operation '.$index);
            }
        }
    }

    public function testDatafileSetListsTheSegmentsItChanged(): void
    {
        foreach (self::fixture()['datafileCases'] as $case) {
            $options = ['logLevel' => 'fatal'];
            if (isset($case['initial'])) $options['datafile'] = json_encode($case['initial']['datafile'], JSON_THROW_ON_ERROR);
            $f = Featurevisor::createFeaturevisor($options);
            $events = [];
            $f->on('datafile_set', function (array $details) use (&$events): void { $events[] = $details; });

            foreach ($case['operations'] as $index => $operation) {
                $events = [];
                self::assertTrue($f->setDatafile(json_encode($operation['datafile'], JSON_THROW_ON_ERROR), $operation['replace']));
                self::assertSame([self::unordered($operation['expect'])], array_map([self::class, 'unordered'], $events),
                    $case['name'].': operation '.$index);
            }
        }
    }

    public function testContextSetComparesPhpValuesAsAnApplicationReadsThem(): void
    {
        $f = Featurevisor::createFeaturevisor(['context' => ['age' => 30, 'beta' => true, 'tags' => ['a', 'b']], 'logLevel' => 'fatal']);
        $keys = [];
        $f->on('context_set', function (array $details) use (&$keys): void { $keys[] = $details['keys']; });

        // An int and a float holding the same number keep their value, and a bool is never a number.
        $f->setContext(['age' => 30.0, 'beta' => 1]);
        // A list keeps its order, and an associative array is not a list.
        $f->setContext(['tags' => ['b', 'a']]);
        $f->setContext(['tags' => ['x' => 'b', 'y' => 'a']]);

        self::assertSame(['beta'], $keys[0]);
        self::assertSame(['tags'], $keys[1]);
        self::assertSame(['tags'], $keys[2]);
    }

    public function testContextSetWorksTheKeysOutOnlyForSomeoneWhoReadsThem(): void
    {
        $diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            'logLevel' => 'debug',
            'onDiagnostic' => function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; },
        ]);
        $f->setContext(['country' => 'nl']);
        $contextSet = array_values(array_filter($diagnostics, fn (array $diagnostic) => $diagnostic['code'] === 'context_set'));
        self::assertSame(['country'], $contextSet[0]['details']['keys']);
    }
}
