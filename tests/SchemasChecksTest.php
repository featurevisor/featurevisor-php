<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Refinement;
use Featurevisor\Schemas\OptionSource;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** What the shared fixtures cannot hold of checks in code, versions and what fails closed. */
final class SchemasChecksTest extends TestCase
{
    /**
     * @param array<string, mixed> $schemas
     * @param array<string, mixed> $segments
     * @param array<string, mixed> $context
     */
    private static function instance(array $schemas, array $segments = [], array $context = []): Featurevisor
    {
        $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => $segments === [] ? new \stdClass() : $segments, 'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => $schemas];
        return Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'context' => $context, 'logLevel' => 'fatal']);
    }

    /** @return array<string, mixed> */
    private static function order(): array
    {
        return ['order' => [
            'hash' => 'o1', 'type' => 'object',
            'properties' => ['business' => ['type' => 'boolean'], 'iban' => ['type' => 'string'], 'items' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'mutations' => [[
                'key' => 'business', 'conditions' => [['input' => 'business', 'operator' => 'equals', 'value' => true]],
                'operations' => [['op' => 'set', 'path' => ['properties', 'vatNumber'], 'value' => ['type' => 'string', 'annotations' => ['title' => 'VAT number']]]],
            ]],
        ]];
    }

    public function testACheckOnAFieldAMutationAddsHasItsTitle(): void
    {
        $handle = Schemas::create(self::instance(self::order()))->get('order', refine: [
            new Refinement(key: 'vatKnown', path: 'vatNumber', check: fn() => false),
        ]);
        $issue = $handle->validate(['business' => true, 'vatNumber' => 'NL1'])->issues[0];
        self::assertSame('refine', $issue->code);
        self::assertSame('VAT number', $issue->params['title']);
        self::assertSame('VAT number is not valid.', $issue->message);
    }

    public function testChecksGiveParamsAndStopAtTheFirstThatFailsOnAPlace(): void
    {
        $calls = [];
        $handle = Schemas::create(self::instance(self::order()))->get('order', refine: [
            new Refinement(key: 'checksum', path: 'iban', check: function () use (&$calls) { $calls[] = 'checksum'; return ['params' => ['slug' => 'nl', 'refine' => 'no', 'title' => 'no']]; }, message: 'Not {slug}'),
            new Refinement(key: 'registry', path: 'iban', check: function () use (&$calls) { $calls[] = 'registry'; return false; }),
        ]);
        $result = $handle->validate(['iban' => 'x']);
        self::assertSame(['checksum'], $calls);
        self::assertCount(1, $result->issues);
        self::assertSame('Not nl', $result->issues[0]->message);
        self::assertSame('checksum', $result->issues[0]->params['refine']);
        self::assertSame('nl', $result->issues[0]->params['slug']);
        self::assertArrayNotHasKey('title', $result->issues[0]->params);
    }

    public function testReadsAndDependentsIncludeWhatChecksRead(): void
    {
        $handle = Schemas::create(self::instance(self::order()))->get('order', refine: [
            new Refinement(key: 'total', path: 'iban', check: fn() => true, reads: ['items']),
        ], optionSources: [new OptionSource(key: 'vat', path: 'vatNumber', lookup: fn() => true, reads: ['iban'])]);
        self::assertSame(['business', 'iban', 'items'], $handle->reads());
        self::assertSame(['iban'], $handle->dependents('items'));
        self::assertSame(['vatNumber'], $handle->dependents('iban'));
    }

    public function testAVersionFollowsWhatTheRulesReadAndHoldsNoContext(): void
    {
        $schemas = ['signUp' => [
            'hash' => 's1', 'type' => 'object', 'properties' => ['displayName' => ['type' => 'string', 'maxLength' => 10]],
            'mutations' => [['key' => 'paying', 'conditions' => 'paying', 'operations' => [['op' => 'set', 'path' => ['properties', 'displayName', 'maxLength'], 'value' => 80]]]],
        ]];
        $segments = ['paying' => ['conditions' => json_encode([['attribute' => 'plan', 'operator' => 'in', 'value' => ['paid', 'enterprise']]])]];
        $f = self::instance($schemas, $segments, ['plan' => 'free', 'email' => 'user-1@example.com']);
        $handle = Schemas::create($f)->get('signUp');
        $free = $handle->version();
        $f->setContext(['locale' => 'nl']);
        self::assertSame($free, $handle->version());
        $f->setContext(['plan' => 'paid']);
        $paid = $handle->version();
        self::assertNotSame($free, $paid);
        $f->setContext(['plan' => 'enterprise']);
        self::assertSame($paid, $handle->version());
        $view = $handle->withInput([], ['email' => 'user-2@example.com', 'plan' => 'free']);
        self::assertSame($free, $view->version());
        self::assertDoesNotMatchRegularExpression('/example|free|paid/', $view->version());
    }

    public function testAListItemTakesItsListsTitleAndAListsConstraintsHoldItsLimits(): void
    {
        $schemas = ['form' => ['hash' => 'f1', 'type' => 'object', 'properties' => [
            'topics' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => ['type' => 'string', 'enum' => ['a', 'b']], 'annotations' => ['title' => 'Topics']],
        ]]];
        $handle = Schemas::create(self::instance($schemas))->get('form');
        $issue = $handle->validate(['topics' => ['a', 'c']])->issues[0];
        self::assertSame('Topics', $issue->params['title']);
        self::assertSame('Topics must be one of a, b.', $issue->message);
        $field = $handle->field('topics.1')->validate('c')->issues[0];
        self::assertSame('Topics', $field->params['title']);
        $constraints = $handle->field('topics')->constraints();
        self::assertSame([1, 3, true], [$constraints->minItems, $constraints->maxItems, $constraints->multiple]);
        self::assertSame(1, json_decode((string) json_encode($constraints))->minItems);
    }

    public function testAnOptionalObjectNobodyFilledInIsNotThere(): void
    {
        $schemas = ['joint' => ['hash' => 'j1', 'type' => 'object', 'properties' => [
            'name' => ['type' => 'string'],
            'partner' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'country' => ['type' => 'string', 'annotations' => ['default' => 'nl']]], 'required' => ['name']],
        ], 'required' => ['name']]];
        $handle = Schemas::create(self::instance($schemas))->get('joint');
        self::assertEquals(new \stdClass(), $handle->startingValues());
        self::assertTrue($handle->validate(['name' => 'Ada', 'partner' => new \stdClass()])->isValid());
        self::assertFalse($handle->validate(['name' => 'Ada', 'partner' => ['country' => 'de']])->isValid());
        self::assertContains('partner.name', $handle->dependents('partner.country'));
    }

    public function testConditionsTheSdkCannotReadFailTheNodeClosed(): void
    {
        $diagnostics = [];
        $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => ['age' => [
            'hash' => 'a1', 'type' => 'object', 'properties' => ['age' => ['type' => 'integer']], 'required' => [],
            'mutations' => [['key' => 'adult', 'conditions' => [['input' => 'age', 'operator' => 'within', 'value' => [1, 2]]], 'operations' => [['op' => 'append', 'path' => ['required'], 'value' => 'age']]]],
        ]]];
        $f = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile), 'logLevel' => 'error', 'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; }]);
        $result = Schemas::create($f)->validate('age', ['age' => 5]);
        self::assertSame(['refineError'], array_map(static fn(SchemaIssue $issue): string => $issue->code, $result->issues));
        $reported = array_values(array_filter($diagnostics, static fn(array $diagnostic): bool => $diagnostic['code'] === 'schema_keyword_unsupported'));
        self::assertCount(1, $reported);
        self::assertSame('conditions', $reported[0]['details']['keyword']);
        self::assertSame('operator within', $reported[0]['details']['construct']);
    }
}
