<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use Featurevisor\Internal\JsonValues;
use PHPUnit\Framework\TestCase;

/**
 * Runs conformance/conditions-today.json: how every operator answers a comparison
 * with a literal value, with the attribute present, missing, null and of another
 * type. Comparisons with a literal value keep these answers.
 */
final class ConditionsTodayConformanceTest extends TestCase
{
    /** @return array{0: array<int, \stdClass>, 1: \stdClass} */
    private static function fixture(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../conformance/conditions-today.json'), false, 512, JSON_THROW_ON_ERROR);
        return [$fixture->cases, $fixture];
    }

    public function testFixtureVersion(): void
    {
        [$cases, $fixture] = self::fixture();
        self::assertSame(1, $fixture->version);
        self::assertCount(168, $cases);
    }

    public function testEveryCaseThroughTheConditionMatcher(): void
    {
        [$cases] = self::fixture();
        $regex = static fn(string $pattern, string $flags): string => '~'.str_replace('~', '\\~', $pattern).'~'.$flags;
        foreach ($cases as $case) {
            // Decoded as a datafile's conditions are, objects kept where they are values.
            $condition = JsonValues::normalizeConditionsValue($case->condition);
            self::assertSame($case->expected, Conditions::allConditionsAreMatched($condition, get_object_vars($case->context), $regex), $case->name);
        }
    }

    public function testEveryCaseThroughAnInstance(): void
    {
        [$cases] = self::fixture();
        foreach ($cases as $case) {
            $datafile = ['schemaVersion' => '4', 'revision' => 'today', 'segments' => new \stdClass(), 'features' => ['subject' => [
                'bucketBy' => 'userId',
                'traffic' => [['key' => 'subject', 'conditions' => $case->condition, 'percentage' => 100000]],
            ]]];
            $f = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'logLevel' => 'fatal']);
            self::assertSame('today', $f->getRevision(), $case->name);
            $context = array_merge(get_object_vars($case->context), ['userId' => 'user-1']);
            for ($round = 0; $round < 2; $round++) {
                self::assertSame($case->expected, $f->isEnabled('subject', $context), $case->name);
            }
        }
    }
}
