<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

/** datafile_set details are worked out only when a listener or an info diagnostic receiver reads them. */
final class DatafileSetDetailsTest extends TestCase
{
    /** @param array<string, mixed> $extra */
    private static function datafile(string $revision, string $country = 'nl', array $extra = []): string
    {
        $traffic = [['key' => 'all', 'conditions' => '*', 'percentage' => 100000]];
        return json_encode(array_replace([
            'schemaVersion' => '4',
            'revision' => $revision,
            'segments' => [
                'netherlands' => ['conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => $country]],
                'benelux' => ['conditions' => ['netherlands']],
            ],
            'features' => [
                'checkout' => ['hash' => 'checkout-1', 'bucketBy' => 'userId', 'conditions' => 'benelux', 'traffic' => $traffic],
                'payments' => ['hash' => 'payments-1', 'bucketBy' => 'userId', 'conditions' => ['feature' => 'checkout'], 'traffic' => $traffic],
                'simple' => ['hash' => 'simple-1', 'bucketBy' => 'userId', 'traffic' => $traffic],
            ],
            'variables' => new \stdClass(),
        ], $extra), JSON_THROW_ON_ERROR);
    }

    /** Whether the instance kept a dependency index, the work a skipped update leaves out. */
    private static function keepsIndex(Featurevisor $f): bool
    {
        $property = new \ReflectionProperty(Featurevisor::class, 'dependencyIndex');
        $property->setAccessible(true);
        return $property->getValue($f) !== null;
    }

    /** @param array<string, mixed> $details @return array<string, mixed> */
    private static function sorted(array $details): array
    {
        foreach (['features', 'variables', 'segments'] as $key) sort($details[$key]);
        return $details;
    }

    public function testAnUpdateNobodyReadsStillAppliesAndReportsNothing(): void
    {
        $diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => self::datafile('1'),
            'logLevel' => 'warn',
            'onDiagnostic' => function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; },
        ]);
        $context = ['userId' => 'user-4', 'country' => 'be'];
        self::assertFalse($f->isEnabled('payments', $context));
        self::assertTrue($f->setDatafile(self::datafile('2', 'be')));
        self::assertTrue($f->setDatafile(self::datafile('3', 'be', ['features' => new \stdClass()])));
        self::assertTrue($f->isEnabled('payments', $context));
        self::assertSame('3', $f->getRevision());
        self::assertSame([], $diagnostics);
        self::assertFalse(self::keepsIndex($f));
    }

    public function testALateListenerReceivesWhatAFreshInstanceWould(): void
    {
        $quiet = Featurevisor::createFeaturevisor(['datafile' => self::datafile('1'), 'logLevel' => 'fatal']);
        $listening = Featurevisor::createFeaturevisor(['datafile' => self::datafile('1'), 'logLevel' => 'fatal']);
        $always = [];
        $listening->on('datafile_set', function (array $details) use (&$always): void { $always[] = $details; });
        foreach ([$quiet, $listening] as $f) {
            $f->setDatafile(self::datafile('2', 'de'));
            $f->setDatafile(self::datafile('3', 'be'), true);
            $f->setDatafile(self::datafile('4', 'be', ['segments' => new \stdClass(), 'features' => new \stdClass()]));
        }
        $late = [];
        $quiet->on('datafile_set', function (array $details) use (&$late): void { $late[] = $details; });
        foreach ([$quiet, $listening] as $f) $f->setDatafile(self::datafile('5', 'lu'));
        self::assertCount(1, $late);
        self::assertSame(self::sorted(end($always)), self::sorted($late[0]));
        self::assertSame(['checkout', 'payments'], self::sorted($late[0])['features']);
        self::assertSame(['netherlands'], self::sorted($late[0])['segments']);
    }

    public function testSetLogLevelInfoBringsTheDiagnosticBack(): void
    {
        $diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => self::datafile('1'),
            'logLevel' => 'warn',
            'onDiagnostic' => function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; },
        ]);
        $f->setDatafile(self::datafile('2', 'de'));
        $f->setLogLevel('info');
        $f->setDatafile(self::datafile('3', 'be'));
        self::assertSame(['datafile_set'], array_column($diagnostics, 'code'));
        self::assertSame('2', $diagnostics[0]['details']['previousRevision']);
    }

    public function testAChildsListenerAndModuleSubscriptionsAtInfoCount(): void
    {
        $f = Featurevisor::createFeaturevisor(['datafile' => self::datafile('1'), 'logLevel' => 'fatal']);
        $child = $f->spawn(['country' => 'be']);
        $events = [];
        $stop = $child->on('datafile_set', function (array $details) use (&$events): void { $events[] = $details; });
        $f->setDatafile(self::datafile('2', 'be'));
        self::assertCount(1, $events);
        self::assertTrue(self::keepsIndex($f));
        $stop();
        $f->setDatafile(self::datafile('3', 'de'));
        self::assertCount(1, $events);
        self::assertFalse(self::keepsIndex($f));

        $api = null;
        $f->addModule(['name' => 'details-test', 'setup' => function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        $warn = [];
        $info = [];
        $stopWarn = $api['onDiagnostic'](function (array $diagnostic) use (&$warn): void { $warn[] = $diagnostic; }, ['logLevel' => 'warn']);
        $f->setDatafile(self::datafile('4', 'be'));
        self::assertSame([], $warn);
        self::assertFalse(self::keepsIndex($f));
        $stopInfo = $api['onDiagnostic'](function (array $diagnostic) use (&$info): void { $info[] = $diagnostic; }, ['logLevel' => 'info']);
        $f->setDatafile(self::datafile('5', 'de'));
        self::assertSame(['datafile_set'], array_column($info, 'code'));
        self::assertTrue(self::keepsIndex($f));
        $stopInfo();
        $stopWarn();
        $f->setDatafile(self::datafile('6', 'be'));
        self::assertCount(1, $info);
        self::assertFalse(self::keepsIndex($f));
    }
}
