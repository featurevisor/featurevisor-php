<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class SetDatafileResultTest extends TestCase
{
    private function datafile(string $key = 'original', string $revision = '1'): array
    {
        return [
            'schemaVersion' => '2', 'revision' => $revision,
            'segments' => [$key => ['conditions' => '*']],
            'features' => [$key => ['hash' => $key, 'bucketBy' => 'userId', 'traffic' => [
                ['key' => 'all', 'segments' => '*', 'percentage' => 100000],
            ]]],
            'variables' => [$key => ['hash' => $key, 'type' => 'string', 'defaultValue' => $key]],
        ];
    }

    public function testAcceptsNativeAndJsonMergeReplacementAndUnchanged(): void
    {
        foreach ([false, true] as $json) {
            foreach ([false, true] as $replace) {
                $sdk = Featurevisor::createFeaturevisor(['datafile' => $this->datafile(), 'logLevel' => 'fatal']);
                $child = $sdk->spawn();
                $events = [];
                $sdk->on('datafile_set', function ($event) use (&$events) { $events[] = $event; });
                $incoming = $this->datafile('next', '2');
                $original = $incoming;
                $input = $json ? json_encode($incoming, JSON_THROW_ON_ERROR) : $incoming;
                self::assertTrue($replace ? $sdk->setDatafile($input, true) : $sdk->setDatafile($input));
                self::assertSame($original, $incoming);
                self::assertSame('2', $sdk->getRevision());
                self::assertSame($replace ? ['next'] : ['original', 'next'], $sdk->getFeatureKeys());
                self::assertSame($replace ? ['next'] : ['original', 'next'], $sdk->getVariableKeys());
                self::assertSame($replace, $sdk->getSegment('original') === null);
                self::assertTrue($child->isEnabled('next'));
                self::assertSame('next', $child->getVariable('next'));
                self::assertCount(1, $events);
                self::assertSame([
                    'revision' => '2', 'previousRevision' => '1', 'revisionChanged' => true,
                    'features' => $replace ? ['original', 'next'] : ['next'],
                    'variables' => $replace ? ['original', 'next'] : ['next'],
                    'segments' => $replace ? ['original', 'next'] : ['next'], 'replaced' => $replace, 'sections' => [],
                ], $events[0]);
                self::assertTrue($sdk->setDatafile($input, $replace));
                self::assertCount(2, $events);
                self::assertSame([
                    'revision' => '2', 'previousRevision' => '2', 'revisionChanged' => false,
                    'features' => [], 'variables' => [], 'segments' => [], 'replaced' => $replace, 'sections' => [],
                ], $events[1]);
                $child->close();
                $sdk->close();
            }
        }
    }

    public function testAcceptsEmptyDatafilesAndChangedContentWithTheSameRevision(): void
    {
        $sdk = Featurevisor::createFeaturevisor(['logLevel' => 'fatal']);
        $empty = ['schemaVersion' => '2', 'revision' => '1', 'segments' => [], 'features' => []];
        self::assertTrue($sdk->setDatafile($empty));
        self::assertTrue($sdk->setDatafile('{"schemaVersion":"2","revision":"1","segments":{},"features":{}}'));
        self::assertTrue($sdk->setDatafile($this->datafile(), true));
        self::assertTrue($sdk->isEnabled('original'));
        self::assertTrue($sdk->setDatafile($empty, true));
        self::assertSame([], $sdk->getFeatureKeys());
        self::assertSame([], $sdk->getVariableKeys());
        self::assertSame('1', $sdk->getRevision());
        $sdk->close();
    }

    public function testRejectionPreservesStateAndReportsOnceAtEachLogLevel(): void
    {
        $invalid = ['{', 'null', '[]', null, false, 1, [],
            array_replace($this->datafile(), ['schemaVersion' => 2]),
            array_replace($this->datafile(), ['revision' => 2]),
            array_replace($this->datafile(), ['segments' => false]),
            array_replace($this->datafile(), ['features' => false]),
            array_replace($this->datafile(), ['variables' => false])];
        foreach (['info', 'fatal'] as $level) {
            $diagnostics = $events = $errors = [];
            $sdk = Featurevisor::createFeaturevisor([
                'datafile' => $this->datafile(), 'logLevel' => $level,
                'onDiagnostic' => function ($diagnostic) use (&$diagnostics) { $diagnostics[] = $diagnostic; },
            ]);
            $child = $sdk->spawn();
            $diagnostics = [];
            $sdk->on('datafile_set', function ($event) use (&$events) { $events[] = $event; });
            $sdk->on('error', function ($event) use (&$errors) { $errors[] = $event; });
            foreach ($invalid as $input) {
                foreach ([false, true] as $replace) {
                    self::assertFalse($sdk->setDatafile($input, $replace));
                    self::assertSame('1', $sdk->getRevision());
                    self::assertSame(['original'], $sdk->getFeatureKeys());
                    self::assertNotNull($sdk->getSegment('original'));
                    self::assertTrue($child->isEnabled('original'));
                    self::assertSame('original', $child->getVariable('original'));
                    $error = $errors[count($errors) - 1]['diagnostic'];
                    self::assertSame('invalid_datafile', $error['code']);
                    self::assertSame('Could not parse datafile', $error['message']);
                    self::assertInstanceOf(\Throwable::class, $error['originalError']);
                }
            }
            self::assertSame([], $events);
            self::assertCount(count($invalid) * 2, $errors);
            self::assertCount($level === 'info' ? count($invalid) * 2 : 0, $diagnostics);
            self::assertTrue($sdk->setDatafile($this->datafile(), true));
            $child->close();
            $sdk->close();
        }
    }

    public function testClosedReturnsFalseWithoutParsingOrDiagnostics(): void
    {
        $diagnostics = [];
        $sdk = Featurevisor::createFeaturevisor([
            'datafile' => $this->datafile(),
            'onDiagnostic' => function ($diagnostic) use (&$diagnostics) { $diagnostics[] = $diagnostic; },
        ]);
        $sdk->close();
        $diagnostics = [];
        self::assertFalse($sdk->setDatafile($this->datafile('next', '2')));
        self::assertFalse($sdk->setDatafile('{', true));
        self::assertSame('1', $sdk->getRevision());
        self::assertSame([], $diagnostics);
    }

    public function testThrowingCallbacksDoNotChangeAcceptanceOrRejection(): void
    {
        $diagnostics = $events = $errors = [];
        $fail = function ($value) { throw new \RuntimeException('callback failed'); };
        $sdk = Featurevisor::createFeaturevisor([
            'onDiagnostic' => function ($diagnostic) use (&$diagnostics) {
                $diagnostics[] = $diagnostic['code'];
                throw new \RuntimeException('callback failed');
            },
            'modules' => [['name' => 'throwing', 'setup' => function ($api) use ($fail) {
                $api['onDiagnostic']($fail);
            }]],
        ]);
        $diagnostics = [];
        $sdk->on('datafile_set', $fail);
        $sdk->on('datafile_set', function ($event) use (&$events) { $events[] = $event; });
        $sdk->on('error', $fail);
        $sdk->on('error', function ($event) use (&$errors) { $errors[] = $event; });
        self::assertTrue($sdk->setDatafile($this->datafile()));
        self::assertTrue($sdk->setDatafile($this->datafile()));
        self::assertFalse($sdk->setDatafile('{'));
        self::assertSame(['datafile_set', 'datafile_set', 'invalid_datafile'], $diagnostics);
        self::assertCount(2, $events);
        self::assertCount(1, $errors);
        self::assertSame('1', $sdk->getRevision());
        $sdk->close();
    }
}
