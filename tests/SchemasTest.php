<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\CheckInfo;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\SchemaResult;
use Featurevisor\Schemas\Internal\Engine;
use Featurevisor\Schemas\OptionSource;
use Featurevisor\Schemas\Refinement;
use Featurevisor\Schemas\SchemaHandle;
use Featurevisor\Schemas\Schemas;
use Featurevisor\Schemas\SchemaException;
use PHPUnit\Framework\TestCase;

final class SchemasTest extends TestCase
{
    private const SCHEMAS = <<<'JSON'
    {
      "signUp": {"hash": "s1", "type": "object",
        "properties": {
          "username": {"type": "string", "minLength": 3, "annotations": {"title": "Username"}},
          "password": {"type": "string", "minLength": 8},
          "confirm": {"type": "string"},
          "city": {"type": "string"},
          "country": {"type": "string", "enum": ["nl", "de"]},
          "code": {"type": "string", "pattern": "^[A-Z]{2}$"},
          "tags": {"type": "array", "items": {"type": "string"}}
        },
        "required": ["username", "password"]},
      "spaced": {"hash": "p1", "type": "string", "pattern": "^a\\sb$"},
      "braces": {"hash": "b1", "type": "string", "pattern": "^a{$"},
      "dots": {"hash": "d1", "type": "string", "pattern": "^a.b$"},
      "hexless": {"hash": "h1", "type": "string", "pattern": "^\\h$"},
      "slashed": {"hash": "l1", "type": "string", "pattern": "^a/b$"},
      "broken": {"hash": "x1", "type": "string", "pattern": "(?<=a+)b"}
    }
    JSON;

    private const VALID = ['username' => 'ada', 'password' => 'long enough', 'confirm' => 'long enough'];

    /** @var array<int, string> */
    private array $diagnostics = [];
    /** @var array<int, array<string, mixed>> */
    private array $details = [];

    private static function datafile(string $revision, string $schemas): string
    {
        return '{"schemaVersion":"4","revision":"'.$revision.'","segments":{},"features":{},"variables":{},"schemas":'.$schemas.'}';
    }

    /** @param string|array<string, mixed> $datafile */
    private function instance($datafile = null): Featurevisor
    {
        return Featurevisor::createFeaturevisor([
            'datafile' => $datafile ?? self::datafile('1', self::SCHEMAS),
            'logLevel' => 'warn',
            'onDiagnostic' => function (array $diagnostic): void { $this->diagnostics[] = $diagnostic['code']; },
        ]);
    }

    public function testGivesTheContextAModuleAddsToMutationsIssueEntriesAndViewsAsItGivesItToFlags(): void
    {
        $seen = [];
        $dutch = [['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => [
                'schemaVersion' => '4', 'revision' => '1', 'features' => [], 'variables' => [],
                'segments' => ['dutch' => ['conditions' => $dutch]],
                'schemas' => ['signUp' => [
                    'hash' => 's1', 'type' => 'object',
                    'properties' => ['taxId' => ['type' => 'string'], 'name' => ['type' => 'string']], 'required' => [],
                    'mutations' => [['key' => 'dutch', 'conditions' => $dutch,
                        'operations' => [['op' => 'appendUnique', 'path' => ['required'], 'value' => 'taxId']]]],
                    'issues' => [['key' => 'noAda', 'conditions' => ['dutch', ['input' => 'name', 'operator' => 'equals', 'value' => 'Ada']],
                        'path' => 'name', 'message' => 'Pick another name']],
                ]],
            ],
            'logLevel' => 'fatal',
            'modules' => [['name' => 'geo', 'beforeEvaluation' => static function (array $options) use (&$seen): array {
                $seen[] = [$options['type'] ?? null, $options['key'] ?? null];
                $options['context'] = array_merge($options['context'], ['country' => 'nl']);
                return $options;
            }]],
        ]);
        $schemas = Schemas::create($f);
        $codes = static fn($result): array => array_map(
            static fn($issue): array => [$issue->code, implode('.', $issue->path)],
            $result->issues
        );

