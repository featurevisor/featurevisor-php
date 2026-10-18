<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use PHPUnit\Framework\TestCase;

final class NativeTimestampTest extends TestCase
{
    private function dateMatches($actual, string $operator, $expected): bool
    {
        return Conditions::allConditionsAreMatched(
            [['attribute' => 'date', 'operator' => $operator, 'value' => $expected]],
            ['date' => $actual],
            static function (): string { throw new \LogicException('No regex expected'); },
            static function (): void { throw new \LogicException('No diagnostic expected'); }
        );
    }

    public function testNativePrecisionAndOffsets(): void
    {
        foreach (['2026-01-01T00:00:00.000Z', '1969-12-31T23:59:59.999Z'] as $stamp) {
            $boundary = new \DateTimeImmutable($stamp);
            foreach (['DateTime', 'DateTimeImmutable'] as $type) {
                foreach (['-14:00', '+00:00', '+14:00'] as $offset) {
                    $host = new $type(str_replace('Z', '999Z', $stamp));
                    $host = $host->setTimezone(new \DateTimeZone($offset));
                    $before = $host->format('Y-m-d\TH:i:s.uP');
                    foreach (['before', 'after'] as $operator) {
                        self::assertFalse($this->dateMatches($host, $operator, $stamp));
                        self::assertSame($operator === 'before', $this->dateMatches($host, $operator, $boundary->modify('+1 millisecond')->format('Y-m-d\TH:i:s.uP')));
                        self::assertSame($operator === 'after', $this->dateMatches($host, $operator, $boundary->modify('-1 millisecond')->format('Y-m-d\TH:i:s.uP')));
                    }
                    self::assertSame($before, $host->format('Y-m-d\TH:i:s.uP'));
                }
            }
        }
    }

    public function testNativeBoundsAndInvalidOperands(): void
    {
        self::assertTrue($this->dateMatches(new \DateTimeImmutable('0001-01-01T00:00:00Z'), 'before', '2026-01-01T00:00:00Z'));
        self::assertTrue($this->dateMatches(new \DateTimeImmutable('9999-12-31T23:59:59.999999Z'), 'after', '2026-01-01T00:00:00Z'));
        $invalid = ['2026-01-01', '2026-01-01T00:00:00', 1767225600000, null, new \stdClass()];
        foreach ([
            '0000-12-31T23:00:00-01:00', '+10000-01-01T00:00:00+01:00',
            '0001-01-01T00:00:00+01:00', '9999-12-31T23:59:59-01:00',
            '2026-01-01T00:00:00+14:01', '2026-01-01T00:00:00-15:00'
        ] as $stamp) {
            $invalid[] = new \DateTimeImmutable($stamp);
            $invalid[] = new \DateTime($stamp);
        }
        foreach ($invalid as $actual) {
            foreach (['before', 'after'] as $operator) {
                self::assertFalse($this->dateMatches($actual, $operator, '2026-01-01T00:00:00Z'));
                self::assertFalse($this->dateMatches(new \DateTimeImmutable('2026-01-01T00:00:00Z'), $operator, $actual));
            }
        }
    }
}
