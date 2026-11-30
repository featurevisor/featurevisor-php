<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

/** Runs conformance/sdk-sections.json: sections change no evaluation, and modules read them by entry. */
final class SectionsConformanceTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../conformance/sdk-sections.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('featurevisor.sdk-sections', $fixture['kind']);
        self::assertSame(1, $fixture['schemaVersion']);
        return $fixture;
    }

    /** @param mixed $value @return mixed */
    private static function plain($value)
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param mixed $datafile @return string|array<string, mixed> */
    private static function input($datafile, bool $json)
    {
        if (is_string($datafile)) return $datafile;
        return $json ? json_encode($datafile, JSON_THROW_ON_ERROR) : $datafile;
    }

    public function testSectionsChangeNoEvaluation(): void
    {
        foreach (self::fixture()['evaluationCases'] as $case) {
            foreach ([true, false] as $json) {
                $f = Featurevisor::createFeaturevisor([
                    'datafile' => self::input($case['datafile'], $json),
                    'context' => $case['context'] ?? [],
                    'logLevel' => 'fatal',
                ]);
                for ($round = 0; $round < 2; $round++) {
                    foreach ($case['results'] as $result) {
                        $args = $result['args'];
                        switch ($result['method']) {
                            case 'isEnabled': $actual = $f->isEnabled($args[0]); break;
                            case 'getVariation': $actual = $f->getVariation($args[0]); break;
                            default: $actual = $f->getVariable(...$args);
                        }
                        self::assertSame(self::plain($result['value']), self::plain($actual), $case['name'].': '.$result['method'].' '.json_encode($args));
                    }
                }
            }
        }
    }

    public function testSectionsAreCarriedThroughMergeAndReplace(): void
    {
        foreach (self::fixture()['carriageCases'] as $case) {
            foreach ([true, false] as $json) {
                $label = $case['name'].($json ? ' (JSON text)' : ' (arrays)');
                $f = Featurevisor::createFeaturevisor(['datafile' => self::input($case['initial']['datafile'], $json), 'logLevel' => 'fatal']);
                $api = null;
                $f->addModule(['name' => 'sections', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
                $events = [];
                $f->on('datafile_set', function (array $details) use (&$events): void { $events[] = $details; });

                $check = function (array $expected, ?array $details) use (&$api, $label): void {
                    if (array_key_exists('sections', $expected)) {
                        $actual = $details['sections'];
                        $wanted = $expected['sections'];
                        ksort($actual);
                        ksort($wanted);
                        self::assertSame(array_keys($wanted), array_keys($actual), $label.': sections');
                        foreach ($wanted as $name => $keys) {
                            sort($keys);
                            $changed = $actual[$name];
                            sort($changed);
                            self::assertSame($keys, $changed, $label.': changed entries of '.$name);
                        }
                    }
                    foreach ($expected['entryKeys'] ?? [] as $section => $keys) {
                        $actual = $api['getEntryKeys']($section);
                        sort($keys);
                        sort($actual);
                        self::assertSame($keys, $actual, $label.': entry keys of '.$section);
                    }
                    foreach ($expected['entries'] ?? [] as $entry) {
                        self::assertSame(self::plain($entry['value']), self::plain($api['getEntry']($entry['section'], $entry['key'])), $label.': '.json_encode($entry));
                    }
                };

                $check($case['expectInitial'], null);
                foreach ($case['operations'] as $operation) {
                    self::assertSame('setDatafile', $operation['action']);
                    self::assertTrue($f->setDatafile(self::input($operation['datafile'], $json), $operation['replace']), $label);
                    $check($operation['expect'], $events[count($events) - 1]);
                }
            }
        }
    }

    public function testJsonObjectsInSectionsStayObjects(): void
    {
        $f = Featurevisor::createFeaturevisor([
            'datafile' => '{"schemaVersion":"4","revision":"1","segments":{},"features":{},"schemas":{"signUp":{"hash":"s1","default":{},"enum":[[]]}},"note":"carried"}',
            'logLevel' => 'fatal',
        ]);
        $api = null;
        $f->addModule(['name' => 'sections', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        $entry = $api['getEntry']('schemas', 'signUp');
        self::assertInstanceOf(\stdClass::class, $entry);
        self::assertInstanceOf(\stdClass::class, $entry->default);
        self::assertSame([[]], $entry->enum);
        // A top level value that is not an object is no section.
        self::assertSame([], $api['getEntryKeys']('note'));
        self::assertNull($api['getEntry']('features', 'anything'));
    }
}
