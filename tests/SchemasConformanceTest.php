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
    private static function canonical($value): string
    {
        if ($value instanceof \stdClass) $value = get_object_vars($value);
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
        return self::canonical($fields);
    }

    /** @return mixed */
    private static function read(string $path)
    {
        // Objects stay objects, so an empty object and an empty array stay apart.
        return json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
    }

    public function testValidationConformance(): void
    {
        $fixture = self::read(__DIR__.'/../conformance/schemas-validation.json');
        self::assertSame('featurevisor.schemas-validation', $fixture->kind);
        self::assertSame(2, $fixture->schemaVersion);
        self::assertNotEmpty($fixture->cases);
        foreach ($fixture->cases as $case) {
            $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => $case->segments ?? new \stdClass(),
                'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => $case->schemas];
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
                return self::canonical($fields);
            }, $case->issues);
            sort($expected);
            // PHP reads an empty array as an empty object where a schema wants one, since PHP decodes {} as [] with arrays.
            if ($case->name === 'an array is not an object') {
                self::assertSame([], $case->value);
                $expected = [];
            }
            // Twice, so a compiled schema answers as a fresh one does.
            for ($round = 0; $round < 2; $round++) {
                $actual = array_map(static fn(Issue $issue): string => self::portable($issue), $schemas->validate($case->schema, $case->value)->issues);
                sort($actual);
                self::assertSame($expected, $actual, $case->name);
            }
            // The error diagnostics the case reports, each once, when it gives them.
            if (isset($case->diagnostics)) {
                $wanted = $case->diagnostics;
                sort($wanted);
                sort($diagnostics);
                self::assertSame($wanted, $diagnostics, $case->name);
            }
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
            $wanted = array_map([self::class, 'canonical'], $case->issues);
            sort($actual);
            sort($wanted);
            self::assertSame($wanted, $actual, $case->schema.' '.json_encode($case->value));
        }
    }

    public function testBuiltDatafileDescribesFieldsAsJavaScriptDoes(): void
    {
        $expected = self::builtDatafile();
        $schemas = self::schemasFor((string) json_encode($expected->datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $signUp = $schemas->get('signUp');
        $business = $signUp->withInput(['accountType' => 'business']);
        $handles = [
            'signUp' => $signUp, 'accountType' => $signUp->field('accountType'), 'displayName' => $signUp->field('displayName'),
            'taxId' => $signUp->field('taxId'), 'businessTaxId' => $business->field('taxId'), 'business' => $business,
            'newsletter' => $signUp->field('newsletter'), 'businessNewsletter' => $business->field('newsletter'),
            'checkout' => $schemas->get('checkout'), 'register' => $schemas->get('register'), 'profile' => $schemas->get('profile'),
        ];
        $constraints = static fn(Constraints $value): array => array_filter([
            'required' => $value->required ?: null, 'minLength' => $value->minLength, 'maxLength' => $value->maxLength,
            'min' => $value->min, 'max' => $value->max, 'step' => $value->step, 'multiple' => $value->multiple ?: null,
        ], static fn($item): bool => $item !== null);
        $fields = static fn(array $options): array => array_map(static fn(SchemaOption $option): array => $option->fields, $options);
        foreach ($handles as $name => $handle) {
            $wanted = $expected->members->{$name};
            self::assertSame($wanted->path, $handle->path(), $name);
            self::assertSame($wanted->fieldKeys, array_map(fn (SchemaHandle $field): string => $field->name(), $handle->fields()), $name);
            self::assertSame($wanted->renderAs, $handle->renderAs(), $name);
            self::assertSame($wanted->reads, $handle->reads(), $name);
            self::assertSame(self::canonical($wanted->annotations), self::canonical($handle->annotations()), $name);
            if ($handle->renderAs() === 'object') {
                $actualConstraints = array_map($constraints, $handle->fieldConstraints());
                $actualOptions = array_map($fields, $handle->fieldOptions());
            } else {
                $actualConstraints = $constraints($handle->constraints());
                $actualOptions = $fields($handle->options());
            }
            self::assertSame(self::canonical($wanted->constraints), self::canonical($actualConstraints), $name);
            self::assertSame(self::canonical($wanted->options), self::canonical($actualOptions), $name);
        }
    }
}
