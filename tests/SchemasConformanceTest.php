<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\FieldConstraints;
use Featurevisor\Schemas\FlattenedIssues;
use Featurevisor\Schemas\IssueCode;
use Featurevisor\Schemas\OptionSource;
use Featurevisor\Schemas\Refinement;
use Featurevisor\Schemas\RenderAs;
use Featurevisor\Schemas\SchemaHandle;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\SchemaOption;
use Featurevisor\Schemas\SchemaResult;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** Runs conformance/schemas-validation.json, the cases every schemas package passes, and the JavaScript package's answers on a built datafile. */
final class SchemasConformanceTest extends TestCase
{
    /**
     * JSON text with keys sorted and numbers by value, so values compare by what they mean.
     *
     * @param mixed $value
     */
    private static function loose($value)
    {
        if ($value instanceof \JsonSerializable) $value = $value->jsonSerialize();
        if ($value instanceof \stdClass) $value = get_object_vars($value);
        return is_array($value) ? array_map([self::class, 'loose'], $value) : $value;
    }

    /** @param mixed $value */
    private static function canonical($value): string
    {
        if ($value instanceof \JsonSerializable) $value = $value->jsonSerialize();
        if ($value instanceof \stdClass) {
            // An empty object is not an empty list, where PHP tells them apart.
            if (get_object_vars($value) === []) return '{}';
            $value = get_object_vars($value);
        }
        if (is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1))) {
            return '['.implode(',', array_map([self::class, 'canonical'], $value)).']';
        }
        if (is_array($value)) {
            $entries = [];
            foreach ($value as $key => $item) $entries[(string) $key] = self::canonical($item);
            ksort($entries, SORT_STRING);
            $parts = [];
            foreach ($entries as $key => $item) $parts[] = json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).':'.$item;
            return '{'.implode(',', $parts).'}';
        }
        if (is_int($value) || is_float($value)) return var_export((float) $value, true);
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function portable(SchemaIssue $issue, bool $message = false): string
    {
        $fields = ['code' => $issue->code, 'path' => $issue->path, 'params' => $issue->params];
        if ($issue->mutation !== null) $fields['mutation'] = $issue->mutation;
        if ($message) $fields += ['message' => $issue->message, 'schema' => $issue->schema];
        return self::canonical(self::loose($fields));
    }

    /** @return mixed */
    private static function read(string $path)
    {
        // Objects stay objects, so an empty object and an empty array stay apart.
        return json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    }

    /** What a case that passes answers with: the value itself, unless the case says how it is read. */
    private static function validatedOf(\stdClass $case)
    {
        if (property_exists($case, 'validated')) return $case->validated;
        return property_exists($case, 'payload') ? $case->payload : $case->value;
    }

    public function testValidationConformance(): void
    {
        $fixture = self::read(__DIR__.'/../conformance/schemas-validation.json');
        self::assertSame('featurevisor.schemas-validation', $fixture->kind);
        self::assertSame(3, $fixture->schemaVersion);
        self::assertNotEmpty($fixture->cases);
        foreach ($fixture->cases as $case) {
            $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => $case->segments ?? new \stdClass(),
                'features' => new \stdClass(), 'variables' => $case->variables ?? new \stdClass(), 'schemas' => $case->schemas];
            $diagnostics = [];
            $f = Featurevisor::createFeaturevisor([
                'datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'context' => isset($case->context) ? (array) json_decode((string) json_encode($case->context), true) : [],
                // Errors reach onDiagnostic only at their own level or below.
                'logLevel' => 'error',
                'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic['code']; },
            ]);
            $schemas = Schemas::create($f);
            $expected = array_map(static function (\stdClass $issue): string {
                $fields = ['code' => $issue->code, 'path' => $issue->path, 'params' => $issue->params];
                if (isset($issue->mutation)) $fields['mutation'] = $issue->mutation;
                return self::canonical(self::loose($fields));
            }, $case->issues);
            sort($expected);
            // PHP reads an empty array as an empty object where a schema wants one, since PHP decodes {} as [] with arrays.
            if ($case->name === 'an array is not an object') {
                self::assertSame([], $case->value);
                $expected = [];
            }
            // Twice, so a compiled schema answers as a fresh one does.
            for ($round = 0; $round < 2; $round++) {
                $result = $schemas->validate($case->schema, $case->value);
                $actual = array_map(static fn(SchemaIssue $issue): string => self::portable($issue), $result->issues);
                sort($actual);
                self::assertSame($expected, $actual, $case->name);
                if ($result->issues === []) {
                    self::assertSame(self::canonical(self::validatedOf($case)), self::canonical($result->value), $case->name.': what validating answers with');
                }
            }
            if (property_exists($case, 'payload')) {
                self::assertSame(self::canonical($case->payload), self::canonical($schemas->get($case->schema)->withInput($case->value)->payload()), $case->name.': payload');
            }
            // The error diagnostics the case reports, each once, when it gives them.
            if (isset($case->diagnostics)) {
                $wanted = $case->diagnostics;
                sort($wanted);
                sort($diagnostics);
                self::assertSame($wanted, $diagnostics, $case->name);
            }
            $f->close();
        }
    }

    /** @param array<string, mixed> $context */
    private static function schemasFor(string $datafile, array $context = []): Schemas
    {
        return Schemas::create(Featurevisor::createFeaturevisor(['datafile' => $datafile, 'context' => $context, 'logLevel' => 'fatal']));
    }

    /** conformance/schemas-datafile.json: a datafile the CLI built, with the JavaScript package's answers on it. */
    private static function builtDatafile(): \stdClass
    {
        $fixture = self::read(__DIR__.'/../conformance/schemas-datafile.json');
        self::assertSame('featurevisor.schemas-datafile', $fixture->kind);
        self::assertSame(1, $fixture->schemaVersion);
        return $fixture;
    }

    /** The checks of the same fixture: which are asked, what holds one back and how their issues are worded. */
    public function testBuiltDatafileRunsChecksAsJavaScriptDoes(): void
    {
        $checks = self::builtDatafile()->checks;
        $datafile = (string) json_encode($checks->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        self::assertNotEmpty($checks->cases);
        foreach ($checks->cases as $index => $case) {
            $asked = [];
            // Each check and lookup is written as data, and answers that whatever its value is.
            $told = static function (string $key, $answer) use (&$asked): \Closure {
                return static function ($value) use (&$asked, $key, $answer) {
                    $asked[] = [$key, $value];
                    return $answer;
                };
            };
            $refine = array_map(static fn(\stdClass $check): Refinement => new Refinement(
                key: $check->key,
                check: $told($check->key, is_bool($check->answer) ? $check->answer : ['params' => self::loose($check->answer->params)]),
                path: $check->path,
                reads: $check->reads ?? [],
                message: $check->message ?? null,
            ), $case->refine);
            $optionSources = array_map(static fn(\stdClass $source): OptionSource => new OptionSource(
                key: $source->key,
                path: $source->path,
                // One that says nothing of finding only searches.
                search: property_exists($source, 'finds') ? null : static fn(): array => [],
                lookup: property_exists($source, 'finds') ? $told($source->key, $source->finds ? 'found' : null) : null,
                reads: $source->reads ?? [],
                message: $source->message ?? null,
            ), $case->optionSources);
            $handle = self::schemasFor($datafile)->get($case->schema, refine: $refine, optionSources: $optionSources);
            $one = property_exists($case, 'input') ? $handle->withInput($case->input) : $handle;
            if (property_exists($case, 'field')) $one = $one->field($case->field);

            $said = 'checks case '.$index;
            $actual = array_map(static fn(SchemaIssue $issue): string => self::canonical(self::loose($issue)), $one->validate($case->value)->issues);
            $wanted = array_map(static fn($issue): string => self::canonical(self::loose($issue)), $case->issues);
            self::assertSame($wanted, $actual, $said);
            $actual = array_map(static fn($call): string => self::canonical(self::loose($call)), $asked);
            $wanted = array_map(static fn($call): string => self::canonical(self::loose($call)), $case->asked);
            sort($actual);
            sort($wanted);
            self::assertSame($wanted, $actual, $said.' asked');
            $actual = $handle->reads();
            $wanted = $case->reads;
            sort($actual);
            sort($wanted);
            self::assertSame($wanted, $actual, $said.' reads');
            foreach ((array) $case->dependents as $path => $dependents) {
                self::assertSame($dependents, $handle->dependents((string) $path), $said.' dependents of '.$path);
            }
        }
    }

    public function testBuiltDatafileValidatesAsJavaScriptDoes(): void
    {
        $expected = self::builtDatafile();
        $datafile = (string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($expected->cases as $case) {
            $context = (array) json_decode((string) json_encode($case->context), true);
            $result = self::schemasFor($datafile, $context)->validate($case->schema, $case->value);
            $actual = array_map(static fn(SchemaIssue $issue): string => self::portable($issue, true), $result->issues);
            $wanted = array_map(static fn($issue): string => self::canonical(self::loose($issue)), $case->issues);
            sort($actual);
            sort($wanted);
            self::assertSame($wanted, $actual, $case->schema.' '.json_encode($case->value));
        }
    }

    /** The schema failures a validation tells, which telemetry counts by code and details, so every SDK words both alike. */
    public function testBuiltDatafileTellsDiagnosticsAsJavaScriptDoes(): void
    {
        $diagnostics = self::builtDatafile()->diagnostics;
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
        $sorted = static function (array $items): array {
            $texts = array_map(static fn($item): string => self::canonical(self::loose($item)), $items);
            sort($texts);
            return $texts;
        };
        self::assertNotEmpty($diagnostics->cases);
        foreach ($diagnostics->cases as $case) {
            $told = [];
            $f = Featurevisor::createFeaturevisor([
                'datafile' => (string) json_encode($diagnostics->first, $flags),
                'context' => (array) json_decode((string) json_encode($diagnostics->context), true),
                'logLevel' => 'debug',
                'onDiagnostic' => static function (array $diagnostic) use (&$told): void {
                    if (str_starts_with($diagnostic['code'], 'schema_')) {
                        $told[] = ['level' => $diagnostic['level'], 'code' => $diagnostic['code'], 'details' => $diagnostic['details']];
                    }
                },
            ]);
            $schemas = Schemas::create($f);
            $validate = static function () use (&$told, $schemas, $case): SchemaResult {
                $told = [];
                return $schemas->validate($case->schema, $case->value);
            };
            $first = $validate();
            self::assertSame($sorted($case->first), $sorted($told), $case->schema.': first');
            $actual = array_map(static fn(SchemaIssue $issue): string => self::portable($issue, true), $first->issues);
            sort($actual);
            self::assertSame($sorted($case->issues), $actual, $case->schema.': issues');
            $validate();
            self::assertSame($sorted($case->again), $sorted($told), $case->schema.': again');
            $f->setDatafile((string) json_encode($diagnostics->second, $flags));
            $validate();
            self::assertSame($sorted($case->renewed), $sorted($told), $case->schema.': renewed');
            $f->close();
        }
    }

    /** @return array<string, SchemaHandle> The handles the fixture's members describe, by name. */
    private static function memberHandles(Schemas $schemas): array
    {
        $signUp = $schemas->get('signUp');
        $business = $signUp->withInput(['accountType' => 'business']);
        $bank = $schemas->get('payment')->withInput(['method' => 'bank', 'amount' => 5000, 'cardToken' => 'a']);
        $membership = $schemas->get('membership')->withInput([
            'accountType' => 'personal', 'companyName' => 'Acme', 'nickname' => '', 'seats' => null, 'password' => '',
            'billing' => ['city' => 5], 'guests' => [['email' => ' ']],
        ]);
        $memberBusiness = $schemas->get('membership')->withInput([
            'accountType' => 'business', 'companyName' => ' Acme ', 'nickname' => '  ', 'billing' => ['country' => 'nl'], 'guests' => [['email' => ' ']],
        ]);
        $booking = $schemas->get('booking');
        $bookingStreet = $booking->withInput(['street' => 'Markt', 'guests' => [['idType' => 'passport'], new \stdClass()]]);
        $order = $schemas->get('order');
        $dutchOrder = $order->withInput(['country' => 'nl', 'payment' => 'giftCard'], ['country' => 'nl', 'depositLimit' => 500]);
        return [
            'signUp' => $signUp, 'accountType' => $signUp->field('accountType'), 'displayName' => $signUp->field('displayName'),
            'taxId' => $signUp->field('taxId'), 'businessTaxId' => $business->field('taxId'), 'newsletter' => $signUp->field('newsletter'),
            'businessNewsletter' => $business->field('newsletter'), 'business' => $business,
            'checkout' => $schemas->get('checkout'), 'register' => $schemas->get('register'), 'profile' => $schemas->get('profile'),
            'delivery' => $schemas->get('delivery'), 'deliveryExpress' => $schemas->get('delivery')->withInput(['country' => 'nl', 'express' => true]),
            'payment' => $schemas->get('payment'), 'paymentIban' => $schemas->get('payment')->field('iban'),
            'paymentBank' => $bank, 'paymentBankMethod' => $bank->field('method'),
            'household' => $schemas->get('household'), 'householdHoliday' => $schemas->get('household')->field('holiday'),
            'householdMoving' => $schemas->get('household')->withInput(['moving' => true]),
            'membership' => $membership, 'membershipCompany' => $membership->field('companyName'),
            'membershipBusiness' => $memberBusiness, 'membershipBusinessCompany' => $memberBusiness->field('companyName'),
            'membershipGuest' => $memberBusiness->field('guests.0'),
            'membershipBusinessBilling' => $memberBusiness->field('billing')->withInput(['country' => 'nl', 'city' => 5]),
            'membershipBilling' => $schemas->get('membership')->field('billing')->withInput(['city' => 5]),
            'booking' => $booking, 'bookingCheckIn' => $booking->field('checkIn'), 'bookingStreet' => $bookingStreet,
            'bookingStreetCity' => $bookingStreet->field('city'), 'bookingStreetGuest' => $bookingStreet->field('guests.0'),
            'subscription' => $schemas->get('subscription'), 'subscriptionReader' => $schemas->get('subscription')->field('readers[]'),
            'subscriptionNotify' => $schemas->get('subscription')->field('notify'),
            'order' => $order, 'dutchOrder' => $dutchOrder, 'dutchOrderKind' => $dutchOrder->field('documentKind'),
            'orderInNl' => Schemas::create(Featurevisor::createFeaturevisor([
                'datafile' => (string) json_encode(self::builtDatafile()->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'context' => ['country' => 'nl'], 'logLevel' => 'fatal',
            ]))->get('order'),
        ];
    }

    public function testBuiltDatafileDescribesFieldsAsJavaScriptDoes(): void
    {
        $expected = self::builtDatafile();
        $schemas = self::schemasFor((string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $constraints = static fn(FieldConstraints $value): array => array_filter([
            'required' => $value->required ?: null, 'minLength' => $value->minLength, 'maxLength' => $value->maxLength,
            'min' => $value->min, 'max' => $value->max, 'step' => $value->step, 'multiple' => $value->multiple ?: null,
            'minItems' => $value->minItems, 'maxItems' => $value->maxItems,
        ], static fn($item): bool => $item !== null);
        $fields = static fn(array $options): array => array_map(static fn(SchemaOption $option): array => $option->fields, $options);
        $handles = self::memberHandles($schemas);
        // The fixture lists every member, so a handle nobody built fails here.
        self::assertSame(array_keys((array) $expected->members), array_keys($handles));
        foreach ($handles as $name => $handle) {
            $wanted = $expected->members->{$name};
            self::assertSame($wanted->path, $handle->path(), $name);
            self::assertSame($wanted->fieldKeys, array_map(fn (SchemaHandle $field): string => $field->name(), $handle->fields()), $name);
            self::assertSame($wanted->renderAs, $handle->renderAs(), $name);
            self::assertSame($wanted->reads, $handle->reads(), $name);
            self::assertSame(self::canonical(self::loose($wanted->annotations)), self::canonical(self::loose($handle->annotations())), $name);
            if ($handle->renderAs() === 'object') {
                $actualConstraints = array_map($constraints, $handle->fieldConstraints());
                $actualOptions = array_map($fields, $handle->fieldOptions());
            } else {
                $actualConstraints = $constraints($handle->constraints());
                $actualOptions = $fields($handle->options());
            }
            self::assertSame(self::canonical(self::loose($wanted->constraints)), self::canonical(self::loose($actualConstraints)), $name);
            self::assertSame(self::canonical(self::loose($wanted->options)), self::canonical(self::loose($actualOptions)), $name);
            self::assertSame($wanted->hash, $handle->hash(), $name.': hash');
            $dependents = [];
            foreach ($handle->reads() as $read) $dependents[$read] = $handle->dependents($read);
            self::assertSame(self::canonical(self::loose($wanted->dependents)), self::canonical(self::loose($dependents)), $name.': dependents');
            self::assertSame(self::canonical($wanted->progress), self::canonical($handle->progress()), $name.': progress');
            self::assertSame($wanted->excluded, $handle->excluded(), $name.': excluded');
            self::assertSame(self::canonical($wanted->startingValues), self::canonical($handle->startingValues()), $name.': startingValues');
            self::assertSame(self::canonical($wanted->payload), self::canonical($handle->payload()), $name.': payload');
        }
    }

    public function testBuiltDatafileStartsFormsAsJavaScriptDoes(): void
    {
        $expected = self::builtDatafile();
        $datafile = (string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($expected->starts as $case) {
            $handle = self::schemasFor($datafile)->get($case->schema);
            $saved = property_exists($case, 'saved') ? $case->saved : null;
            $context = (array) json_decode((string) json_encode($case->context), true);
            $wanted = clone $case->startingValues;
            // PHP cannot tell a saved `[]` from an empty object, so under an optional group it starts as one does,
            // which is not at all, where JavaScript keeps the list.
            foreach ($saved instanceof \stdClass ? get_object_vars($saved) : [] as $key => $item) {
                if ($item === []) unset($wanted->{$key});
            }
            self::assertSame(self::canonical($wanted), self::canonical($handle->startingValues($saved, $context)), $case->schema.' '.json_encode($saved));
        }
    }

    public function testBuiltDatafileReadsFormDataAsJavaScriptDoes(): void
    {
        $expected = self::builtDatafile();
        $datafile = (string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($expected->forms as $case) {
            $handle = self::schemasFor($datafile)->get($case->schema);
            // As pairs, and as the urlencoded body a browser posts them in.
            $body = implode('&', array_map(static fn(array $pair): string => urlencode($pair[0]).'='.urlencode($pair[1]), $case->data));
            $label = $case->schema.' '.$body;
            self::assertSame(self::canonical($case->value), self::canonical($handle->fromFormData($case->data)), $label);
            self::assertSame(self::canonical($case->value), self::canonical($handle->fromFormData($body)), $label);
        }
    }

    /** Flattened issues as JSON, with the order that validating promises nothing about removed. */
    private static function flatJson(\JsonSerializable $flat): string
    {
        $json = json_decode((string) json_encode($flat), true);
        return self::flatLoose($json['formErrors'], (array) $json['fieldErrors']);
    }

    /**
     * @param array<int, string> $form
     * @param array<string, array<int, string>> $fields
     */
    private static function flatLoose(array $form, array $fields): string
    {
        sort($form);
        foreach ($fields as $name => $messages) {
            sort($messages);
            $fields[$name] = $messages;
        }
        ksort($fields);
        return (string) json_encode([$form, $fields]);
    }

    public function testIssuesAndFlatteningAreTheSameJson(): void
    {
        $expected = self::builtDatafile();
        $datafile = (string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($expected->cases as $case) {
            $context = (array) json_decode((string) json_encode($case->context), true);
            $result = self::schemasFor($datafile, $context)->validate($case->schema, $case->value);
            $label = $case->schema.' '.json_encode($case->value);
            $found = array_map(static fn(SchemaIssue $issue): string => self::canonical(json_decode((string) json_encode($issue))), $result->issues);
            $wanted = array_map(static fn($issue): string => self::canonical($issue), $case->issues);
            sort($found);
            sort($wanted);
            self::assertSame($wanted, $found, $label.': issue JSON');
            self::assertSame(
                self::flatLoose($case->flattened->formErrors, (array) json_decode((string) json_encode($case->flattened->fieldErrors), true)),
                self::flatJson($result->flattened()),
                $label.': flattened',
            );
            // A result is one JSON shape: the value when it passes, the issues when it fails, and nothing else.
            $json = json_decode((string) json_encode($result), true);
            self::assertSame($result->issues === [] ? ['value'] : ['issues'], array_keys($json), $label.': result JSON');
        }
    }

    public function testFormBodiesReadAsJavaScriptReadsThem(): void
    {
        $expected = self::builtDatafile();
        $datafile = (string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($expected->forms as $case) {
            $handle = self::schemasFor($datafile)->get($case->schema);
            self::assertSame(self::canonical($case->value), self::canonical($handle->fromFormData($case->body)), $case->schema.' '.$case->body);
        }
    }

    public function testServerIssuesMergeOrderAndFlatten(): void
    {
        $expected = self::builtDatafile();
        $schemas = self::schemasFor((string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach ($expected->merged as $case) {
            $handle = $schemas->get($case->schema);
            $own = array_map(static fn($item): SchemaIssue => SchemaIssue::of($item->path, $item->code, $item->message), $case->extra);
            $all = Schemas::orderIssues([...$own, ...$handle->validate($case->value)->issues], $handle);
            self::assertSame(
                self::canonical(array_map(static fn($pair): array => $pair, $case->ordered)),
                self::canonical(array_map(static fn(SchemaIssue $issue): array => [$issue->path, $issue->code], $all)),
                $case->schema.': order',
            );
            self::assertSame(
                self::flatLoose($case->flattened->formErrors, (array) json_decode((string) json_encode($case->flattened->fieldErrors), true)),
                self::flatJson(Schemas::flattenIssues($all)),
                $case->schema.': flattened',
            );
        }
    }

    public function testAFarIndexIsJudgedAloneAndAtOnce(): void
    {
        $expected = self::builtDatafile();
        $schemas = self::schemasFor((string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach ($expected->farIndexes as $case) {
            $input = json_decode((string) json_encode($case->input), true);
            $value = json_decode((string) json_encode($case->value));
            $started = microtime(true);
            $result = $schemas->get($case->schema)->withInput($input)->field($case->field)->validate($value);
            self::assertLessThan(2.0, microtime(true) - $started, $case->field);
            $found = array_map(static fn(SchemaIssue $issue): string => self::portable($issue, true), $result->issues);
            $wanted = array_map(static fn($issue): string => self::canonical(self::loose($issue)), $case->issues);
            sort($found);
            sort($wanted);
            self::assertSame($wanted, $found, $case->field);
        }
    }

    public function testTranslationsReceiveEveryIssue(): void
    {
        $expected = self::builtDatafile();
        $datafile = (string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($expected->translations as $case) {
            $schemas = Schemas::create(
                Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']),
                [],
                static fn(SchemaIssue $issue): ?string => $issue->code === 'required' ? null : $issue->code.'|'.$issue->message,
            );
            $result = $schemas->validate($case->schema, $case->value);
            $found = array_map(static fn(SchemaIssue $issue): string => $issue->message, $result->issues);
            $wanted = $case->messages;
            sort($found);
            sort($wanted);
            self::assertSame($wanted, $found, $case->schema);
        }
    }

    public function testOneHandleReadsEachDatafileSetWithTheSameRevision(): void
    {
        $expected = self::builtDatafile();
        $first = (string) json_encode($expected->updates[0]->datafile, JSON_THROW_ON_ERROR);
        $f = Featurevisor::createFeaturevisor(['datafile' => $first, 'logLevel' => 'fatal']);
        $handle = Schemas::create($f)->get($expected->updates[0]->schema);
        foreach ($expected->updates as $step) {
            $f->setDatafile((string) json_encode($step->datafile, JSON_THROW_ON_ERROR));
            $result = $handle->validate(json_decode((string) json_encode($step->value), true));
            $found = array_map(static fn(SchemaIssue $issue): string => self::canonical(json_decode((string) json_encode($issue))), $result->issues);
            $wanted = array_map(static fn($issue): string => self::canonical($issue), $step->issues);
            self::assertSame($wanted, $found, json_encode($step->datafile));
        }
    }

    public function testConstantsNameExactlyTheCodesAndKinds(): void
    {
        $expected = self::builtDatafile();
        $codes = array_values((new \ReflectionClass(IssueCode::class))->getConstants());
        $kinds = array_values((new \ReflectionClass(RenderAs::class))->getConstants());
        $wantedCodes = $expected->codes->issues;
        $wantedKinds = $expected->codes->renderAs;
        sort($codes);
        sort($kinds);
        sort($wantedCodes);
        sort($wantedKinds);
        self::assertSame($wantedCodes, $codes);
        self::assertSame($wantedKinds, $kinds);
    }

    /** @param array<int, mixed> $issues */
    private static function sortedIssues(array $issues): array
    {
        $found = array_map(static fn($issue): string => $issue instanceof SchemaIssue ? self::portable($issue, true) : self::canonical(self::loose($issue)), $issues);
        sort($found);
        return $found;
    }

    /** A value put under a key, levels deep, built here since some JSON readers stop at a hundred levels. */
    private static function nested($value, string $under, int $levels)
    {
        for ($level = 0; $level < $levels; $level++) $value = (object) [$under => $value];
        return $value;
    }

    public function testWhatARequestCanMakeASchemaDoIsBounded(): void
    {
        $limits = self::builtDatafile()->limits;
        $schemas = self::schemasFor((string) json_encode($limits->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach ($limits->values as $case) {
            $result = $schemas->validate($case->schema, self::nested($case->value, $case->under, $case->levels));
            self::assertSame(self::sortedIssues($case->issues), self::sortedIssues($result->issues), $case->schema.' '.json_encode($case->value));
        }
        foreach ($limits->names as $case) {
            $value = $schemas->get($case->schema)->fromFormData([[str_repeat($case->repeat, $case->times).$case->last, 'x']]);
            $depth = 0;
            while (is_array($value) && isset($value[$case->under])) {
                $value = $value[$case->under];
                $depth++;
            }
            self::assertSame($case->depth, $depth, $case->schema.' '.$case->times);
        }
        foreach ($limits->fields as $case) {
            $path = str_repeat($case->repeat, $case->times).$case->last;
            $view = $schemas->get($case->schema)->withInput($case->input);
            $label = $case->schema.' '.$case->times;
            self::assertSame(self::sortedIssues($case->issues), self::sortedIssues($view->field($path)->validate($case->value)->issues), $label);
            if (property_exists($case, 'dependents')) self::assertSame($case->dependents, $view->dependents($path), $label.': dependents');
        }
    }

    public function testAViewsFieldRunsTheEntriesAroundIt(): void
    {
        $expected = self::builtDatafile();
        $schemas = self::schemasFor((string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach ($expected->viewFields as $case) {
            $input = json_decode((string) json_encode($case->input), true);
            $value = json_decode((string) json_encode($case->value));
            $result = $schemas->get($case->schema)->withInput($input)->field($case->field)->validate($value);
            self::assertSame(self::sortedIssues($case->issues), self::sortedIssues($result->issues), $case->schema.' '.$case->field.' '.json_encode($case->value));
        }
    }

    public function testFormsUnderMutationsReadTheVariantTheContextSays(): void
    {
        $section = self::builtDatafile()->formsUnderMutations;
        $datafile = (string) json_encode($section->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($section->cases as $case) {
            $context = (array) json_decode((string) json_encode($case->context), true);
            $handle = self::schemasFor($datafile, $context)->get($case->schema);
            self::assertSame(self::canonical($case->value), self::canonical($handle->fromFormData($case->body, $context)), $case->schema.' '.$case->body);
        }
    }

    public function testAnOpenObjectsKeysAreWordedByTheirOwnKey(): void
    {
        $section = self::builtDatafile()->openKeys;
        $schemas = self::schemasFor((string) json_encode($section->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach ($section->cases as $case) {
            // PHP has no absent value for a field handle, so a case that gives none is not run.
            if (!property_exists($case, 'value') && property_exists($case, 'field')) continue;
            $handle = $schemas->get($case->schema);
            if (property_exists($case, 'input')) $handle = $handle->withInput(json_decode((string) json_encode($case->input), true));
            if (property_exists($case, 'field')) $handle = $handle->field($case->field);
            $value = property_exists($case, 'value') ? json_decode((string) json_encode($case->value)) : null;
            $result = property_exists($case, 'value') || !property_exists($case, 'field') ? $handle->validate($value) : $handle->validate(null);
            self::assertSame(self::sortedIssues($case->issues), self::sortedIssues($result->issues), json_encode($case));
        }
    }

    public function testPathsAreWrittenQuotedWhereAKeyWouldReadOtherwise(): void
    {
        $expected = self::builtDatafile();
        $schemas = self::schemasFor((string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        foreach ($expected->paths as $case) {
            $handle = $schemas->get($case->schema)->field($case->field);
            self::assertSame($case->path, $handle->path(), $case->field);
            self::assertSame($case->name, $handle->name(), $case->field);
        }
    }

    /** @return array<string, mixed> */
    private static function describedField(SchemaHandle $handle): array
    {
        $constraints = static fn(FieldConstraints $value): array => json_decode((string) json_encode($value), true);
        $object = $handle->renderAs() === 'object';
        $reads = $handle->reads();
        $dependents = [];
        foreach ($reads as $read) $dependents[$read] = $handle->dependents($read);
        return [
            'path' => $handle->path(),
            'renderAs' => $handle->renderAs(),
            'constraints' => $object ? array_map($constraints, $handle->fieldConstraints()) : $constraints($handle->constraints()),
            'annotations' => $handle->annotations(),
            'reads' => $reads,
            'dependents' => $dependents,
            'progress' => json_decode((string) json_encode($handle->progress()), true),
        ];
    }

    public function testReadingAndDescribingByTheValueAsJavaScriptDoes(): void
    {
        $section = self::builtDatafile()->byValue;
        $datafile = (string) json_encode($section->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($section->forms as $case) {
            $handle = self::schemasFor($datafile)->get($case->schema);
            if (property_exists($case, 'input')) $handle = $handle->withInput(json_decode((string) json_encode($case->input), true));
            $read = $handle->fromFormData($case->body);
            self::assertSame(self::canonical($case->value), self::canonical($read), $case->schema.' '.$case->body);
            self::assertSame(self::sortedIssues($case->issues), self::sortedIssues($handle->validate($read)->issues), $case->schema.' '.$case->body.': issues');
        }
        foreach ($section->dependents as $case) {
            self::assertSame(self::canonical(self::loose($case->dependents)), self::canonical(self::loose(self::schemasFor($datafile)->get($case->schema)->dependents($case->path))), $case->schema.' '.$case->path.': dependents');
        }
        foreach ($section->fields as $case) {
            $context = (array) json_decode((string) json_encode($case->context), true);
            $handle = self::schemasFor($datafile, $context)->get($case->schema);
            if (property_exists($case, 'input')) $handle = $handle->withInput(json_decode((string) json_encode($case->input), true));
            if ($case->field !== '') $handle = $handle->field($case->field);
            $label = $case->schema.' '.$case->field;
            $found = self::describedField($handle);
            self::assertSame($case->path, $found['path'], $label.': path');
            self::assertSame($case->renderAs, $found['renderAs'], $label.': renderAs');
            self::assertSame(self::canonical(self::loose($case->constraints)), self::canonical(self::loose($found['constraints'])), $label.': constraints');
            self::assertSame(self::canonical(self::loose($case->annotations)), self::canonical(self::loose($found['annotations'])), $label.': annotations');
            self::assertSame($case->reads, $found['reads'], $label.': reads');
            self::assertSame(self::canonical(self::loose($case->dependents)), self::canonical(self::loose($found['dependents'])), $label.': dependents');
            self::assertSame(self::canonical($case->progress), self::canonical($found['progress']), $label.': progress');
            if (property_exists($case, 'value')) {
                $result = $handle->validate(json_decode((string) json_encode($case->value), true));
                self::assertSame(self::sortedIssues($case->issues), self::sortedIssues($result->issues), $label.': issues');
            }
        }
        foreach ($section->starts as $case) {
            $handle = self::schemasFor($datafile)->get($case->schema);
            // As objects, since an empty PHP array is a list.
            $saved = json_decode((string) json_encode($case->saved));
            self::assertSame(self::canonical($case->startingValues), self::canonical($handle->startingValues($saved)), $case->schema.' '.json_encode($case->saved));
        }
    }

    public function testAMergedDatafileThatChangesAReferencedSchemaReachesAKeptHandle(): void
    {
        $section = self::builtDatafile()->keptRevisionMerged;
        $encode = static fn($value): string => (string) json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $f = Featurevisor::createFeaturevisor(['datafile' => $encode($section->first), 'logLevel' => 'fatal']);
        $handle = Schemas::create($f)->get($section->schema);
        foreach (['before', 'after'] as $state) {
            if ($state === 'after') $f->setDatafile($encode($section->merge));
            $expected = $section->{$state};
            $constraints = array_map(static fn(FieldConstraints $value): array => json_decode((string) json_encode($value), true), $handle->fieldConstraints());
            // A field with no limits is an empty object in the fixture and no member at all here.
            self::assertSame(self::canonical(array_filter(json_decode($encode($expected->constraints), true))), self::canonical(array_filter($constraints)), $state);
            foreach ($section->values as $at => $value) {
                $result = $handle->validate(json_decode($encode($value), true));
                $case = $expected->results[$at];
                self::assertSame(self::sortedIssues($case->issues), self::sortedIssues($result->issues), $state);
                if ($case->value !== null) self::assertSame(json_decode($encode($case->value), true), (array) json_decode($encode($result->value), true), $state);
            }
        }
    }

    public function testADatafileThatKeepsItsRevisionChangesVersionAndAnswers(): void
    {
        $section = self::builtDatafile()->keptRevision;
        $context = (array) json_decode((string) json_encode($section->context), true);
        $f = Featurevisor::createFeaturevisor([
            'datafile' => (string) json_encode($section->steps[0]->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'context' => $context, 'logLevel' => 'fatal',
        ]);
        $handle = Schemas::create($f)->get($section->schema);
        $version = $handle->version();
        foreach ($section->steps as $step) {
            $f->setDatafile((string) json_encode($step->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
            self::assertSame($step->versionChanged, $handle->version() !== $version);
            $version = $handle->version();
            self::assertSame(self::canonical(self::loose($step->constraints)), self::canonical(self::loose(array_map(static fn(FieldConstraints $value): array => json_decode((string) json_encode($value), true), $handle->fieldConstraints()))));
            $result = $handle->validate(json_decode((string) json_encode($section->value), true));
            self::assertSame(self::sortedIssues($step->issues), self::sortedIssues($result->issues));
        }
    }
}
