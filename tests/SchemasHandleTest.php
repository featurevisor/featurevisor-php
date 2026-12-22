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
        // The check on the emergency contacts reads `contact`, so it waits while that one is required and missing.
        self::assertSame(['contact', 'notifications.phone', 'emergencyContacts'], $handle->dependents('notifications.sms'));
        self::assertSame(['contact', 'emergencyContacts'], $handle->dependents('notifications'));
        self::assertSame(['summary'], $handle->dependents('invites'));
        // The unique email check names every row, so it stays for a row and goes for the list's own field.
        self::assertSame(['invites[].email', 'summary'], $handle->dependents('invites.0'));
        // A name makes its row's email required, which the checks that read every email wait for.
        self::assertSame(['invites.1.email', 'invites[].email', 'summary'], $handle->dependents('invites.1.name'));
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

    private static function handleOf(array $schemas, string $key): \Featurevisor\Schemas\SchemaHandle
    {
        return Schemas::create(self::instance($schemas))->get($key);
    }

    public function testAKeyOfAnOpenObjectHasThatKeysDependentsAndAListedKeyItsOwn(): void
    {
        $text = static fn(int $min): array => [
            'type' => 'object',
            'properties' => ['text' => ['type' => 'string'], 'note' => ['type' => 'string']],
            'required' => [],
            'mutations' => [[
                'key' => 'noted',
                'conditions' => [['input' => 'text', 'operator' => 'exists']],
                'operations' => [['op' => 'set', 'path' => ['properties', 'note', 'minLength'], 'value' => $min]],
            ]],
        ];
        $handle = self::handleOf(['page' => ['hash' => 'p1', 'type' => 'object', 'properties' => [
            'titles' => ['type' => 'object', 'properties' => ['en' => ['type' => 'string']], 'additionalProperties' => $text(2)],
            'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => $text(3)]],
        ], 'required' => ['titles']]], 'page');

        self::assertSame(['titles.*.note'], $handle->dependents('titles.*.text'));
        self::assertSame(['titles.nl.note'], $handle->dependents('titles.nl.text'));
        self::assertSame(['titles["nl.be"].note'], $handle->dependents('titles["nl.be"].text'));
        self::assertSame(['rows.1.nl.note'], $handle->dependents('rows.1.nl.text'));
        self::assertSame(['nl.note'], $handle->field('titles')->dependents('nl.text'));
        // `en` is a field of its own, which none of the others' rules are about.
        self::assertSame([], $handle->dependents('titles.en.text'));
    }

    public function testAFieldOfAnOptionalOpenObjectDecidesWhetherAKeyItRequiresIsAskedFor(): void
    {
        $handle = self::handleOf(['page' => ['hash' => 'p2', 'type' => 'object', 'properties' => [
            'titles' => ['type' => 'object', 'properties' => ['en' => ['type' => 'string']], 'additionalProperties' => ['type' => 'string'], 'required' => ['nl']],
        ]]], 'page');

        self::assertSame([], $handle->validate(new \stdClass())->issues);
        self::assertCount(1, $handle->validate(['titles' => ['en' => 'Home']])->issues);
        self::assertSame(['titles.nl'], $handle->dependents('titles.en'));
        self::assertSame(['titles.en', 'titles.nl'], $handle->dependents('titles.de'));
    }

    public function testProgressCountsInsideTheValuesOfAnOpenObjectInNameOrderAfterItsListedFields(): void
    {
        $label = ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']];
        $handle = self::handleOf(['titles' => ['hash' => 't1', 'type' => 'object', 'properties' => ['en' => $label],
            'additionalProperties' => $label, 'required' => ['en', 'fr']]], 'titles');

        $progress = $handle->withInput(['nl' => ['text' => 'Thuis'], 'de' => new \stdClass(), 'en' => new \stdClass(), 'nl.be' => new \stdClass()])->progress();
        self::assertSame(['fr', 'en.text', 'de.text', 'nl.text', '["nl.be"].text'], $progress->required);
        self::assertSame(['fr', 'en.text', 'de.text', '["nl.be"].text'], $progress->missing);
    }

    public function testProgressCountsInsideASchemaThatHoldsItselfAtEveryDepthTheValueReaches(): void
    {
        $schemas = [
            'comment' => ['hash' => 'c1', 'type' => 'object', 'properties' => [
                'text' => ['type' => 'string'], 'replies' => ['type' => 'array', 'items' => ['schema' => 'comment']],
            ], 'required' => ['text']],
            'chain' => ['hash' => 'c2', 'type' => 'object', 'properties' => [
                'name' => ['type' => 'string'], 'next' => ['schema' => 'chain'],
            ], 'required' => ['name', 'next']],
        ];

        $progress = self::handleOf($schemas, 'comment')
            ->withInput(['text' => 'Hello', 'replies' => [['replies' => [['text' => 'Hi', 'replies' => [new \stdClass()]]]]]])
            ->progress();
        self::assertSame(['replies.0.text', 'replies.0.replies.0.replies.0.text'], $progress->missing);
        // One that always requires itself has no end, so what nothing was entered for is not followed.
        self::assertSame(['name'], self::handleOf($schemas, 'chain')->withInput(['next' => ['name' => 'b']])->progress()->missing);
    }

    private static function named(): Schemas
    {
        $text = ['type' => 'string'];
        $whole = static fn(string $name): array => ['type' => 'object', 'properties' => ['by' => $text], 'issues' => [
            ['key' => 'entry', 'conditions' => [['input' => 'by', 'operator' => 'equals', 'value' => 'entry']], 'message' => $name.', entry'],
        ]];
        return Schemas::create(self::instance(['form' => ['hash' => 'n1', 'type' => 'object', 'properties' => [
            'grid' => ['type' => 'array', 'annotations' => ['title' => 'Grid'], 'items' => ['type' => 'array', 'items' => $text]],
            'tags' => ['type' => 'array', 'items' => $text],
            'rows' => ['type' => 'array', 'annotations' => ['title' => 'Rows'], 'items' => $whole('{title}')],
            'labels' => ['type' => 'object', 'additionalProperties' => $whole('{key}')],
        ], 'mutations' => [['key' => 'titled', 'conditions' => '*', 'operations' => [['op' => 'set', 'path' => ['properties', 'tags', 'annotations'], 'value' => ['title' => 'Tags']]]]]]]));
    }

    private static function refused(string $path, string $message): Refinement
    {
        return new Refinement(key: $path, path: $path, check: static fn(): bool => false, message: $message);
    }

    /** @return array<int, string> */
    private static function messagesOf(\Featurevisor\Schemas\SchemaResult $result): array
    {
        return array_map(static fn($issue): string => $issue->message, $result->issues);
    }

    public function testACheckWordsAnItemByItsListsTitleHoweverDeepListsNestAndWhateverSetIt(): void
    {
        $handle = self::named()->get('form', refine: [self::refused('grid[][]', '{title} is refused'), self::refused('tags[]', '{title} is refused')]);
        $value = ['grid' => [['a']], 'tags' => ['a']];

        self::assertSame(['Grid is refused', 'Tags is refused'], self::messagesOf($handle->validate($value)));
        $view = $handle->withInput($value);
        self::assertSame(['Grid is refused'], self::messagesOf($view->field('grid.0.0')->validate('a')));
        self::assertSame(['Tags is refused'], self::messagesOf($view->field('tags.0')->validate('a')));
    }

    public function testRulesEntriesAndChecksNameAListsItemAndAnOpenObjectsValueAlike(): void
    {
        $handle = self::named()->get('form',
            refine: [self::refused('rows[]', '{title}, check'), self::refused('labels.*', '{key}, check')],
            messages: ['rows[]' => ['type' => '{title}, rule'], 'labels.*' => ['type' => '{key}, rule']],
        );

        // An issue at a place holds back the checks of it, so each place has one.
        $result = $handle->validate([
            'rows' => [1, ['by' => 'entry'], new \stdClass()],
            'labels' => ['nl' => 1, 'a.b' => ['by' => 'entry'], 'de' => new \stdClass()],
        ]);

        self::assertSame(['Rows, rule', 'Rows, entry', 'nl, rule', 'a.b, entry', 'Rows, check', 'de, check'], self::messagesOf($result));
    }

    public function testAFieldValidatedAloneInsideAnEmptyOrAbsentOptionalObjectIsNotRequired(): void
    {
        $handle = self::handleOf(['form' => ['hash' => 'e1', 'type' => 'object', 'properties' => [
            'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string', 'blank' => 'absent']], 'required' => ['city']],
        ]]], 'form');

        foreach ([new \stdClass(), ['address' => new \stdClass()], ['address' => []]] as $input) {
            // Where blank is absent, a null is a field that is not there.
            self::assertSame([], self::messagesOf($handle->withInput($input)->field('address.city')->validate(null)));
        }
    }

    public function testProgressDoesNotMissARequiredOpenKeyThatHoldsAnEmptyObject(): void
    {
        $handle = self::handleOf(['titles' => ['hash' => 'o1', 'type' => 'object',
            'additionalProperties' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']],
            'required' => ['nl'],
        ]], 'titles');

        $progress = $handle->withInput(['nl' => []])->progress();

        self::assertSame(['nl', 'nl.text'], $progress->required);
        self::assertSame(['nl.text'], $progress->missing);
    }

    public function testVariantsCanBeToldApartBySchemasThatHoldTheirConstants(): void
    {
        $branch = static fn(array $method, string $field): array => ['type' => 'object', 'properties' => ['method' => $method, $field => ['type' => 'string']], 'required' => ['method', $field]];
        $schemas = [
            'order' => ['hash' => 'o1', 'type' => 'object', 'properties' => ['pay' => ['oneOf' => [
                $branch(['schema' => 'card', 'messages' => ['enum' => 'Pay by card or bank.']], 'token'),
                $branch(['schema' => 'bank'], 'iban'),
            ]]]],
            'card' => ['hash' => 'k1', 'type' => 'string', 'const' => 'card'],
            'bank' => ['hash' => 'k2', 'type' => 'string', 'const' => 'bank', 'messages' => ['required' => 'Choose.']],
        ];
        $f = self::instance($schemas);
        $handle = Schemas::create($f)->get('order');
        $said = static fn(array $pay): array => self::messagesOf($handle->validate(['pay' => $pay]));

        self::assertSame([], $said(['method' => 'card', 'token' => 't']));
        self::assertSame([], $said(['method' => 'bank', 'iban' => 'i']));
        self::assertSame(['Value at "pay.iban" is required.'], $said(['method' => 'bank']));
        self::assertSame(['Pay by card or bank.'], $said(['method' => 'cash']));
        self::assertSame(['card', 'bank'], array_map(static fn($option) => $option->value, $handle->field('pay.method')->options()));

        // A datafile with the referenced schema alone keeps the oneOf, and what that schema says is still followed.
        $f->setDatafile(json_encode(['schemaVersion' => '4', 'revision' => '2', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => ['card' => ['hash' => 'k3', 'type' => 'string', 'const' => 'card', 'minLength' => 5]]], JSON_THROW_ON_ERROR));
        self::assertSame(5, $handle->field('pay.method')->constraints()->minLength);
    }

    public function testAGroupNobodyFilledInAsksForNoOtherAndOneThatIsAskedForDoes(): void
    {
        $group = static fn(string $field): array => ['type' => 'object', 'properties' => [$field => ['type' => 'string']], 'required' => [$field]];
        $handle = self::handleOf(['form' => ['hash' => 'd1', 'type' => 'object', 'properties' => [
            'code' => ['type' => 'string', 'blank' => 'absent'], 'billing' => $group('name'), 'shipping' => $group('street'), 'contact' => $group('phone'),
        ], 'dependentRequired' => ['code' => ['shipping'], 'billing' => ['shipping'], 'shipping' => ['contact']]]], 'form');

        foreach ([new \stdClass(), []] as $empty) {
            $untouched = ['billing' => $empty, 'shipping' => $empty, 'contact' => $empty];
            foreach ([$untouched, $untouched + ['code' => ' ']] as $value) {
                $result = $handle->validate($value);
                self::assertSame([], $result->issues);
                self::assertSame('{}', json_encode($result->value));
            }
            $said = array_map(static fn($issue): string => $issue->code.' '.implode('.', $issue->path), $handle->validate(['billing' => ['name' => 'Ada']] + $untouched)->issues);
            self::assertSame(['required shipping.street', 'required contact.phone'], $said);
        }
    }

    public function testAKeyAddedToAnOpenObjectIsStillThereWhenTheFormOpensAgain(): void
    {
        $page = ['type' => 'object', 'properties' => ['title' => ['type' => 'string', 'blank' => 'absent']]];
        $handle = self::handleOf(['form' => ['hash' => 'p1', 'type' => 'object', 'properties' => [
            'cover' => $page, 'pages' => ['type' => 'object', 'additionalProperties' => $page],
        ]]], 'form');
        $pages = ['en' => ['title' => 'Hello'], 'nl' => ['title' => '']];

        self::assertSame(['pages' => $pages], $handle->startingValues(['cover' => ['title' => ''], 'pages' => $pages]));
        foreach ([new \stdClass(), []] as $empty) {
            self::assertSame('{"pages":{"nl":{}}}', json_encode($handle->startingValues(['pages' => ['nl' => $empty]])));
        }
    }

    /** Associative JSON decoding gives an empty object as `[]`, which answers as an empty object does wherever one is wanted. */
    public function testAnEmptyArrayAnswersAsAnEmptyObjectDoesAndAListStaysAList(): void
    {
        $group = ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']];
        $branch = static fn(string $method): array => ['type' => 'object', 'properties' => ['method' => ['type' => 'string', 'const' => $method]], 'required' => ['method']];
        $variant = ['oneOf' => [$branch('a'), $branch('b')]];
        $handle = self::handleOf(['form' => ['hash' => 'a1', 'type' => 'object', 'properties' => [
            'plain' => $group, 'variant' => $variant, 'nullable' => ['oneOf' => [$group, ['const' => null]]], 'either' => ['oneOf' => [$group, ['type' => 'null']]],
            'need' => $group, 'choose' => $variant, 'rows' => ['type' => 'array', 'items' => $group], 'open' => ['type' => 'object', 'additionalProperties' => $variant],
            'code' => ['type' => 'string'], 'other' => $group, 'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], 'required' => ['need', 'choose'], 'dependentRequired' => ['plain' => ['other']]]], 'form');
        $answers = static function ($value, string $path, $at) use ($handle): string {
            $view = $handle->withInput($value);
            $field = $view->field($path);
            $result = $handle->validate($value);
            return (string) json_encode([
                $result->issues, $result->isValid() ? $result->value : null, $view->progress(), $view->payload(), $handle->startingValues($value),
                $field->validate($at)->issues, $field->payload(), $field->progress(), $field->excluded(), $handle->field($path)->startingValues($at),
            ]);
        };
        $filled = ['need' => ['x' => '1'], 'choose' => ['method' => 'a']];
        // The value that holds an empty object, and the path of the field that holds it.
        $places = [
            ['plain', static fn($empty) => ['plain' => $empty]],
            ['variant', static fn($empty) => ['variant' => $empty]],
            ['nullable', static fn($empty) => ['nullable' => $empty]],
            ['either', static fn($empty) => ['either' => $empty]],
            ['need', static fn($empty) => ['need' => $empty]],
            ['choose', static fn($empty) => ['choose' => $empty]],
            ['rows.0', static fn($empty) => ['rows' => [$empty]]],
            ['open.k', static fn($empty) => ['open' => ['k' => $empty]]],
        ];
        foreach ($places as [$path, $holding]) {
            foreach ([[], $filled] as $others) {
                self::assertSame(
                    $answers($holding(new \stdClass()) + $others, $path, new \stdClass()),
                    $answers($holding([]) + $others, $path, []),
                    $path,
                );
            }
        }
        self::assertSame($answers(new \stdClass(), 'plain', new \stdClass()), $answers([], 'plain', []));

        $result = $handle->validate(['tags' => []] + $filled);
        self::assertSame([], $result->issues);
        self::assertSame([], $result->value['tags']);
        self::assertSame([], $handle->withInput(['tags' => []] + $filled)->payload()['tags']);
        self::assertSame([], $handle->startingValues(['tags' => []])['tags']);
    }
}
