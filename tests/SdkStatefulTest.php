<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class SdkStatefulTest extends TestCase
{
    /** @param array<int, array<string, mixed>> $events @return array<int, array<string, mixed>> */
    private function normalizeEvents(array $events): array
    {
        foreach ($events as &$event) {
            // The historical stateful cases predate segments and sections in datafile_set,
            // which the events and sections conformance fixtures pin instead.
            unset($event['details']['sections'], $event['details']['segments']);
            foreach (['features', 'variables'] as $key) {
                if (isset($event['details'][$key])) sort($event['details'][$key], SORT_STRING);
            }
        }
        unset($event);
        return $events;
    }

    /** @param array<int, array<string, mixed>> $diagnostics */
    private function hasDiagnosticCode(array $diagnostics, string $code): bool
    {
        foreach ($diagnostics as $diagnostic) {
            if (($diagnostic['code'] ?? null) === $code) return true;
        }
        return false;
    }

    public function testAllStatefulCasesAndOperations(): void
    {
        $fixture = json_decode(
            file_get_contents(__DIR__.'/../conformance/sdk-stateful.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('featurevisor.sdk-stateful', $fixture['kind']);
        self::assertSame(1, $fixture['schemaVersion']);
        self::assertIsArray($fixture['cases']);
        self::assertNotEmpty($fixture['cases']);

        foreach ($fixture['cases'] as $case) {
            $diagnostics = [];
            $events = [];
            $targets = [
                'root' => Featurevisor::createFeaturevisor([
                    'datafile' => $case['initial']['datafile'],
                    'context' => $case['initial']['context'] ?? [],
                    'logLevel' => 'error',
                    'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void {
                        $diagnostics[] = $diagnostic;
                    },
                ]),
            ];
            $watch = static function (string $targetName) use (&$targets, &$events): void {
                foreach (['datafile_set', 'sticky_features_set', 'sticky_variables_set'] as $eventName) {
                    $targets[$targetName]->on(
                        $eventName,
                        static function (array $details) use (&$events, $targetName, $eventName): void {
                            $events[] = [
                                'target' => $targetName,
                                'name' => $eventName,
                                'details' => $details,
                            ];
                        }
                    );
                }
            };
            $watch('root');

            try {
                foreach ($case['operations'] as $operation) {
                    $events = [];
                    $diagnostics = [];
                    $error = null;
                    try {
                        switch ($operation['action']) {
                            case 'setDatafile':
                                $targets[$operation['target']]->setDatafile(
                                    $operation['datafile'],
                                    $operation['replace']
                                );
                                break;
                            case 'spawn':
                                $targets[$operation['target']] = $targets[$operation['parent']]->spawn(
                                    $operation['context'] ?? [],
                                    $operation['options'] ?? []
                                );
                                $watch($operation['target']);
                                break;
                            case 'setStickyFeatures':
                                $targets[$operation['target']]->setStickyFeatures(
                                    $operation['stickyFeatures'],
                                    $operation['replace']
                                );
                                break;
                            case 'setStickyVariables':
                                $targets[$operation['target']]->setStickyVariables(
                                    $operation['stickyVariables'],
                                    $operation['replace']
                                );
                                break;
                            default:
                                self::fail('Unsupported fixture action: '.$operation['action']);
                        }
                    } catch (\Throwable $caught) {
                        $error = $caught;
                    }

                    $expected = $operation['expect'];
                    self::assertEquals(
                        $this->normalizeEvents($expected['events']),
                        $this->normalizeEvents($events),
                        $case['name']
                    );
                    if (isset($expected['error'])) {
                        self::assertTrue(
                            $this->hasDiagnosticCode($diagnostics, $expected['error']['code']),
                            $case['name']
                        );
                        self::assertNull($error, $case['name']);
                    } else {
                        self::assertNull($error, $case['name']);
                    }

                    foreach ($expected['results'] as $result) {
                        $actual = $targets[$result['target']]->{$result['method']}(...$result['args']);
                        self::assertSame($result['value'], $actual, $case['name']);
                    }
                }
            } finally {
                foreach (array_reverse($targets, true) as $name => $target) {
                    if ($name !== 'root') $target->close();
                }
                $targets['root']->close();
            }
        }
    }
}
