<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\Refinement;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** A schema validation as an evaluation modules see, and the result built from what comes back. */
final class SchemasEvaluationTest extends TestCase
{
    /** @var array<int, string> */
    private array $diagnostics = [];

    /** @return array<string, mixed> */
    private static function datafile(bool $cyclic = false): array
    {
        $mutations = [[
            'key' => 'unitedStates',
            'conditions' => [['input' => 'country', 'operator' => 'equals', 'value' => 'US']],
            'operations' => [['op' => 'set', 'path' => ['required'], 'value' => ['email', 'state']]],
        ]];
        if ($cyclic) {
            $mutations[] = [
                'key' => 'loops',
                'conditions' => [['feature' => 'loop']],
                'operations' => [['op' => 'set', 'path' => ['required'], 'value' => ['email', 'country']]],
            ];
        }
        return [
            'schemaVersion' => '4',
            'revision' => '1',
            'segments' => [],
            'features' => [
                'loop' => ['hash' => 'f1', 'bucketBy' => 'userId', 'traffic' => [['key' => 'self', 'conditions' => [['feature' => 'loop']], 'percentage' => 100000]]],
            ],
            'variables' => [],
            'schemas' => [
                'signUp' => [
                    'hash' => 's1',
                    'type' => 'object',
                    'properties' => [
                        'email' => ['type' => 'string', 'minLength' => 3],
                        'country' => ['type' => 'string'],
                        'state' => ['type' => 'string'],
                    ],
                    'required' => ['email'],
                    'messages' => ['email' => ['minLength' => 'At least {minLength} characters']],
                    'mutations' => $mutations,
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $module */
    private function create(array $module = [], bool $cyclic = false, ?callable $translate = null): Schemas
    {
        $this->diagnostics = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => self::datafile($cyclic),
            'logLevel' => 'error',
            'context' => ['userId' => 'user-1'],
            'onDiagnostic' => function (array $diagnostic): void { $this->diagnostics[] = $diagnostic['code']; },
        ]);
        if ($module !== []) $f->addModule($module);
        return Schemas::create($f, [], $translate);
    }

    /** @return array<int, array{0: array<int, string|int>, 1: string}> */
    private static function issues(array $issues): array
    {
        return array_map(static fn(SchemaIssue $issue): array => [$issue->path, $issue->code], $issues);
    }

    public function testModulesObserveValidationsWithTheirReasonAndDetailsNeverValuesOrMessages(): void
    {
        $seen = [];
        $s = $this->create(['name' => 'audit', 'observeEvaluation' => static function (array $evaluation, array $options) use (&$seen): void {
            if ($evaluation['type'] === 'schema') $seen[] = $evaluation + ['source' => $options['source']];
        }]);

        self::assertSame([], $s->get('signUp')->validate(['email' => 'ada@example.com'])->issues);
        $s->get('signUp')->validate(['email' => 'a', 'country' => 'US']);
        $s->get('missing')->validate([]);

        self::assertSame([
            ['type' => 'schema', 'key' => 'signUp', 'reason' => 'valid', 'details' => ['valid' => true, 'hash' => 's1', 'issues' => []], 'source' => 'application'],
            ['type' => 'schema', 'key' => 'signUp', 'reason' => 'invalid', 'details' => ['valid' => false, 'hash' => 's1', 'issues' => [
                ['path' => ['state'], 'code' => 'required', 'mutation' => 'unitedStates'],
                ['path' => ['email'], 'code' => 'minLength'],
            ]], 'source' => 'application'],
            ['type' => 'schema', 'key' => 'missing', 'reason' => 'schema_not_found', 'details' => ['valid' => false, 'issues' => [
                ['path' => [], 'code' => 'schemaNotFound'],
            ]], 'source' => 'application'],
        ], $seen);
        self::assertStringNotContainsString('ada@example.com', (string) json_encode($seen));
        self::assertStringNotContainsString('At least', (string) json_encode($seen));
    }

    public function testDescribingAFieldIsAReadNotAnAnswerSoNothingIsObserved(): void
    {
        $seen = [];
        $s = $this->create(['name' => 'audit', 'observeEvaluation' => static function (array $evaluation) use (&$seen): void { $seen[] = $evaluation; }]);

        self::assertTrue($s->get('signUp')->withInput(['country' => 'US'])->field('state')->constraints()->required);

        self::assertSame([], $seen);
    }

    public function testAnswersFromWhatAfterEvaluationReturnsValidDropsTheIssuesInvalidWithNoneFailsClosed(): void
    {
        $turn = (object) ['reason' => null];
        $s = $this->create(['name' => 'override', 'afterEvaluation' => static function (array $evaluation) use ($turn): array {
            return $evaluation['type'] === 'schema' && $turn->reason !== null ? array_merge($evaluation, ['reason' => $turn->reason]) : $evaluation;
        }]);

        $turn->reason = 'valid';
        self::assertSame([], $s->get('signUp')->validate(['email' => 'a'])->issues);

        $turn->reason = 'invalid';
        self::assertSame([[[], 'refineError']], self::issues($s->get('signUp')->validate(['email' => 'ada@example.com'])->issues));

        // Any answer but valid, with no issue to show, fails the value closed too.
        $turn->reason = 'changed';
        self::assertSame([[[], 'refineError']], self::issues($s->get('signUp')->validate(['email' => 'ada@example.com'])->issues));
    }

    public function testAnEvaluationAModuleLeftWithoutAReasonFailsTheValueClosed(): void
    {
        $s = $this->create(['name' => 'careless', 'afterEvaluation' => static function (array $evaluation): array {
            unset($evaluation['reason']);
            return $evaluation;
        }]);

        self::assertSame([[[], 'refineError']], self::issues($s->get('signUp')->validate(['email' => 'ada@example.com'])->issues));
        self::assertSame([[[], 'refineError']], self::issues($s->get('signUp')->validate(['email' => 'a'])->issues));
    }

    public function testAModuleThatCopiesTheEvaluationWholeKeepsTheValidationsAnswer(): void
    {
        $s = $this->create(['name' => 'copier', 'afterEvaluation' => static function (array $evaluation): array {
            $copy = [];
            foreach ($evaluation as $field => $value) $copy[$field] = $value;
            return $copy;
        }]);

        self::assertSame([], $s->get('signUp')->validate(['email' => 'ada@example.com'])->issues);
        self::assertSame([[['email'], 'minLength']], self::issues($s->get('signUp')->validate(['email' => 'a'])->issues));
    }

    public function testAMutationWhoseConditionFailsFailsTheValueClosedReportedOnce(): void
    {
        $seen = [];
        $s = $this->create(['name' => 'audit', 'observeEvaluation' => static function (array $evaluation) use (&$seen): void { $seen[] = $evaluation['reason']; }], true);

        self::assertSame([[[], 'refineError']], self::issues($s->get('signUp')->validate(['email' => 'ada@example.com'])->issues));
        self::assertSame(['evaluation_error'], $this->diagnostics);
        self::assertSame(['error'], $seen);
    }

    public function testWordsTheIssueOfAValueFailedClosedThroughTheApplicationsTranslator(): void
    {
        $s = $this->create([], true, static fn(SchemaIssue $issue): string => 'translated '.$issue->code);

        $issues = $s->get('signUp')->validate(['email' => 'ada@example.com'])->issues;

        self::assertSame([[[], 'refineError']], self::issues($issues));
        self::assertSame('translated refineError', $issues[0]->message);
    }

    public function testWordsNothingTheCallerNeverGetsOnceAConditionFailedInAViewToo(): void
    {
        $worded = [];
        $s = $this->create([], true, static function (SchemaIssue $issue) use (&$worded): ?string {
            $worded[] = $issue->code;
            if ($issue->code !== 'refineError') throw new \RuntimeException('translator broke');
            return null;
        });

        // The field's own issue is not worded once the cycle failed the evaluation, in a view
        // where a mutation's condition is matched while the field is located.
        self::assertSame([[[], 'refineError']], self::issues($s->get('signUp')->withInput(['country' => 'NL'])->field('email')->validate('a')->issues));
        self::assertSame(['refineError'], $worded);
        // Outside a view too.
        $worded = [];
        self::assertSame([[[], 'refineError']], self::issues($s->get('signUp')->validate(['email' => 'a'])->issues));
        self::assertSame(['refineError'], $worded);
    }

    public function testAnErrorOfTheApplicationsOwnReachesTheCallerOnceModulesSawTheEvaluationFail(): void
    {
        $seen = [];
        $s = $this->create(
            ['name' => 'audit', 'observeEvaluation' => static function (array $evaluation) use (&$seen): void { $seen[] = $evaluation['reason']; }],
            false,
            static function (): string { throw new \RuntimeException('translator broke'); }
        );

        try {
            // required on email has no message of the schema's own, so the translator words it.
            $s->get('signUp')->validate([]);
            self::fail('The translator\'s error reaches the caller');
        } catch (\RuntimeException $error) {
            self::assertSame('translator broke', $error->getMessage());
        }
        self::assertSame(['error'], $seen);
    }

    public function testAFieldInARootViewWithACheckIsObservedOnce(): void
    {
        $seen = [];
        $f = Featurevisor::createFeaturevisor(['datafile' => self::datafile(), 'logLevel' => 'fatal', 'context' => ['userId' => 'user-1']]);
        $f->addModule(['name' => 'audit', 'observeEvaluation' => static function (array $evaluation, array $options) use (&$seen): void {
            $seen[] = $evaluation['type'].' '.$evaluation['key'].' '.$evaluation['reason'].' '.$options['source'];
        }]);
        $s = Schemas::create($f);
        $handle = $s->get('signUp', [], [new Refinement('notTaken', static fn($email): bool => $email !== 'taken@example.com', 'email', ['country'])]);

        $result = $handle->withInput(['country' => 'NL'])->field('email')->validate('taken@example.com');

        // A field's issues sit at its own path.
        self::assertSame([[[], 'refine']], self::issues($result->issues));
        // The rules are one evaluation, and the root issues the check waits on a read.
        self::assertSame(['schema signUp valid application'], $seen);
    }

    public function testValidatesAfterEveryPhaseWithABeforeAndAnAfterModule(): void
    {
        $calls = [];
        $s = $this->create([
            'name' => 'phases',
            'beforeEvaluation' => static function (array $options) use (&$calls): array {
                $calls[] = 'before '.$options['type'];
                return $options;
            },
            'afterEvaluation' => static function (array $evaluation) use (&$calls): array {
                $calls[] = 'after '.$evaluation['type'].' '.$evaluation['reason'];
                return $evaluation;
            },
        ]);

        self::assertTrue($s->isValid('signUp', ['email' => 'ada@example.com']));
        self::assertSame(['before schema', 'after schema valid'], $calls);
    }
}
