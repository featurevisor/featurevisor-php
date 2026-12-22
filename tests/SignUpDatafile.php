<?php

namespace Featurevisor\Tests;

/**
 * The website's `signUp`, whole as Schema mutations "Test the rules" writes it, with the annotations of Schema
 * annotations, as the datafile the CLI builds from it, so the README's examples run against what they say.
 */
final class SignUpDatafile
{
    /** @return array<string, mixed> */
    public static function datafile(string $revision = '1', bool $annotated = false): array
    {
        // The annotations are those of Schema annotations, which the examples that read them add.
        $notes = static fn(array $annotations): array => $annotated ? ['annotations' => $annotations] : [];
        $business = [['input' => 'accountType', 'operator' => 'equals', 'value' => 'business']];
        $taxId = static fn(string $pattern, string $message): array => [
            ['op' => 'set', 'path' => ['properties', 'taxId', 'pattern'], 'value' => $pattern],
            ['op' => 'set', 'path' => ['properties', 'taxId', 'messages'], 'value' => ['pattern' => $message]],
        ];
        return [
            'schemaVersion' => '4', 'revision' => $revision, 'featurevisorVersion' => '4',
            'segments' => [
                'netherlands' => ['conditions' => json_encode([['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl']])],
                'payingAccounts' => ['conditions' => json_encode([['attribute' => 'plan', 'operator' => 'equals', 'value' => 'paid']])],
            ],
            'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => [
                'address' => [
                    'hash' => 'address-1', 'type' => 'object',
                    'properties' => [
                        'country' => ['type' => 'string', 'enum' => ['nl', 'de']],
                        'street' => ['type' => 'string'], 'postcode' => ['type' => 'string'], 'city' => ['type' => 'string'],
                    ],
                    'required' => ['country', 'street', 'postcode', 'city'],
                ] + $notes(['order' => ['country', 'street', 'postcode', 'city']]),
                'signUp' => [
                    'hash' => 'signUp-'.$revision, 'type' => 'object',
                    'properties' => [
                        'email' => ['type' => 'string', 'pattern' => '^[^@\s]+@[^@\s]+$'] + $notes(['title' => 'Email address', 'placeholder' => 'user-1@example.com']),
                        'confirmEmail' => ['type' => 'string'],
                        'displayName' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 40, 'trim' => true] + $notes(['title' => 'Display name', 'examples' => ['Ada', 'Grace Hopper']]),
                        'password' => ['type' => 'string', 'minLength' => 8, 'blank' => 'value'],
                        'country' => ['type' => 'string', 'enum' => ['nl', 'de', 'be']] + $notes([
                            'title' => 'Country', 'default' => 'nl',
                            'options' => [
                                'nl' => ['title' => 'Netherlands', 'flag' => 'nl', 'region' => 'benelux'],
                                'de' => ['title' => 'Germany', 'flag' => 'de', 'region' => 'dach'],
                                'be' => ['title' => 'Belgium', 'hidden' => true],
                            ],
                        ]),
                        'accountType' => ['type' => 'string', 'enum' => ['personal', 'business']],
                        'taxId' => ['type' => 'string', 'excluded' => true],
                        'referredBy' => ['type' => 'string', 'minLength' => 2],
                        'address' => ['schema' => 'address'],
                        'invites' => ['type' => 'array', 'items' => [
                            'type' => 'object',
                            'properties' => ['email' => ['type' => 'string'], 'name' => ['type' => 'string'], 'admin' => ['type' => 'boolean']],
                            'required' => ['email'],
                            'mutations' => [[
                                'key' => 'adminInvite',
                                'conditions' => [['input' => 'admin', 'operator' => 'equals', 'value' => true]],
                                'operations' => [['op' => 'appendUnique', 'path' => ['required'], 'value' => 'name']],
                            ]],
                        ]],
                    ],
                    'required' => ['email', 'confirmEmail', 'displayName', 'country', 'accountType'],
                    'messages' => [
                        'email' => ['required' => 'Tell us your email address', 'pattern' => 'Enter an email such as user-1@example.com'],
                        'displayName' => ['minLength' => 'Use at least {minLength} characters'],
                    ],
                    'mutations' => [
                        [
                            'key' => 'business', 'conditions' => $business,
                            'operations' => [['op' => 'appendUnique', 'path' => ['required'], 'value' => 'taxId'], ['op' => 'set', 'path' => ['properties', 'taxId', 'excluded'], 'value' => false]],
                        ],
                        [
                            'key' => 'dutchBusiness',
                            'conditions' => [...$business, ['input' => 'country', 'operator' => 'equals', 'value' => 'nl']],
                            'operations' => $taxId('^NL[0-9]{9}B[0-9]{2}$', 'Enter a Dutch VAT number'),
                        ],
                        [
                            'key' => 'germanBusiness',
                            'conditions' => [...$business, ['input' => 'country', 'operator' => 'equals', 'value' => 'de']],
                            'operations' => $taxId('^DE[0-9]{9}$', 'Enter a German VAT number'),
                        ],
                        [
                            'key' => 'longerNames', 'conditions' => 'payingAccounts',
                            'operations' => [['op' => 'set', 'path' => ['properties', 'displayName', 'maxLength'], 'value' => 80]],
                        ],
                    ],
                    'issues' => [
                        [
                            'key' => 'emailsDiffer',
                            'conditions' => [['input' => 'confirmEmail', 'operator' => 'notEquals', 'valueFrom' => ['input' => 'email']]],
                            'path' => 'confirmEmail', 'message' => 'The email addresses do not match',
                        ],
                        [
                            'key' => 'nameIsEmail',
                            'conditions' => ['netherlands', ['input' => 'displayName', 'operator' => 'equals', 'valueFrom' => ['input' => 'email']]],
                            'path' => 'displayName', 'message' => 'Choose a name other than your email address',
                        ],
                    ],
                ] + $notes(['title' => 'Create your account', 'order' => ['displayName', 'email', 'country']]),
            ],
        ];
    }
}
