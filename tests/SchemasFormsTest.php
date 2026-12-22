<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** What the schemas package does for forms: reading input, starting values, form data and the order of issues. */
final class SchemasFormsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function schemaMap(): array
    {
        return [
            'form' => [
                'hash' => 'form-1',
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'trim' => true, 'minLength' => 2, 'blank' => 'absent', 'annotations' => ['title' => 'Name']],
                    'nickname' => ['type' => 'string', 'excluded' => true],
                    'kind' => ['type' => 'string', 'enum' => ['personal', 'business'], 'annotations' => ['default' => 'personal']],
                    'birthday' => ['type' => 'string', 'format' => 'date', 'annotations' => ['title' => 'Birthday']],
                    'amount' => ['type' => 'integer', 'exclusiveMinimum' => 0, 'multipleOf' => 5, 'annotations' => ['title' => 'Amount']],
                    'newsletter' => ['type' => 'boolean'],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['label' => ['type' => 'string']]]],
                    'address' => ['schema' => 'address'],
                ],
                'required' => ['name'],
                'annotations' => ['order' => ['name', 'kind', 'birthday', 'amount']],
                'mutations' => [[
                    'key' => 'business',
                    'conditions' => [['input' => 'kind', 'operator' => 'equals', 'value' => 'business']],
                    'operations' => [['op' => 'appendUnique', 'path' => ['required'], 'value' => 'amount']],
                ]],
            ],
            'address' => [
                'hash' => 'address-1',
                'type' => 'object',
                'properties' => ['city' => ['type' => 'string', 'annotations' => ['default' => 'Delft']], 'street' => ['type' => 'string']],
                'required' => ['city'],
            ],
        ];
    }

    private static function schemas(): Schemas
    {
        $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(),
            'variables' => new \stdClass(), 'schemas' => self::schemaMap()];
        return Schemas::create(Featurevisor::createFeaturevisor([
            'datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'logLevel' => 'fatal',
        ]));
    }

    public function testOrderIssuesFollowsTheFormsOrderAndKeepsArrivalOrderAtOnePlace(): void
    {
        $schemas = self::schemas();
        $handle = $schemas->get('form');
        $result = $handle->validate(['name' => 'A', 'birthday' => '2026-02-30', 'amount' => 3, 'tags' => [1], 'rows' => [['label' => 1]], 'unknown' => 1]);
        $ordered = Schemas::orderIssues($result->issues, $handle);
        self::assertSame(
            ['name:minLength', 'birthday:format', 'amount:multipleOf', 'rows.0.label:type', 'tags.0:type', 'unknown:additionalProperties'],
            array_map(static fn($issue): string => $issue->field().':'.$issue->code, $ordered)
        );
        self::assertSame([], Schemas::orderIssues([], $handle));
    }

    public function testOrderIssuesPlacesIssuesAServerSentBesideOnesOfItsOwn(): void
    {
        $schemas = self::schemas();
        $handle = $schemas->get('form');
        $result = $handle->validate(['name' => 'A', 'amount' => 3]);
        $received = json_decode((string) json_encode($result->issues), true);
        $taken = ['path' => ['name'], 'code' => 'taken', 'message' => 'That name is in use', 'params' => []];
        $ordered = Schemas::orderIssues([$taken, ...$received], $handle);
        self::assertSame(['taken', 'minLength', 'multipleOf'], array_map(static fn(array $issue): string => $issue['code'], $ordered));
        // An issue as an object works as well, and the list given is not changed.
        self::assertSame(['name', 'amount'], array_map(static fn($issue): string => $issue->field(), Schemas::orderIssues(array_reverse($result->issues), $handle)));
    }

    public function testFromFormDataTakesTheRawBodyAndPairsAndKeepsNamesAsPosted(): void
    {
        $handle = self::schemas()->get('form');
        $body = 'name=+Ada+&amount=15&newsletter=on&tags=a&tags=b&rows[1][label]=x&rows.0.label=y&address.city=Delft&address.street=A%26B&unknown=1';
        $expected = [
            'name' => ' Ada ', 'amount' => 15, 'newsletter' => true, 'tags' => ['a', 'b'],
            'rows' => [['label' => 'y'], ['label' => 'x']], 'address' => ['city' => 'Delft', 'street' => 'A&B'],
        ];
        self::assertSame($expected, $handle->fromFormData($body));
        $pairs = [['name', ' Ada '], ['amount', '15'], ['newsletter', 'on'], ['tags', 'a'], ['tags', 'b'], ['rows[1][label]', 'x'],
            ['rows.0.label', 'y'], ['address.city', 'Delft'], ['address.street', 'A&B'], ['unknown', '1']];
        self::assertSame($expected, $handle->fromFormData($pairs));
        // Nothing sent is an unchecked box, and nothing else.
        self::assertSame(['newsletter' => false], $handle->fromFormData(''));
    }

    public function testFromFormDataReadsTheArrayAFrameworkHandsOver(): void
    {
        $handle = self::schemas()->get('form');
        // What PHP's $_POST holds is names with values, which is a shape of its own, and no pairs.
        self::assertSame($handle->fromFormData([['name', 'Ada']]), $handle->fromFormData(['name' => 'Ada']));
    }

    public function testFromFormDataRefusesWhatIsNeitherABodyNorPairsNorNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::schemas()->get('form')->fromFormData(['Ada', 'Grace']);
    }

    public function testStartingValuesTakeNoRecordAndANullRecordAsTheDefaults(): void
    {
        $handle = self::schemas()->get('form');
        // The address is not saved and the form does not require it, so its city's default never starts it.
        $defaults = ['kind' => 'personal'];
        self::assertSame($defaults, $handle->startingValues());
        self::assertSame($defaults, $handle->startingValues(null));
        // An empty array is an empty record, as an empty form is, and the defaults fill what it lacks.
        self::assertSame($defaults, $handle->startingValues([]));
        // A key the schema does not allow is left out, and a field saved as null starts empty.
        // The address is an optional group, so one saved with nothing in it, as `[]` or an object, is not started.
        self::assertSame(['name' => 'Ada'], $handle->startingValues(['id' => 7, 'name' => 'Ada', 'kind' => null, 'address' => []]));
        self::assertSame(['name' => 'Ada'], $handle->startingValues(['name' => 'Ada', 'kind' => null, 'address' => new \stdClass()]));
        self::assertEquals(new \stdClass(), self::schemas()->get('missing')->startingValues(['a' => 1]));
        self::assertSame('{}', json_encode(self::schemas()->get('missing')->startingValues()));
    }

    public function testValidateGivesBackTheValueAsGivenAndWhatItReadsOtherwise(): void
    {
        $handle = self::schemas()->get('form');
        $request = new class {
            public string $name = 'Ada';
            public string $kind = 'business';
            public int $amount = 5;
        };
        $result = $handle->validate($request);
        self::assertTrue($result->isValid());
        self::assertSame($request, $result->value);
        $given = ['name' => ' Ada ', 'nickname' => 'x', 'tags' => []];
        $read = $handle->validate($given);
        self::assertSame(['name' => 'Ada', 'tags' => []], $read->value);
        // The value given is not changed.
        self::assertSame(['name' => ' Ada ', 'nickname' => 'x', 'tags' => []], $given);
        self::assertSame(['name' => 'Ada', 'tags' => []], $handle->parse($given));
    }

    public function testAViewSaysWhatItSendsWhatIsLeftAndWhatDoesNotApply(): void
    {
        $handle = self::schemas()->get('form');
        $view = $handle->withInput(['name' => ' ', 'nickname' => 'x', 'kind' => 'business']);
        self::assertSame(['kind' => 'business'], $view->payload());
        self::assertSame(['name', 'amount'], $view->progress()->required);
        self::assertSame(['name', 'amount'], $view->progress()->missing);
        self::assertSame(['name'], $handle->withInput([])->progress()->required);
        self::assertTrue($view->field('nickname')->excluded());
        self::assertNull($view->field('nickname')->payload());
        self::assertFalse($view->field('name')->excluded());
        self::assertNull($handle->payload());
        self::assertSame('date', $handle->field('birthday')->renderAs());
        self::assertSame(['amount'], $handle->dependents('kind'));
        self::assertSame($handle->hash(), 'form-1');
        self::assertNull(self::schemas()->get('missing')->hash());
        self::assertSame('form-1', $handle->version());
    }

    public function testTheDefaultMessagesUseTheFieldsTitle(): void
    {
        $result = self::schemas()->get('form')->validate(['name' => 'A', 'amount' => 3, 'birthday' => 'x']);
        $messages = array_map(static fn($issue): string => $issue->message, $result->issues);
        sort($messages);
        self::assertSame(['Amount must be a multiple of 5.', 'Birthday must be a date such as 2026-01-31.', 'Name must be at least 2 characters long.'], $messages);
    }

    public function testNoSchemaOrValueRunsAWalkWithoutEnd(): void
    {
        // A schema that comes back to itself, a variant of itself, and a nullable one that references itself.
        $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => [
            'tree' => ['hash' => 't', 'type' => 'object', 'properties' => ['kids' => ['type' => 'array', 'items' => ['schema' => 'tree']], 'label' => ['type' => 'string', 'trim' => true]]],
            'loop' => ['hash' => 'l', 'oneOf' => [
                ['type' => 'object', 'properties' => ['k' => ['const' => 'x']], 'oneOf' => [['schema' => 'loop']]],
                ['type' => 'object', 'properties' => ['k' => ['const' => 'y']]],
            ]],
            'nullable' => ['hash' => 'n', 'oneOf' => [['schema' => 'nullable'], ['const' => null]]],
        ]];
        $schemas = Schemas::create(Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile), 'logLevel' => 'fatal']));
        $tree = new \stdClass();
        for ($depth = 0; $depth < 300; $depth++) {
            $node = new \stdClass();
            $node->kids = [$tree];
            $node->label = ' x ';
            $tree = $node;
        }
        $result = $schemas->validate('tree', $tree);
        // Past the references a walk follows, the value fails closed.
        self::assertSame(['refineError'], array_values(array_unique(array_map(static fn($issue): string => $issue->code, $result->issues))));
        self::assertIsArray($schemas->get('tree')->startingValues($tree));
        foreach (['loop' => ['k' => 'x'], 'nullable' => 5] as $key => $value) {
            $handle = $schemas->get($key);
            $handle->validate($value);
            $view = $handle->withInput($value);
            foreach ([$view, $view->field('k')] as $each) {
                $each->constraints();
                $each->options();
                $each->fieldConstraints();
                $each->renderAs();
                $each->reads();
                $each->progress();
                $each->payload();
                $each->dependents('k');
                $each->startingValues();
                $each->fromFormData('k=x');
            }
        }
        // Two values deeper than a schema reads are the same to uniqueItems, whatever their depth.
        $deep = [];
        for ($depth = 0; $depth < 20000; $depth++) $deep = [$deep];
        $list = Schemas::create(Featurevisor::createFeaturevisor(['datafile' => json_encode(['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(),
            'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => ['list' => ['hash' => 'x', 'type' => 'array', 'uniqueItems' => true]]]), 'logLevel' => 'fatal']));
        self::assertSame('uniqueItems', $list->validate('list', [$deep, $deep])->issues[0]->code ?? null);
    }

    public function testManyValuesUnderOneNameStayLinear(): void
    {
        $handle = self::schemas()->get('form');
        $started = microtime(true);
        $value = $handle->fromFormData(str_repeat('tags[]=x&', 50000));
        self::assertCount(50000, $value['tags']);
        // It took 8 seconds when each item added copied the list, so a generous bound still tells them apart.
        self::assertLessThan(3.0, microtime(true) - $started);
        // A name takes at most 256 steps.
        self::assertSame(['newsletter' => false], $handle->fromFormData(str_repeat('address.', 300).'city=x'));
    }

    public function testTextAKeyOrAValueCannotHoldNeverThrows(): void
    {
        $handle = self::schemas()->get('form');
        // A key that starts with NUL is one the schema does not have.
        $result = $handle->validate(["\0a" => 'x', 'name' => 'Ada']);
        self::assertSame(['additionalProperties'], array_map(static fn($issue): string => $issue->code, $result->issues));
        self::assertSame(['name' => 'Ada', 'newsletter' => false], $handle->fromFormData("%00a=x&name=Ada"));
        self::assertSame(['name' => 'Ada', 'newsletter' => false], $handle->fromFormData([["\0a", 'x'], ['name', 'Ada']]));
        // Text that is no UTF-8 counts each byte as one character, and is no repeat of another.
        $codes = static fn($result): array => array_map(static fn($issue): string => $issue->code, $result->issues);
        self::assertSame(['minLength'], $codes($handle->validate(['name' => "\xff"])));
        self::assertSame([], $codes($handle->validate(['name' => "\xff\xfe", 'tags' => ["\xff", "\xfe"]])));
    }

    public function testWhatARequestNamesIsBounded(): void
    {
        $schemas = self::schemas();
        for ($index = 0; $index < 3000; $index++) {
            $schemas->get('missing'.$index)->validate(['a' => 1]);
            $schemas->get('form')->field('rows.'.$index.'.label')->constraints();
        }
        self::assertTrue($schemas->isValid('form', ['name' => 'Ada']));
        $memory = memory_get_usage();
        for ($index = 3000; $index < 20000; $index++) $schemas->get('missing'.$index)->validate(['a' => 1]);
        self::assertLessThan(1000000, memory_get_usage() - $memory);
    }

    public function testChoicesWrittenAsConstantsAndNullableListsReadByTheirKind(): void
    {
        $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => [
            'form' => ['hash' => 'f1', 'type' => 'object', 'properties' => [
                'level' => ['oneOf' => [['const' => 1], ['const' => 2]]],
                'size' => ['oneOf' => [['enum' => [1, 2]], ['const' => null]]],
                'extras' => ['oneOf' => [['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]], ['const' => null]]],
                'loop' => ['schema' => 'loop'],
            ]],
            'loop' => ['hash' => 'l1', 'oneOf' => [['schema' => 'loop'], ['const' => null]]],
        ]];
        $schemas = Schemas::create(Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile), 'logLevel' => 'fatal']));
        self::assertEquals(
            ['level' => 2, 'size' => 1, 'extras' => ['a', 'b'], 'loop' => '1'],
            $schemas->get('form')->fromFormData('level=2&size=1&extras=a&extras=b&loop=1')
        );
    }

    public function testWordBoundariesReadASCIIAsJavaScriptDoes(): void
    {
        foreach ([['^\\bé', 'éa', false], ['a\\b', 'aé', true], ['a\\Bé', 'aé', false], ['\\bfoo\\b', 'a foo b', true]] as [$pattern, $text, $matches]) {
            $regex = \Featurevisor\Schemas\Internal\Patterns::compile($pattern);
            self::assertNotNull($regex);
            self::assertSame($matches, \Featurevisor\Schemas\Internal\Patterns::matches($regex, $text), $pattern.' '.$text);
        }
    }
}
