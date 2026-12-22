<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Constraints;
use Featurevisor\Schemas\Issue;
use Featurevisor\Schemas\SchemaHandle;
use Featurevisor\Schemas\SchemaOption;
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

    private static function portable(Issue $issue, bool $message = false): string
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
                $actual = array_map(static fn(Issue $issue): string => self::portable($issue), $result->issues);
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

    public function testBuiltDatafileValidatesAsJavaScriptDoes(): void
    {
        $expected = self::builtDatafile();
        $datafile = (string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        foreach ($expected->cases as $case) {
            $context = (array) json_decode((string) json_encode($case->context), true);
            $result = self::schemasFor($datafile, $context)->validate($case->schema, $case->value);
            $actual = array_map(static fn(Issue $issue): string => self::portable($issue, true), $result->issues);
            $wanted = array_map(static fn($issue): string => self::canonical(self::loose($issue)), $case->issues);
            sort($actual);
            sort($wanted);
            self::assertSame($wanted, $actual, $case->schema.' '.json_encode($case->value));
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
            'booking' => $booking, 'bookingCheckIn' => $booking->field('checkIn'), 'bookingStreet' => $bookingStreet,
            'bookingStreetCity' => $bookingStreet->field('city'), 'bookingStreetGuest' => $bookingStreet->field('guests.0'),
            'subscription' => $schemas->get('subscription'), 'subscriptionReader' => $schemas->get('subscription')->field('readers[]'),
            'subscriptionNotify' => $schemas->get('subscription')->field('notify'),
            'order' => $order, 'dutchOrder' => $dutchOrder, 'dutchOrderKind' => $dutchOrder->field('documentKind'),
        ];
    }

    public function testBuiltDatafileDescribesFieldsAsJavaScriptDoes(): void
    {
        $expected = self::builtDatafile();
        $schemas = self::schemasFor((string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $constraints = static fn(Constraints $value): array => array_filter([
            'required' => $value->required ?: null, 'minLength' => $value->minLength, 'maxLength' => $value->maxLength,
            'min' => $value->min, 'max' => $value->max, 'step' => $value->step, 'multiple' => $value->multiple ?: null,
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
            // A saved `[]` is an empty object where the schema wants one, since PHP cannot tell it from one, so a case that
            // saves an empty list where an object belongs is read loosely. Every other empty object is compared as one.
            $loose = str_contains((string) json_encode($saved), '[]');
            $wanted = $loose ? self::loose($case->startingValues) : $case->startingValues;
            $found = $handle->startingValues($saved, $context);
            self::assertSame(self::canonical($wanted), self::canonical($loose ? self::loose($found) : $found), $case->schema.' '.json_encode($saved));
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
}