        // The entry about the name reads no field, so a missing VAT number does not hold it back.
        self::assertSame([['required', 'taxId'], ['refine', 'name']], $codes($schemas->validate('signUp', ['name' => 'Ada'])));
        self::assertSame([['refine', 'name']], $codes($schemas->validate('signUp', ['name' => 'Ada', 'taxId' => 'x'])));
        self::assertTrue($schemas->get('signUp')->withInput([])->field('taxId')->constraints()->required);
        // One evaluation per validation and per view, each the schema's own.
        self::assertNotEmpty($seen);
        self::assertSame([['schema', 'signUp']], array_values(array_unique($seen, SORT_REGULAR)));
    }

    public function testValidatesArraysObjectsAndJsonSerializableValues(): void
    {
        $schemas = Schemas::create($this->instance());
        self::assertTrue($schemas->validate('signUp', self::VALID)->isValid());
        $request = new class {
            public string $username = 'ad';
            public string $password = 'short';
            private string $secret = 'not read';

            public function secret(): string
            {
                return $this->secret;
            }
        };
        self::assertSame('not read', $request->secret());
        $result = $schemas->validate('signUp', $request);
        self::assertSame(['minLength', 'minLength'], array_map(fn($issue) => $issue->code, $result->issues));
        $serializable = new class implements \JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['username' => 'ada', 'password' => 'long enough'];
            }
        };
        self::assertTrue($schemas->isValid('signUp', $serializable));
        self::assertSame('number', $schemas->validate('signUp', ['username' => 5, 'password' => 'long enough'])->issues[0]->params['received']);
        // A list is an array, and any other PHP array an object.
        self::assertSame('array', $schemas->validate('signUp', ['ada'])->issues[0]->params['received']);
        self::assertSame(['tags'], $schemas->validate('signUp', self::VALID + ['tags' => ['a' => 'b']])->issues[0]->path);
        self::assertTrue($schemas->isValid('signUp', self::VALID + ['tags' => []]));
        // An empty PHP array is an empty object where a schema wants one, so an empty form reports its fields.
        self::assertSame(['required', 'required'], array_map(fn($issue) => $issue->code, $schemas->validate('signUp', [])->issues));
        self::assertSame('array', $schemas->validate('spaced', [])->issues[0]->params['received']);
    }

    public function testParseThrowsWithTheIssuesAndFlattensThem(): void
    {
        $schemas = Schemas::create($this->instance());
        self::assertSame(self::VALID, $schemas->parse('signUp', self::VALID));
        try {
            $schemas->parse('signUp', ['password' => 'x']);
            self::fail('parse should throw');
        } catch (SchemaException $error) {
            self::assertSame('signUp', $error->getSchema());
            self::assertSame('signUp: 2 issues. Username is required.', $error->getMessage());
            self::assertSame(['Value at "password" must be at least 8 characters long (got 1).'], $error->getFlattened()->fieldErrors['password']);
        }
        $flattened = json_encode($schemas->validate('signUp', self::VALID)->flattened());
        self::assertSame('{"formErrors":[],"fieldErrors":{}}', $flattened);
        $issue = json_decode((string) json_encode($schemas->validate('signUp', ['password' => 'long enough'])->issues[0]), true);
        self::assertSame(['message' => 'Username is required.', 'path' => ['username'], 'code' => 'required',
            'params' => ['key' => 'username', 'title' => 'Username'], 'schema' => 'signUp'], $issue);
    }

    public function testWordsIssuesFromTheFormTheApplicationAndTheTranslator(): void
    {
        $f = $this->instance();
        $schemas = Schemas::create($f, messages: [
            'required' => '{title} is needed',
            'minLength' => fn(array $params): string => 'At least '.$params['minLength'],
            // A message is never a function name.
            'pattern' => 'date',
        ]);
        $messages = array_map(fn($issue) => $issue->message, $schemas->validate('signUp', ['password' => 'x'])->issues);
        sort($messages);
        self::assertSame(['At least 8', 'Username is needed'], $messages);
        self::assertSame('date', $schemas->validate('signUp', self::VALID + ['code' => 'x'])->issues[0]->message);
        $form = $schemas->get('signUp', messages: ['password' => ['minLength' => 'Use {minLength} characters or more']]);
        $messages = array_map(fn($issue) => $issue->message, $form->validate(['password' => 'x'])->issues);
        sort($messages);
        self::assertSame(['Use 8 characters or more', 'Username is needed'], $messages);
        $translated = Schemas::create($f, translate: fn($issue) => $issue->code === 'required' ? 'Vereist' : null);
        self::assertSame('Vereist', $translated->validate('signUp', ['password' => 'long enough'])->issues[0]->message);
    }

    public function testRunsRefinementsAfterTheRulesWhereTheyFoundNothing(): void
    {
        $signUp = Schemas::create($this->instance())->get('signUp', refine: [
            new Refinement(key: 'passwordsMatch', path: 'confirm', reads: ['password'], message: 'Passwords must match',
                check: fn($value, CheckInfo $info): bool => $value === $info->read('password')),
            new Refinement(key: 'usernameFree', path: 'username', check: fn($value): bool => $value !== 'taken'),
            new Refinement(key: 'broken', path: 'city', check: function (): bool { throw new \RuntimeException('down'); }),
        ]);
        self::assertTrue($signUp->validate(self::VALID)->isValid());
        $result = $signUp->validate(['username' => 'taken', 'password' => 'long enough', 'confirm' => 'other', 'city' => 'Utrecht']);
        self::assertSame(['refine', 'refine', 'refineError'], array_map(fn($issue) => $issue->code, $result->issues));
        self::assertSame('Passwords must match', $result->issues[0]->message);
        self::assertSame(['refine' => 'usernameFree', 'title' => 'Username'], $result->issues[1]->params);
        self::assertSame('Value at "city" could not be checked.', $result->issues[2]->message);
        // A rule's issue at the field, or in a field a check reads, holds the check back.
        $held = $signUp->validate(['username' => 'ab', 'password' => 'short', 'confirm' => 'other']);
        self::assertSame(['minLength', 'minLength'], array_map(fn($issue) => $issue->code, $held->issues));
    }

    public function testLooksUpValuesAndSuggestsChoicesFromOptionSources(): void
    {
        $cities = ['utrecht' => 'Utrecht', 'rotterdam' => 'Rotterdam', 'amsterdam' => 'Amsterdam'];
        $source = new OptionSource(
            key: 'cities',
            path: 'city',
            search: function (string $query) use ($cities): array {
                $found = [];
                foreach ($cities as $value => $title) {
                    if (stripos($title, $query) === 0) $found[] = ['value' => $value, 'title' => $title];
                }
                return $found;
            },
            lookup: fn($value) => isset($cities[$value]) ? ['title' => $cities[$value]] : null,
        );
        $signUp = Schemas::create($this->instance())->get('signUp', optionSources: [$source]);
        $city = $signUp->field('city');
        self::assertTrue($city->canSearch());
        self::assertFalse($signUp->field('username')->canSearch());
        $suggestions = $city->search('ut');
        self::assertSame(['utrecht'], array_map(fn($option) => $option->value, $suggestions));
        self::assertSame('Utrecht', $suggestions[0]->title);
        self::assertSame('Rotterdam', $city->lookup('rotterdam')->title);
        self::assertNull($city->lookup('amstelveen'));
        // The schema's own choices come first.
        self::assertSame('nl', $signUp->field('country')->lookup('nl')->value);
        $result = $signUp->validate(['username' => 'ada', 'password' => 'long enough', 'city' => 'amstelveen']);
        self::assertSame(['enum'], array_map(fn($issue) => $issue->code, $result->issues));
        self::assertSame(['optionSource' => 'cities'], $result->issues[0]->params);
        self::assertSame('Value at "city" is not one of its choices.', $result->issues[0]->message);
    }

    public function testReadsPatternsAsJavaScriptDoes(): void
    {
        $schemas = Schemas::create($this->instance());
        $code = fn(string $text): array => self::VALID + ['code' => $text];
        // Anchors are the start and end of the value, never of a line.
        self::assertTrue($schemas->isValid('signUp', $code('DE')));
        self::assertFalse($schemas->isValid('signUp', $code("DE\n")));
        self::assertFalse($schemas->isValid('signUp', $code("x\nDE")));
        // A whitespace class takes JavaScript's whitespace, such as a no break space and the BOM.
        self::assertTrue($schemas->isValid('spaced', 'a b'));
        self::assertTrue($schemas->isValid('spaced', "a\u{FEFF}b"));
        // A brace that starts no quantifier does not compile with the u flag, so it fails every value, as in
        // JavaScript, and a slash is a slash.
        self::assertFalse($schemas->isValid('braces', 'a{'));
        self::assertTrue($schemas->isValid('slashed', 'a/b'));
        // A dot refuses a carriage return, as JavaScript's does.
        self::assertTrue($schemas->isValid('dots', "a\u{85}b"));
        self::assertFalse($schemas->isValid('dots', "a\rb"));
        // The u flag reads code points, so a dot takes an emoji whole.
        self::assertTrue($schemas->isValid('dots', "a\u{1F600}b"));
        // An escape without a meaning, such as \h, PCRE's horizontal space, does not compile with the u flag.
        self::assertFalse($schemas->isValid('hexless', 'h'));
        self::assertFalse($schemas->isValid('hexless', ' '));
        // Text that is not UTF-8 matches no pattern.
        self::assertFalse($schemas->isValid('signUp', $code("\xC3")));
        // A pattern PCRE cannot compile, here a lookbehind of varying length, fails every value, and says so once.
        self::assertSame(['pattern'], array_map(fn($issue) => $issue->code, $schemas->validate('broken', 'ab')->issues));
        $schemas->validate('broken', 'b');
        self::assertSame(3, count(array_keys($this->diagnostics, 'schema_pattern_unsupported', true)));
    }

    public function testReportsAMissingSchemaOrFieldAsAnIssueOnce(): void
    {
        $schemas = Schemas::create($this->instance());
        $missing = $schemas->validate('nothing', []);
        self::assertSame(['schemaNotFound'], array_map(fn($issue) => $issue->code, $missing->issues));
        self::assertSame('Schema "nothing" was not found.', $missing->issues[0]->message);
        $schemas->validate('nothing', []);
        self::assertSame(1, count(array_keys($this->diagnostics, 'schema_not_found', true)));
        self::assertSame(['schema' => 'signUp', 'field' => 'address.city'], $schemas->get('signUp')->field('address.city')->validate('x')->issues[0]->params);
        self::assertSame(['braces', 'broken', 'dots', 'hexless', 'signUp', 'slashed', 'spaced'], $schemas->keys());
        self::assertTrue($schemas->has('signUp'));
        self::assertFalse($schemas->has('nothing'));
    }

    public function testReadsTheCurrentDatafileAndTellsWhenASchemaChanges(): void
    {
        $f = $this->instance();
        $schemas = Schemas::create($f);
        $signUp = $schemas->get('signUp');
        self::assertSame($signUp, $schemas->get('signUp'));
        self::assertSame($signUp->field('username'), $signUp->field('username'));
        $changes = 0;
        $stop = $signUp->subscribe(function () use (&$changes): void { $changes++; });
        self::assertSame(3, $signUp->field('username')->constraints()->minLength);
        // A datafile that leaves the schema alone changes nothing.
        $f->setDatafile(self::datafile('2', '{}'));
        self::assertSame(0, $changes);
        $f->setDatafile(self::datafile('3', '{"signUp":{"hash":"s2","type":"object","properties":{"username":{"type":"string","minLength":5}}}}'));
        self::assertSame(1, $changes);
        self::assertSame(5, $signUp->field('username')->constraints()->minLength);
        self::assertSame(['minLength'], array_map(fn($issue) => $issue->code, $signUp->validate(['username' => 'ada'])->issues));
        $stop();
        $f->setDatafile(self::datafile('4', '{"signUp":{"hash":"s3","type":"object"}}'));
        self::assertSame(1, $changes);
    }

    public function testReadsADatafileOfPhpArraysAsItsJsonText(): void
    {
        $datafile = json_decode(self::datafile('1', '{"profile":{"hash":"a1","type":"object","properties":{},'
            .'"mutations":[{"key":"nl","conditions":[{"attribute":"country","operator":"equals","value":"nl"}],'
            .'"operations":[{"op":"set","path":["properties","postcode"],"value":{"type":"string","pattern":"^[0-9]{4}[A-Z]{2}$"}},'
            .'{"op":"append","path":["required"],"value":"postcode"}]}],"required":[]}}'), true);
        $schemas = Schemas::create($this->instance($datafile));
        self::assertTrue($schemas->isValid('profile', []));
        $dutch = $schemas->validate('profile', [], ['country' => 'nl']);
        self::assertSame([['required', ['postcode'], 'nl']], array_map(fn($issue) => [$issue->code, $issue->path, $issue->mutation], $dutch->issues));
        self::assertTrue($schemas->isValid('profile', ['postcode' => '1234AB'], ['country' => 'nl']));
        self::assertSame(['postcode'], array_map(fn (SchemaHandle $field): string => $field->name(), $schemas->get('profile')->withInput([], ['country' => 'nl'])->fields()));
    }

    public function testFollowsASchemaThatReferencesItselfThroughTheValueAndFailsALoopClosed(): void
    {
        $schemas = Schemas::create($this->instance(self::datafile('1', '{'
            .'"list":{"hash":"l1","type":"array","items":{"oneOf":[{"schema":"list"},{"type":"string"}]}},'
            .'"tree":{"hash":"t1","oneOf":[{"schema":"tree"},{"type":"string"}]}}')));
        $codes = fn($result) => array_map(fn($issue) => $issue->code, $result->issues);
        self::assertTrue($schemas->isValid('list', ['a', ['b', ['c']]]));
        self::assertSame(['oneOf'], $codes($schemas->validate('list', [1])));
        // A branch that is the schema itself comes back to it at the same value, which fails closed at once, so the string is taken twice.
        self::assertSame(['oneOf'], $codes($schemas->validate('tree', 'a')));
        self::assertSame(['oneOf'], $codes($schemas->validate('tree', 1)));
        self::assertSame(1, count(array_keys($this->diagnostics, 'schema_reference_depth', true)));
    }

    public function testSharesAFeaturevisorInstanceBetweenInstancesAndClosesCleanly(): void
    {
        $f = $this->instance();
        $first = Schemas::create($f);
        $second = Schemas::create($f);
        self::assertTrue($first->isValid('signUp', self::VALID) && $second->isValid('signUp', self::VALID));
        $first->close();
        self::assertTrue($second->isValid('signUp', self::VALID));
        $third = Schemas::create($f);
        self::assertTrue($third->isValid('signUp', self::VALID));
        $third->close();
        self::assertNotContains('duplicate_module', $this->diagnostics);
    }

    public function testPassesOverAnApplicationOrFormMessageThatIsNeitherTextNorAFunction(): void
    {
        $datafile = self::datafile('1', '{"closed":{"hash":"c1","type":"object","properties":{"name":{"type":"string"}},"additionalProperties":false}}');
        // Types forbid these values, as a caller from an untyped place could still give them.
        /** @var array<string, string|callable> $application */
        $application = ['additionalProperties' => null, 'type' => 5, 'required' => ['not', 'text']];
        $schemas = Schemas::create($this->instance($datafile), $application);
        $result = $schemas->validate('closed', ['name' => 1, 'extra' => true]);
        self::assertSame(['Value at "name" must be a string (got number).', 'Value at "extra" is not allowed.'], array_map(fn($issue) => $issue->message, $result->issues));

        /** @var array<string, array<string, string|callable>> $form */
        $form = json_decode('{"name":{"type":7}}', true);
        $result = $schemas->get('closed', $form)->validate(['name' => 1]);
        self::assertSame(['Value at "name" must be a string (got number).'], array_map(fn($issue) => $issue->message, $result->issues));
    }

    public function testGivesAFieldKeyedByDigitsThatIsNotAnIndexTheHandleAtGives(): void
    {
        $datafile = self::datafile('1', '{"account":{"hash":"a1","type":"object","properties":{"2fa":{"type":"string"},"2024":{"type":"string"},"a.b":{"type":"string"}}}}');
        $handle = Schemas::create($this->instance($datafile))->get('account');
        $fields = [];
        foreach ($handle->fields() as $field) $fields['#'.$field->name()] = $field;
        self::assertSame(['#2024', '#2fa', '#a.b'], array_keys($fields));
        self::assertSame($handle->field('2fa'), $fields['#2fa']);
        self::assertSame('2fa', $fields['#2fa']->path());
        // A key a path would read as an index or as two keys has a handle of its own.
        self::assertNotSame($handle->field('2024'), $fields['#2024']);
        self::assertNotSame($handle->field('a.b'), $fields['#a.b']);
    }

    public function testKeepsAFieldNamedLikeABuiltInMemberWhenFlatteningIssues(): void
    {
        $datafile = self::datafile('1', '{"closed":{"hash":"c1","type":"object","properties":{"name":{"type":"string"}},"additionalProperties":false}}');
        $schemas = Schemas::create($this->instance($datafile));
        $result = $schemas->validate('closed', (object) ['constructor' => 1, '__proto__' => 2, 'toString' => 3]);
        self::assertSame(['constructor', '__proto__', 'toString'], array_keys($result->flattened()->fieldErrors));
    }

    public function testKeepsOneValidatorPerNodeForEveryHandleAndViewOfAnInstance(): void
    {
        $datafile = self::datafile('1', '{"signUp":{"hash":"s1","type":"object","properties":{"kind":{"type":"string"},"taxId":{"type":"string"}},'
            .'"mutations":[{"key":"business","conditions":[{"input":"kind","operator":"equals","value":"business"}],'
            .'"operations":[{"op":"append","path":["required"],"value":"taxId"}]}],"required":[]}}');
        $schemas = Schemas::create($this->instance($datafile));
        $store = $schemas->store();
        $node = $store->node('signUp');
        self::assertNotNull($node);
        self::assertSame($node, $store->node('signUp'));
        self::assertSame($store->compile($node), $store->compile($node));
        self::assertSame($store->resolve('signUp')[1] ?? null, $store->compile($node));

        // A view's nodes are the same objects for the same matches, so its validators are kept.
        $rules = Engine::mutatedRules($node, '0,');
        self::assertSame($rules, Engine::mutatedRules($node, '0,'));
        self::assertNotSame($rules, Engine::mutatedRules($node, ''));
        $business = $schemas->get('signUp')->withInput(['kind' => 'business']);
        for ($round = 0; $round < 2; $round++) {
            self::assertSame(['required'], array_map(fn($issue) => $issue->code, $business->validate(['kind' => 'business'])->issues));
            self::assertTrue($business->field('taxId')->constraints()->required);
        }
    }

    private function codesOf(SchemaResult $result): array
    {
        return array_map(fn($issue) => $issue->code, $result->issues);
    }

    public function testDescribesASchemaUsedTwiceForEachFieldAndStopsOnlyAtALoop(): void
    {
        $schemas = Schemas::create($this->instance(self::datafile('1', '{'
            .'"address":{"hash":"a1","type":"object","properties":{"city":{"type":"string","maxLength":40},"country":{"type":"string","enum":["GB","NL"]}},"required":["city"]},'
            .'"checkout":{"hash":"c1","type":"object","properties":{"billing":{"schema":"address"},"shipping":{"schema":"address"}}},'
            .'"pick":{"hash":"p1","type":"object","properties":{"one":{"oneOf":[{"schema":"address"},{"schema":"address"}]}}},'
            .'"lists":{"hash":"l1","type":"array","items":{"schema":"lists"}},'
            .'"tree":{"hash":"t1","type":"object","properties":{"child":{"schema":"tree"}}}}')));
        $constraints = $schemas->get('checkout')->fieldConstraints();
        self::assertTrue($constraints['billing.city']->required);
        self::assertTrue($constraints['shipping.city']->required);
        self::assertSame(40, $constraints['shipping.city']->maxLength);
        self::assertSame(['shipping.country'], array_values(array_filter(array_keys($schemas->get('checkout')->fieldOptions()), fn($k) => $k === 'shipping.country')));
        self::assertSame(['child'], array_keys($schemas->get('tree')->fieldConstraints()));
        self::assertCount(2, $schemas->get('checkout')->field('shipping')->field('country')->options());
        self::assertSame('list', $schemas->get('lists')->renderAs());
    }

    public function testRequiredHoldsWhateverPropertiesHolds(): void
    {
        $schemas = Schemas::create($this->instance(self::datafile('1', '{'
            .'"bare":{"hash":"b1","type":"object","required":["a"]},'
            .'"open":{"hash":"o1","type":"object","additionalProperties":{"type":"string"},"required":["en"]}}')));
        $result = $schemas->validate('bare', new \stdClass());
        self::assertSame([['required', ['a'], ['key' => 'a']]], array_map(fn($i) => [$i->code, $i->path, $i->params], $result->issues));
        self::assertSame(['required'], $this->codesOf($schemas->validate('open', ['nl' => 'Hallo'])));
        self::assertTrue($schemas->get('open')->field('en')->constraints()->required);
    }

    public function testAnUnknownTypeFailsEveryValue(): void
    {
        $schemas = Schemas::create($this->instance(self::datafile('1', '{"odd":{"hash":"o1","type":"constructor"},"nothing":{"hash":"n1","type":null}}')));
        self::assertSame(['type'], $this->codesOf($schemas->validate('odd', 'x')));
        self::assertSame(['type'], $this->codesOf($schemas->validate('odd', 1)));
        self::assertSame(['type'], $this->codesOf($schemas->validate('nothing', 'x')));
    }

    public function testAMissingFieldIsNotAMissingSchema(): void
    {
        $schemas = Schemas::create($this->instance());
        self::assertSame(['schemaNotFound'], $this->codesOf($schemas->get('signUp')->field('nope')->validate('x')));
        self::assertNotContains('schema_not_found', $this->diagnostics);
        $schemas->get('nothing')->validate('x');
        self::assertContains('schema_not_found', $this->diagnostics);
    }

    public function testKeepsNoHandleForAKeyTheDatafileLacks(): void
    {
        $f = $this->instance();
        $schemas = Schemas::create($f);
        self::assertNotSame($schemas->get('nothing'), $schemas->get('nothing'));
        self::assertSame($schemas->get('signUp'), $schemas->get('signUp'));
    }

    public function testTranslatesLastSoItSeesTheMutation(): void
    {
        $seen = [];
        $datafile = self::datafile('1', '{"s":{"hash":"s1","type":"object","properties":{"a":{"type":"string"}},"required":[],'
            .'"mutations":[{"key":"strict","conditions":[{"attribute":"mode","operator":"equals","value":"x"}],"operations":[{"op":"append","path":["required"],"value":"a"}]}]}}');
        $schemas = Schemas::create($this->instance($datafile), [], function (SchemaIssue $issue) use (&$seen): ?string {
            $seen[] = $issue->mutation;
            return null;
        });
        $schemas->validate('s', new \stdClass(), ['mode' => 'x']);
        self::assertSame(['strict'], $seen);
    }

    public function testReportsAThrowingCheckOncePerDatafileAndFailsClosed(): void
    {
        $f = Featurevisor::createFeaturevisor([
            'datafile' => self::datafile('1', self::SCHEMAS), 'logLevel' => 'error',
            'onDiagnostic' => function (array $d): void { $this->details[] = $d; },
        ]);
        $schemas = Schemas::create($f);
        $handle = $schemas->get('signUp', [], [new Refinement('boom', function (): bool { throw new \RuntimeException('down'); }, 'city')]);
        $value = ['username' => 'ada', 'password' => 'long enough', 'city' => 'x'];
        self::assertSame(['refineError'], $this->codesOf($handle->validate($value)));
        $handle->validate($value);
        $found = array_values(array_filter($this->details, fn($d) => $d['code'] === 'schema_check_error'));
        self::assertCount(1, $found);
        self::assertSame('Check "boom" of schema "signUp" threw or rejected, so the value it checks fails closed.', $found[0]['message']);
        self::assertSame(['schemaKey' => 'signUp', 'check' => 'boom', 'path' => 'city'], $found[0]['details']);
        // A new datafile revision says it again.
        $f->setDatafile(self::datafile('2', self::SCHEMAS));
        $handle->validate($value);
        self::assertCount(2, array_filter($this->details, fn($d) => $d['code'] === 'schema_check_error'));
    }

    public function testFollowsReferencesToTheNestingLimit(): void
    {
        $schemas = Schemas::create($this->instance(self::datafile('1', '{"subject":{"hash":"s1","type":"array","items":{"schema":"subject"}}}')));
        $nest = static function (int $levels) {
            $value = [];
            for ($i = 1; $i < $levels; $i++) $value = [$value];
            return $value;
        };
        self::assertTrue($schemas->isValid('subject', $nest(129)));
        self::assertSame(['refineError'], $this->codesOf($schemas->validate('subject', $nest(130))));
    }

    public function testAViewFollowsContextChanges(): void
    {
        $datafile = self::datafile('1', '{"s":{"hash":"s1","type":"object","properties":{"a":{"type":"string"}},"required":[],'
            .'"mutations":[{"key":"strict","conditions":[{"attribute":"mode","operator":"equals","value":"x"}],"operations":[{"op":"append","path":["required"],"value":"a"}]}]}}');
        $f = $this->instance($datafile);
        $view = Schemas::create($f)->get('s')->withInput([]);
        self::assertFalse($view->field('a')->constraints()->required);
        $f->setContext(['mode' => 'x']);
        self::assertTrue($view->field('a')->constraints()->required);
    }
}
