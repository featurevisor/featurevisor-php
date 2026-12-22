<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Refinement;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** What the tutorial loop's second round changed, which the shared fixtures do not pin. */
final class SchemasRoundTwoTest extends TestCase
{
    /**
     * @param array<string, mixed> $schemas
     * @param array<string, mixed> $context
     */
    private static function instance(array $schemas, array $context = []): Featurevisor
    {
        $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => $schemas];
        return Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'context' => $context, 'logLevel' => 'fatal']);
    }

    /** @return array<string, mixed> */
    private static function payment(): array
    {
        return ['payment' => [
            'hash' => 'p1', 'type' => 'object',
            'properties' => ['method' => ['type' => 'string'], 'vat' => ['type' => 'string'], 'emails' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string']]]]],
            'mutations' => [['key' => 'business', 'conditions' => [['attribute' => 'accountType', 'operator' => 'equals', 'value' => 'business']],
                'operations' => [['op' => 'set', 'path' => ['properties', 'company'], 'value' => ['type' => 'string']]]]],
        ]];
    }

    public function testAChecksFieldMustBeOneTheValuesRulesHaveNow(): void
    {
        $calls = [];
        $check = static function (string $name) use (&$calls): Refinement {
            return new Refinement(key: $name, path: 'company', check: function () use (&$calls, $name) { $calls[] = $name; return true; });
        };
        $guest = Schemas::create(self::instance(self::payment(), ['accountType' => 'guest']))->get('payment', refine: [$check('company')]);
        $guest->validate(['company' => 'Acme']);
        self::assertSame([], $calls);
        $business = Schemas::create(self::instance(self::payment(), ['accountType' => 'business']))->get('payment', refine: [$check('company')]);
        $business->validate(['company' => 'Acme']);
        self::assertSame(['company'], $calls);
    }

    public function testACheckThatReadsItsFieldAcrossRowsListsTheOtherRows(): void
    {
        $handle = Schemas::create(self::instance(self::payment()))->get('payment', refine: [
            new Refinement(key: 'unique', path: 'emails[].email', check: fn() => true, reads: ['emails[].email']),
        ]);
        self::assertSame(['emails[].email'], $handle->dependents('emails.1.email'));
    }

    public function testParamsThatAreNotJsonValuesFailTheCheckClosed(): void
    {
        $reported = [];
        $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => self::payment()];
        $f = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile), 'logLevel' => 'error', 'onDiagnostic' => static function (array $diagnostic) use (&$reported): void { $reported[] = $diagnostic; }]);
        $handle = Schemas::create($f)->get('payment', refine: [
            new Refinement(key: 'dated', path: 'method', check: fn() => ['params' => ['when' => new \DateTimeImmutable()]]),
        ]);
        $result = $handle->validate(['method' => 'card']);
        self::assertSame(['refineError'], array_map(static fn($issue): string => $issue->code, $result->issues));
        $codes = array_map(static fn(array $diagnostic): string => $diagnostic['code'], $reported);
        self::assertContains('schema_check_error', $codes);
    }

    public function testSubscribeFollowsTheVersionAContextTheRulesReadIncluded(): void
    {
        $schemas = ['limit' => [
            'hash' => 'l1', 'type' => 'object', 'properties' => ['deposit' => ['type' => 'integer', 'maximum' => 10]],
            'mutations' => [['key' => 'big', 'conditions' => [['attribute' => 'plan', 'operator' => 'equals', 'value' => 'paid']],
                'operations' => [['op' => 'set', 'path' => ['properties', 'deposit', 'maximum'], 'value' => 100]]]],
        ]];
        $f = self::instance($schemas, ['plan' => 'free']);
        $handle = Schemas::create($f)->get('limit');
        $heard = 0;
        $stop = $handle->subscribe(function () use (&$heard): void { $heard++; });
        $f->setContext(['locale' => 'nl']);
        self::assertSame(0, $heard);
        $f->setContext(['plan' => 'paid']);
        self::assertSame(1, $heard);
        $stop();
        $f->setContext(['plan' => 'free']);
        self::assertSame(1, $heard);
    }

    public function testFieldTakesARowsIndexAsAWholeNumber(): void
    {
        $handle = Schemas::create(self::instance(self::payment()))->get('payment')->field('emails');
        self::assertSame($handle->field('1')->path(), $handle->field(1)->path());
        $this->expectException(\TypeError::class);
        $handle->field(-1);
    }

    public function testAnOpenObjectsValueIssueCarriesItsKey(): void
    {
        $schemas = ['sizes' => ['hash' => 's1', 'type' => 'object', 'properties' => ['sizes' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer', 'maximum' => 9]]]]];
        $handle = Schemas::create(self::instance($schemas))->get('sizes');
        self::assertSame('s', $handle->validate(['sizes' => ['s' => 10]])->issues[0]->params['key']);
        self::assertSame('m', $handle->field('sizes.m')->validate(12)->issues[0]->params['key']);
    }
}
