<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** Runs the snippets of the README's "Schemas" part for forms, and checks each answer it shows. */
final class SchemasReadmeTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function datafile(string $revision = '1', int $minLength = 2): array
    {
        return ['schemaVersion' => '4', 'revision' => $revision, 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(), 'schemas' => [
            'signUp' => [
                'hash' => 'signUp-'.$revision,
                'type' => 'object',
                'properties' => [
                    'email' => ['type' => 'string', 'pattern' => '^[^@]+@[^@]+$', 'annotations' => ['title' => 'Email']],
                    'displayName' => ['type' => 'string', 'minLength' => $minLength, 'maxLength' => 40, 'trim' => true, 'blank' => 'absent', 'annotations' => ['title' => 'Display name']],
                    'country' => ['type' => 'string', 'enum' => ['nl', 'de', 'be'], 'annotations' => ['default' => 'nl', 'options' => [
                        'nl' => ['title' => 'Netherlands'], 'de' => ['title' => 'Germany'], 'be' => ['title' => 'Belgium'],
                    ]]],
                    'accountType' => ['type' => 'string', 'enum' => ['personal', 'business'], 'annotations' => ['title' => 'Account type']],
                    'taxId' => ['type' => 'string', 'excluded' => true, 'annotations' => ['title' => 'Tax ID']],
                    'birthday' => ['type' => 'string', 'format' => 'date', 'annotations' => ['title' => 'Birthday']],
                    'newsletter' => ['type' => 'boolean'],
                    'invites' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'admin' => ['type' => 'boolean']], 'required' => ['name']]],
                ],
                'required' => ['email', 'displayName', 'country', 'accountType'],
                'annotations' => ['title' => 'Create your account', 'order' => ['displayName', 'email', 'country']],
                'mutations' => [[
                    'key' => 'business',
                    'conditions' => [['input' => 'accountType', 'operator' => 'equals', 'value' => 'business']],
                    'operations' => [['op' => 'set', 'path' => ['properties', 'taxId', 'excluded'], 'value' => false], ['op' => 'appendUnique', 'path' => ['required'], 'value' => 'taxId']],
                ]],
            ],
        ]];
    }

    private static function instance(): Featurevisor
    {
        return Featurevisor::createFeaturevisor(['datafile' => json_encode(self::datafile(), JSON_THROW_ON_ERROR), 'logLevel' => 'fatal']);
    }

    public function testValidateAValue(): void
    {
        $s = Schemas::create(self::instance());
        $result = $s->validate('signUp', ['email' => 'user-1@example.com', 'displayName' => '  Ada ', 'country' => 'nl', 'accountType' => 'personal', 'taxId' => 'NL123']);
        self::assertTrue($result->isValid());
        // The tax ID of a personal account is left out, and the name trimmed, and the value given never changes.
        self::assertSame(['email' => 'user-1@example.com', 'displayName' => 'Ada', 'country' => 'nl', 'accountType' => 'personal'], $result->value);
        $value = ['email' => 'user-1@example.com', 'displayName' => 'Ada', 'country' => 'nl', 'accountType' => 'personal'];
        self::assertSame($value, $s->validate('signUp', $value)->value);

        $signUp = $s->get('signUp');
        $issues = Schemas::orderIssues($signUp->validate(['email' => 'nope', 'displayName' => 'A', 'country' => 'nl', 'accountType' => 'personal'])->issues, $signUp);
        self::assertSame(['displayName', 'email'], array_map(static fn($issue): string => $issue->field(), $issues));
        self::assertSame('Display name must be at least 2 characters long.', $issues[0]->message);
    }

    public function testStartAForm(): void
    {
        $signUp = Schemas::create(self::instance())->get('signUp');
        self::assertSame(['country' => 'nl'], $signUp->startingValues());
        self::assertSame(['country' => 'nl'], $signUp->startingValues(null));
        self::assertSame(['country' => 'nl'], $signUp->startingValues([]));
        self::assertSame(['displayName' => 'Ada', 'country' => 'nl'], $signUp->startingValues(['id' => 7, 'displayName' => 'Ada', 'accountType' => null]));
        self::assertEquals(new \stdClass(), $signUp->field('invites[]')->startingValues());
        self::assertEquals(new \stdClass(), Schemas::create(self::instance())->get('missing')->startingValues());
    }

    public function testLeaveOutWhatDoesNotApplyAndShowWhatIsLeft(): void
    {
        $signUp = Schemas::create(self::instance())->get('signUp');
        $view = $signUp->withInput(['email' => 'user-1@example.com', 'displayName' => 'Ada', 'accountType' => 'personal', 'taxId' => 'NL123456789B01']);
        self::assertTrue($view->field('taxId')->excluded());
        self::assertSame(['email' => 'user-1@example.com', 'displayName' => 'Ada', 'accountType' => 'personal'], $view->payload());
        self::assertNull($signUp->payload());
        self::assertSame(
            ['displayName', 'email', 'country', 'accountType', 'birthday', 'invites', 'newsletter', 'taxId'],
            array_map(static fn($field): string => $field->path(), $signUp->fields())
        );

        $progress = $signUp->withInput(['accountType' => 'business', 'displayName' => 'Ada'])->progress();
        self::assertSame(['email', 'displayName', 'country', 'accountType', 'taxId'], $progress->required);
        self::assertSame(['email', 'country', 'taxId'], $progress->missing);
    }

    public function testValidateAgainAtTheRightTime(): void
    {
        $f = self::instance();
        $signUp = Schemas::create($f)->get('signUp');
        self::assertSame(['taxId'], $signUp->dependents('accountType'));
        self::assertSame([], $signUp->dependents('email'));
        self::assertSame('signUp-1', $signUp->hash());

        $before = $signUp->version();
        $f->setDatafile(json_encode(self::datafile('2', 3), JSON_THROW_ON_ERROR));
        self::assertNotSame($before, $signUp->version());
        self::assertSame('signUp-2', $signUp->hash());
    }

    public function testReadFormData(): void
    {
        $signUp = Schemas::create(self::instance())->get('signUp');
        $body = 'displayName=+Ada+&email=user-1%40example.com&accountType=business&newsletter=on&invites.0.name=Grace&invites[1][name]=Alan&invites[1][admin]=on&submit=Send';
        $value = $signUp->fromFormData($body);
        self::assertSame([
            'displayName' => ' Ada ', 'email' => 'user-1@example.com', 'accountType' => 'business', 'newsletter' => true,
            'invites' => [['name' => 'Grace', 'admin' => false], ['name' => 'Alan', 'admin' => true]],
        ], $value);
        // What it reads is what validating accepts, once the rest is filled in.
        self::assertSame(['taxId'], array_map(static fn($issue): string => $issue->field(), $signUp->validate($value + ['country' => 'nl'])->issues));
        self::assertSame(['displayName' => 'Ada', 'accountType' => 'personal', 'newsletter' => false], $signUp->fromFormData([['displayName', 'Ada'], ['accountType', 'personal']]));

        // The post of the README: the raw body, read and validated.
        $result = $signUp->validate($signUp->fromFormData('displayName=A&email=nope&accountType=personal&country=nl'));
        self::assertSame('{"formErrors":[],"fieldErrors":{"displayName":["Display name must be at least 2 characters long."],"email":["Email is not in the expected format."]}}', json_encode($result->flatten()));
    }

    public function testRenderAsDate(): void
    {
        self::assertSame('date', Schemas::create(self::instance())->get('signUp')->field('birthday')->renderAs());
    }
}
