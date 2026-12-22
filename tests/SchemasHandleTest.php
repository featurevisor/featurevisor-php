<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Refinement;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** What the shared fixtures cannot hold of a handle: when its checks run, dependents and subscribers. */
final class SchemasHandleTest extends TestCase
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

    /** @return array<string, mixed> */
    private static function contacts(): array
    {
        $on = static fn(string $key, string $input, string $field): array => ['key' => $key, 'conditions' => [['input' => $input, 'operator' => 'equals', 'value' => true]],
            'operations' => [['op' => 'appendUnique', 'path' => ['required'], 'value' => $field]]];
        return ['contacts' => [
            'hash' => 'con1', 'type' => 'object',
            'properties' => [
                'contact' => ['type' => 'string'], 'summary' => ['type' => 'string'],
                'notifications' => ['type' => 'object', 'properties' => ['sms' => ['type' => 'boolean'], 'phone' => ['type' => 'string']], 'mutations' => [$on('smsOn', 'sms', 'phone')]],
                'invites' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'email' => ['type' => 'string']],
                    'mutations' => [['key' => 'named', 'conditions' => [['input' => 'name', 'operator' => 'exists']], 'operations' => [['op' => 'appendUnique', 'path' => ['required'], 'value' => 'email']]]]]],
                'emergencyContacts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['primary' => ['type' => 'boolean']]]],
                'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['qty' => ['type' => 'number']]]],
                'total' => ['type' => 'string'],
            ],
            'mutations' => [$on('smsContact', 'notifications.sms', 'contact')],
        ]];
    }

    private static function contactsHandle(): \Featurevisor\Schemas\SchemaHandle
    {
        return Schemas::create(self::instance(self::contacts()))->get('contacts', refine: [
            new Refinement(key: 'uniqueEmail', path: 'invites[].email', reads: ['invites[].email'], check: fn() => true),
            new Refinement(key: 'summaryFits', path: 'summary', reads: ['invites[].email'], check: fn() => true),
            new Refinement(key: 'onePrimary', path: 'emergencyContacts', reads: ['emergencyContacts[].primary'], check: fn(array $rows): bool => count(array_filter($rows, fn($row) => !empty($row['primary']))) === 1),
            new Refinement(key: 'rowFits', path: 'emergencyContacts[]', reads: ['emergencyContacts[].primary'], check: fn($row): bool => isset($row['primary'])),
            new Refinement(key: 'needsContact', path: 'emergencyContacts', reads: ['contact'], check: fn() => false),
            new Refinement(key: 'totalFits', path: 'total', reads: ['lines'], check: fn() => true),
        ]);
    }

    public function testAFieldsHandleRunsACheckThatReadsOnlyInsideTheField(): void
    {
        $handle = self::contactsHandle();
        $codes = static fn($result): array => array_map(static fn($issue): string => $issue->code, $result->issues);
        self::assertSame(['refine'], $codes($handle->field('emergencyContacts')->validate([['primary' => true], ['primary' => true]])));
        self::assertSame([], $codes($handle->field('emergencyContacts')->validate([['primary' => true]])));
        // A row's handle does not hold the other rows that a read of `[]` names, so it runs none of them.
        self::assertSame([], $codes($handle->field('emergencyContacts.1')->validate(new \stdClass())));
    }

    public function testDependentsAreWhatReadsTheFieldAroundItAndInsideIt(): void
    {
        $handle = self::contactsHandle();
        self::assertSame(['contact', 'notifications.phone'], $handle->dependents('notifications.sms'));
        self::assertSame(['contact'], $handle->dependents('notifications'));
        self::assertSame(['summary'], $handle->dependents('invites'));
        // The unique email check names every row, so it stays for a row and goes for the list's own field.
        self::assertSame(['invites[].email', 'summary'], $handle->dependents('invites.0'));
        self::assertSame(['invites.1.email'], $handle->dependents('invites.1.name'));
        // A check that reads `lines` hears a change inside a row.
        self::assertSame(['total'], $handle->dependents('lines.0.qty'));
        self::assertSame([], $handle->dependents('nothing.here'));
    }

    public function testTheFieldsOfARequiredGroupDoNotListEachOther(): void
    {
        $group = ['type' => 'object', 'properties' => ['street' => ['type' => 'string'], 'city' => ['type' => 'string']]];
        $form = static fn(array $extra): array => array_merge([
            'hash' => 'r1', 'type' => 'object',
            'properties' => ['note' => ['type' => 'string'], 'billing' => $group, 'maybe' => ['oneOf' => [$group, ['const' => null]]]],
            'required' => ['billing'],
        ], $extra);
        $s = Schemas::create(self::instance([
            'required' => $form([]),
            'nullable' => $form(['required' => ['billing', 'maybe']]),
            'changed' => $form(['mutations' => [['key' => 'drop', 'conditions' => [['input' => 'note', 'operator' => 'exists']], 'operations' => [['op' => 'remove', 'path' => ['required']]]]]]),
        ]));
        self::assertSame([], $s->get('required')->dependents('billing.street'));
        self::assertSame(['maybe.city'], $s->get('required')->dependents('maybe.street'));
        self::assertSame(['maybe.city'], $s->get('nullable')->dependents('maybe.street'));
        self::assertSame(['billing.city'], $s->get('changed')->dependents('billing.street'));
    }
}
