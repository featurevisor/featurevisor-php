<?php

namespace Featurevisor\Schemas\Internal;

use Featurevisor\Schemas\MessageInfo;

/**
 * How issues are worded: the form's messages, then the schema's, then the application's, then the default.
 *
 * @internal
 */
final class Messages
{
    private const SEPARATOR = "\x1f";
    private const PLACEHOLDER = '/\{\{|\}\}|\{([^{}]*)\}/';
    private const LIST_PLACEHOLDER = '/\{(?:options|titles)\}/';
    private const TYPE_NAMES = [
        'string' => 'a string', 'integer' => 'an integer', 'number' => 'a number', 'boolean' => 'a boolean',
        'object' => 'an object', 'array' => 'an array', 'primitive' => 'a string, number, boolean or null',
    ];

    /**
     * A form's messages by field path, keyed by message path.
     *
     * @param array<string, array<string, mixed>> $messages
     * @return array<string, array<string, mixed>>
     */
    public static function formMessages(array $messages): array
    {
        $byPath = [];
        foreach ($messages as $field => $codes) {
            $key = implode(self::SEPARATOR, Paths::messagePath((string) $field));
            foreach ((array) $codes as $code => $message) $byPath[$key][(string) $code] = $message;
        }
        return $byPath;
    }

    /** @param array<int, string> $steps */
    private static function navigate(\stdClass $messages, array $steps, int $from): ?\stdClass
    {
        $node = $messages;
        foreach (array_slice($steps, $from) as $step) {
            $node = Values::get($node, $step);
            if (!$node instanceof \stdClass) return null;
        }
        return $node;
    }

    /** @param mixed $value */
    public static function formatParam($value): string
    {
        if (Values::isList($value)) return implode(', ', array_map([self::class, 'formatParam'], $value));
        if (is_string($value)) return $value;
        if ($value === null) return 'null';
        if (is_bool($value)) return $value ? 'true' : 'false';
        if (Values::isNumber($value)) return Values::numberText($value);
        return Values::stringify($value);
    }

