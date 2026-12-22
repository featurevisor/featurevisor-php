<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\FlattenedIssues;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\Schemas;
use Featurevisor\Schemas\SchemaException;
use PHPUnit\Framework\TestCase;

// Required by path, since CI also runs these tests on an installation without the development autoloader.
require_once __DIR__.'/SignUpDatafile.php';

/** Runs the snippets of the README's "Schemas" part against the website's `signUp`, and checks each answer it shows. */
final class SchemasReadmeTest extends TestCase
{
    private static function instance(bool $annotated = false, string $revision = '1'): Featurevisor
    {
        return Featurevisor::createFeaturevisor([
            'datafile' => json_encode(SignUpDatafile::datafile($revision, $annotated), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'logLevel' => 'fatal',
        ]);
    }

    private const VALUE = [
        'email' => 'user-1@example.com', 'confirmEmail' => 'user-1@example.com', 'displayName' => 'A', 'country' => 'nl', 'accountType' => 'personal',
    ];

    public function testValidateAValueAndReadTheIssues(): void
    {
        $s = Schemas::create(self::instance());
        $result = $s->validate('signUp', self::VALUE);
        self::assertFalse($result->isValid());
        self::assertSame(
            '{"message":"Use at least 2 characters","path":["displayName"],"code":"minLength","params":{"minLength":2,"length":1},"schema":"signUp"}',
            json_encode($result->issues[0])
        );
        self::assertSame('{"formErrors":[],"fieldErrors":{"displayName":["Use at least 2 characters"]}}', json_encode($result->flattened()));
        self::assertSame('{"issues":[{"message":"Use at least 2 characters","path":["displayName"],"code":"minLength","params":{"minLength":2,"length":1},"schema":"signUp"}]}', json_encode($result));

        $valid = $s->validate('signUp', ['displayName' => ' Ada '] + self::VALUE);
        self::assertTrue($valid->isValid());
        self::assertSame('Ada', $valid->value['displayName']);
        self::assertSame('{"value":', substr((string) json_encode($valid), 0, 9));
        self::assertSame($valid->value, $s->parse('signUp', ['displayName' => ' Ada '] + self::VALUE));

        try {
            $s->parse('signUp', self::VALUE);
            self::fail('parse should throw');
        } catch (SchemaException $error) {
            self::assertSame('signUp', $error->getSchema());
            self::assertSame('{"formErrors":[],"fieldErrors":{"displayName":["Use at least 2 characters"]}}', json_encode($error->getFlattened()));
        }

        $signUp = $s->get('signUp');
        $taken = SchemaIssue::of(['email'], 'taken', 'That email is registered');
        $all = Schemas::orderIssues([...$result->issues, $taken], $signUp);
        self::assertSame(['displayName', 'email'], array_map(static fn($issue): string => $issue->field(), $all));
        self::assertSame(
            '{"formErrors":[],"fieldErrors":{"displayName":["Use at least 2 characters"],"email":["That email is registered"]}}',
            json_encode(Schemas::flattenIssues($all))
        );
        self::assertSame(['address', 'signUp'], $s->keys());
        self::assertTrue($s->has('signUp'));
        self::assertSame('schemaNotFound', $s->validate('nope', [])->issues[0]->code);
    }

    public function testConstraintsChoicesAndAnnotations(): void
    {
        $s = Schemas::create(self::instance(true));
        $signUp = $s->get('signUp');
        $constraints = $signUp->fieldConstraints();
        self::assertSame(['email', 'confirmEmail', 'displayName', 'password', 'country', 'accountType', 'taxId', 'referredBy', 'address', 'address.country', 'address.street', 'address.postcode', 'address.city', 'invites'], array_keys($constraints));
        self::assertSame('{"required":true,"minLength":2,"maxLength":40}', json_encode($signUp->field('displayName')->constraints()));
        self::assertSame(['required' => true, 'minlength' => 2, 'maxlength' => 40], $signUp->field('displayName')->constraints()->attributes());
        self::assertSame('{}', json_encode($constraints['taxId']));
        self::assertSame('{"multiple":true}', json_encode($constraints['invites']));
        self::assertSame('{"minLength":8}', json_encode($constraints['password']));

        $country = $signUp->field('country');
        self::assertSame('select', $country->renderAs());
        self::assertSame(
            [['title' => 'Netherlands', 'flag' => 'nl', 'region' => 'benelux', 'value' => 'nl'], ['title' => 'Germany', 'flag' => 'de', 'region' => 'dach', 'value' => 'de'], ['title' => 'Belgium', 'hidden' => true, 'value' => 'be']],
            array_map(static fn($option): array => $option->fields, $country->options())
        );
        self::assertSame('Netherlands', $country->option('nl')->title);
        self::assertNull($country->option('fr'));

        self::assertSame('Create your account', $signUp->annotations()['title']);
        self::assertSame('user-1@example.com', $signUp->field('email')->annotations()['placeholder']);
        self::assertSame('nl', $signUp->field('country')->annotations()['default']);
        self::assertSame(['displayName', 'email', 'country', 'accountType', 'address'], array_slice(array_map(static fn($field): string => $field->path(), $signUp->fields()), 0, 5));
        self::assertSame(['country', 'street', 'postcode', 'city'], array_map(static fn($field): string => $field->name(), $signUp->field('address')->fields()));

        self::assertSame(['country' => 'nl'], $signUp->startingValues());
        self::assertSame(['displayName' => 'Ada', 'country' => 'nl'], $signUp->startingValues(['id' => 7, 'displayName' => 'Ada', 'accountType' => null]));
        self::assertEquals(new \stdClass(), $signUp->field('invites[]')->startingValues());
        self::assertSame('signUp-1', $signUp->hash());
        self::assertNull($s->get('nope')->hash());
    }

    public function testFollowTheValuesAndShowWhatIsLeft(): void
    {
        $f = self::instance();
        $signUp = Schemas::create($f)->get('signUp');
        $values = ['accountType' => 'business', 'country' => 'nl'];
        self::assertFalse($signUp->field('taxId')->constraints()->required);
        self::assertTrue($signUp->withInput($values)->field('taxId')->constraints()->required);
        self::assertSame(['accountType', 'country', 'confirmEmail', 'email', 'displayName', 'invites[].admin'], $signUp->reads());

        $before = $signUp->withInput($values)->field('displayName')->constraints();
        self::assertSame(40, $before->maxLength);
        $f->setContext(['plan' => 'paid']);
        self::assertSame(80, $signUp->withInput($values)->field('displayName')->constraints()->maxLength);
        $f->setContext(['plan' => 'free']);

        $view = $signUp->withInput(['email' => 'user-1@example.com', 'displayName' => 'Ada', 'accountType' => 'personal', 'taxId' => 'NL123456789B01']);
        self::assertTrue($view->field('taxId')->excluded());
        self::assertSame(['email' => 'user-1@example.com', 'displayName' => 'Ada', 'accountType' => 'personal'], $view->payload());
        self::assertNull($signUp->payload());

        $progress = $signUp->withInput(['accountType' => 'business', 'displayName' => 'Ada'])->progress();
        self::assertSame(['email', 'confirmEmail', 'displayName', 'country', 'accountType', 'taxId'], $progress->required);
        self::assertSame(['email', 'confirmEmail', 'country', 'taxId'], $progress->missing);

        self::assertSame(['taxId'], $signUp->dependents('accountType'));
        self::assertSame(['confirmEmail', 'displayName'], $signUp->dependents('email'));
        self::assertSame(['invites.2.name'], $signUp->dependents('invites.2.admin'));

        $version = $signUp->version();
        $f->setDatafile(json_encode(SignUpDatafile::datafile('2'), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        self::assertNotSame($version, $signUp->version());
        self::assertSame('signUp-2', $signUp->hash());
    }

    public function testChooseTheMessagesAndTranslate(): void
    {
        $f = self::instance();
        $s = Schemas::create($f, messages: ['required' => 'This field is required']);
        $required = array_map(static fn($issue): string => $issue->message, $s->validate('signUp', ['email' => 'user-1@example.com'])->issues);
        self::assertContains('This field is required', $required);
        $leaderboard = $s->get('signUp', messages: ['displayName' => ['maxLength' => 'Names on the leaderboard fit {maxLength} characters']]);
        $long = ['displayName' => str_repeat('a', 41)] + self::VALUE;
        $messages = array_map(static fn($issue): string => $issue->message, $leaderboard->validate($long)->issues);
        self::assertSame(['Names on the leaderboard fit 40 characters'], $messages);

        $translated = Schemas::create(
            $f,
            messages: ['required' => 'errors.required'],
            translate: static fn($issue, $info): string => $issue->message.' in '.($info->context()['locale'] ?? '?'),
        );
        $f->setContext(['locale' => 'nl']);
        $found = $translated->validate('signUp', ['email' => 'user-1@example.com'])->issues;
        self::assertContains('errors.required in nl', array_map(static fn($issue): string => $issue->message, $found));
    }

    public function testReadFormData(): void
    {
        $signUp = Schemas::create(self::instance())->get('signUp');
        $body = 'displayName=+Ada+&email=user-1%40example.com&accountType=business&country=nl&invites.0.email=a%40b.co&invites[1][email]=c%40d.co&invites[1][admin]=on&submit=Send';
        $value = $signUp->fromFormData($body);
        self::assertSame([
            'displayName' => ' Ada ', 'email' => 'user-1@example.com', 'accountType' => 'business', 'country' => 'nl',
            'invites' => [['email' => 'a@b.co', 'admin' => false], ['email' => 'c@d.co', 'admin' => true]],
        ], $value);
        $issues = array_map(static fn($issue): string => $issue->field().' '.($issue->mutation ?? '-'), $signUp->validate($value)->issues);
        sort($issues);
        self::assertSame(['confirmEmail -', 'invites.1.name adminInvite', 'taxId business'], $issues);

        $expected = ['displayName' => 'Ada', 'accountType' => 'personal'];
        self::assertSame($expected, $signUp->fromFormData(['displayName' => 'Ada', 'accountType' => 'personal']));
        self::assertSame($expected, $signUp->fromFormData([['displayName', 'Ada'], ['accountType', 'personal']]));
        self::assertSame(
            ['invites' => [['email' => 'a@b.co', 'admin' => false]]],
            $signUp->fromFormData(['invites' => [['email' => 'a@b.co']]])
        );

        $result = $signUp->validate($signUp->fromFormData('displayName=A&email=nope&accountType=personal&country=nl'));
        $flat = json_decode((string) json_encode($result->flattened()), true);
        self::assertSame(['Use at least 2 characters'], $flat['fieldErrors']['displayName']);
        self::assertSame(['Enter an email such as user-1@example.com'], $flat['fieldErrors']['email']);
    }

    public function testValidateOnTheServerWithTheRequestsContext(): void
    {
        $s = Schemas::create(self::instance());
        $long = ['displayName' => str_repeat('a', 60)] + self::VALUE;
        self::assertFalse($s->validate('signUp', $long)->isValid());
        self::assertSame($long['displayName'], $s->parse('signUp', $long, ['plan' => 'paid'])['displayName']);
    }

    public function testRenderAsDate(): void
    {
        $datafile = SignUpDatafile::datafile();
        $datafile['schemas']['signUp']['properties']['birthday'] = ['type' => 'string', 'format' => 'date'];
        $f = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'logLevel' => 'fatal']);
        self::assertSame('date', Schemas::create($f)->get('signUp')->field('birthday')->renderAs());
    }
}