    /**
     * Fills {name} from params. Lists are joined with commas, and {{ and }} write braces.
     *
     * @param array<string, mixed> $params
     */
    public static function fill(string $template, array $params): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, static function (array $match) use ($params): string {
            if ($match[0] === '{{') return '{';
            if ($match[0] === '}}') return '}';
            // A name the params lack fills nothing, as undefined does in JavaScript.
            return array_key_exists($match[1], $params) ? self::formatParam($params[$match[1]]) : '';
        }, $template);
    }

    /**
     * A message is text with placeholders, or a callable of the params and the MessageInfo.
     *
     * @param mixed $message
     * @param array<string, mixed> $params
     */
    private static function apply($message, array $params, MessageInfo $info): string
    {
        if (is_string($message)) return self::fill($message, $params);
        return (string) $message($params, $info);
    }

    /** @param array<string, mixed> $params */
    private static function param(array $params, string $name): string
    {
        return array_key_exists($name, $params) ? self::formatParam($params[$name]) : 'undefined';
    }

    /** @param array<int, string|int> $path */
    private static function subject(array $path): string
    {
        return $path === [] ? 'Value' : 'Value at '.Values::quote(Paths::join($path));
    }

    /**
     * The default wording of each issue, in lint's English.
     *
     * @param array<string, mixed> $params
     * @param array<int, string|int> $path
     */
    public static function defaultMessage(string $code, array $params, array $path): string
    {
        $at = self::subject($path);
        switch ($code) {
            case 'type':
                $type = $params['type'] ?? null;
                return $at.' must be '.(is_string($type) && isset(self::TYPE_NAMES[$type]) ? self::TYPE_NAMES[$type] : self::formatParam($type))
                    .' (got '.self::param($params, 'received').').';
            case 'const':
                return $at.' must equal '.Values::stringify($params['const'] ?? null).'.';
            case 'enum':
                $listed = array_key_exists('titles', $params) ? $params['titles'] : ($params['options'] ?? null);
                // An option source's lookup knows no list to name.
                if (!is_array($listed)) return $at.' is not one of its choices.';
                return $at.' must be one of '.implode(', ', array_map(static fn($option): string => is_string($option) ? $option : Values::stringify($option), $listed)).'.';
            case 'minimum':
                return $at.' must be at least '.self::param($params, 'minimum').' (got '.self::param($params, 'value').').';
            case 'maximum':
                return $at.' must be at most '.self::param($params, 'maximum').' (got '.self::param($params, 'value').').';
            case 'minLength':
                return $at.' must be at least '.self::param($params, 'minLength').' characters long (got '.self::param($params, 'length').').';
            case 'maxLength':
                return $at.' must be at most '.self::param($params, 'maxLength').' characters long (got '.self::param($params, 'length').').';
            case 'pattern':
                return $at.' does not match the expected pattern.';
            case 'format':
                return ($params['format'] ?? null) === 'date-time'
                    ? $at.' must be a timestamp such as 2026-01-31T09:00:00Z.'
                    : $at.' must be a version such as 1.2.3.';
            case 'minItems':
                return $at.' must have at least '.self::param($params, 'minItems').' '.(($params['minItems'] ?? null) == 1 ? 'item' : 'items')
                    .' (got '.self::param($params, 'count').').';
            case 'maxItems':
                return $at.' must have at most '.self::param($params, 'maxItems').' '.(($params['maxItems'] ?? null) == 1 ? 'item' : 'items')
                    .' (got '.self::param($params, 'count').').';
            case 'uniqueItems':
                return $at.' must not repeat items (item '.self::param($params, 'index').' repeats an earlier one).';
            case 'required':
                return $at.' is required.';
            case 'additionalProperties':
                return $at.' is not allowed.';
            case 'oneOf':
                return ($params['matches'] ?? null) === 0
                    ? $at.' does not match any of the allowed shapes.'
                    : $at.' must match exactly one of the allowed shapes (matched '.self::param($params, 'matches').').';
            case 'refine':
                return $at.' is not valid.';
            case 'refineError':
                return $at.' could not be checked.';
            case 'schemaNotFound':
                if (array_key_exists('field', $params)) {
                    return 'Field '.Values::stringify($params['field']).' was not found in schema '.Values::stringify($params['schema'] ?? null).'.';
                }
                return 'Schema '.Values::stringify($params['schema'] ?? null).' was not found.';
            default:
                return $at.' is not valid.';
        }
    }

    /** Only text or a function words an issue, so any other message is passed over. */
    private static function isMessage($message): bool
    {
        return is_string($message) || is_callable($message);
    }

    /** @param mixed $message */
    private static function fits($message, bool $listless): bool
    {
        return !$listless || !is_string($message) || preg_match(self::LIST_PLACEHOLDER, $message) !== 1;
    }

    /**
     * The message an issue carries, the first of: a check's own message, the
     * form's for the field, the schema's from the outside in, an issue entry's
     * own, the application's for the code, and the default. A message is for the
     * field it names, never for fields inside it.
     *
     * @param array<string, mixed> $params
     */
    public static function choose(string $code, array $params, Position $at, Sources $sources, ?string $ownMessage = null): string
    {
        if ($ownMessage !== null) return self::fill($ownMessage, $params);
        $lookup = $at->lookup;

        // An option source's enum names no list, so a wording that fills one in is passed over.
        $listless = $code === 'enum' && !array_key_exists('options', $params) && !array_key_exists('titles', $params);
        $form = $sources->form[implode(self::SEPARATOR, $lookup->mpath)][$code] ?? null;
        if (self::isMessage($form) && self::fits($form, $listless)) return self::apply($form, $params, $sources->info);

        foreach ($lookup->scopes as $scope) {
            if ($scope->base > count($lookup->mpath)) continue;
            $template = Values::get(self::navigate($scope->messages, $lookup->mpath, $scope->base), $code);
            if (is_string($template) && self::fits($template, $listless)) return self::fill($template, $params);
        }
        if ($lookup->own !== null && self::fits($lookup->own, $listless)) return self::fill($lookup->own, $params);

        $app = $sources->app[$code] ?? null;
        if (self::isMessage($app) && self::fits($app, $listless)) return self::apply($app, $params, $sources->info);

        return self::defaultMessage($code, $params, $at->path);
    }
}
