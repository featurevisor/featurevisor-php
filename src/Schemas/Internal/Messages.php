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
     * A form's messages by field path, keyed by message path. A key holding a message, text or a callable, is an
     * issue code, and a key holding a map is a field path, so "address.city" written out and address with city
     * inside word the same field, and an item is [] at any index.
     *
     * @param array<string, mixed> $messages
     * @return array<string, array<string, mixed>>
     */
    public static function formMessages(array $messages): array
    {
        $byPath = [];
        self::collect($messages, '', $byPath);
        return $byPath;
    }

    /**
     * @param array<int|string, mixed> $level
     * @param array<string, array<string, mixed>> $byPath
     */
    private static function collect(array $level, string $prefix, array &$byPath, int $depth = 0): void
    {
        if ($depth > 64) return;
        foreach ($level as $key => $value) {
            $key = (string) $key;
            if ($value instanceof \stdClass || (is_array($value) && !is_callable($value))) {
                self::collect((array) $value, $prefix === '' ? $key : $prefix.'.'.$key, $byPath, $depth + 1);
            } else {
                $byPath[implode(self::SEPARATOR, Paths::messagePath($prefix))][$key] = $value;
            }
        }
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
        // Text without braces has nothing to fill.
        if (strpbrk($template, '{}') === false) return $template;
        return (string) preg_replace_callback(self::PLACEHOLDER, static function (array $match) use ($params): string {
            if ($match[0] === '{{') return '{';
            if ($match[0] === '}}') return '}';
            // A name the params lack fills nothing, as undefined does in JavaScript.
            return array_key_exists($match[1], $params) ? self::formatParam($params[$match[1]]) : '';
        }, $template);
    }

    /**
     * A message is text with placeholders, or a callable of the params and the MessageInfo. Null for a
     * callable that answers no text.
     *
     * @param mixed $message
     * @param array<string, mixed> $params
     */
    private static function apply($message, array $params, MessageInfo $info): ?string
    {
        if (is_string($message)) return self::fill($message, $params);
        // A function that answers no text passes to the next message.
        $said = $message($params, $info);
        return is_string($said) ? $said : null;
    }

    private const FORMATS = [
        'date' => 'a date such as 2026-01-31',
        'date-time' => 'a timestamp such as 2026-01-31T09:00:00Z',
        'semver' => 'a version such as 1.2.3',
    ];
    /** What a value of each type is to someone filling in a form. */
    private const KINDS = ['string' => 'text', 'integer' => 'a whole number', 'number' => 'a number', 'boolean' => 'yes or no'];

    /** @param mixed $count */
    private static function characters($count): string
    {
        return $count === 1 || $count === 1.0 ? 'character' : 'characters';
    }

    /** @param mixed $count */
    private static function items($count): string
    {
        return $count === 1 || $count === 1.0 ? 'item' : 'items';
    }

    /**
     * The choices an enum names, or null for none, as for an option source or a list read from a table
     * with no entry: their titles when every one has one, since those are what a person picks from.
     *
     * @param array<string, mixed> $params
     */
    private static function choices(array $params): ?string
    {
        $listed = array_key_exists('titles', $params) ? $params['titles'] : ($params['options'] ?? null);
        if (!is_array($listed) || $listed === []) return null;
        return implode(', ', array_map(static fn($option): string => is_string($option) ? $option : Values::stringify($option), $listed));
    }

    /**
     * The default wording for a field that has a title: what is wrong, in the words of the form it is
     * in. What was found stays in the issue's params, since whoever typed it can see it.
     *
     * @param array<string, mixed> $params
     */
    private static function titledMessage(string $title, string $code, array $params): ?string
    {
        switch ($code) {
            case 'type':
                $type = $params['type'] ?? null;
                return is_string($type) && isset(self::KINDS[$type]) ? $title.' must be '.self::KINDS[$type].'.' : $title.' is not valid.';
            case 'const':
                // A box that has to be ticked.
                return ($params['const'] ?? null) === true ? $title.' is required.' : $title.' must be '.self::formatParam($params['const'] ?? null).'.';
            case 'enum':
                $choices = self::choices($params);
                return $choices !== null ? $title.' must be one of '.$choices.'.' : $title.' is not one of its choices.';
            case 'minimum':
                return $title.' must be at least '.self::param($params, 'minimum').'.';
            case 'maximum':
                return $title.' must be at most '.self::param($params, 'maximum').'.';
            case 'exclusiveMinimum':
                return $title.' must be more than '.self::param($params, 'exclusiveMinimum').'.';
            case 'exclusiveMaximum':
                return $title.' must be less than '.self::param($params, 'exclusiveMaximum').'.';
            case 'multipleOf':
                return $title.' must be a multiple of '.self::param($params, 'multipleOf').'.';
            case 'minLength':
                return $title.' must be at least '.self::param($params, 'minLength').' '.self::characters($params['minLength'] ?? null).' long.';
            case 'maxLength':
                return $title.' must be at most '.self::param($params, 'maxLength').' '.self::characters($params['maxLength'] ?? null).' long.';
            case 'pattern':
                return $title.' is not in the expected format.';
            case 'format':
                $format = $params['format'] ?? null;
                return $title.' must be '.(is_string($format) && isset(self::FORMATS[$format]) ? self::FORMATS[$format] : 'undefined').'.';
            case 'minItems':
                return $title.' must have at least '.self::param($params, 'minItems').' '.self::items($params['minItems'] ?? null).'.';
            case 'maxItems':
                return $title.' must have at most '.self::param($params, 'maxItems').' '.self::items($params['maxItems'] ?? null).'.';
            case 'uniqueItems':
                return $title.' must not have the same item twice.';
            case 'required':
                return $title.' is required.';
            case 'oneOf':
            case 'refine':
                return $title.' is not valid.';
            case 'refineError':
                return $title.' could not be checked.';
            default:
                return null;
        }
    }

    /** @param array<string, mixed> $params */
    private static function param(array $params, string $name): string
    {
        return array_key_exists($name, $params) ? self::formatParam($params[$name]) : 'undefined';
    }

    /** @param array<int, string|int> $path */
    private static function subject(array $path): string
    {
        return $path === [] ? 'Value' : 'Value at '.Values::quote(implode('.', $path));
    }

    /**
     * The default wording of each issue: a titled field's own, or else lint's English, which names the
     * path and what was found for whoever wrote the code.
     *
     * @param array<string, mixed> $params
     */
    public static function defaultMessage(string $code, array $params, Position $position): string
    {
        // A schema's own title names the whole form, not a field in it.
        $title = $params['title'] ?? null;
        if ($title !== null && is_string($title) && $position->lookup->mpath !== []) {
            $titled = self::titledMessage($title, $code, $params);
            if ($titled !== null) return $titled;
        }
        $at = self::subject($position->path);
        switch ($code) {
            case 'type':
                $type = $params['type'] ?? null;
                return $at.' must be '.(is_string($type) && isset(self::TYPE_NAMES[$type]) ? self::TYPE_NAMES[$type] : self::formatParam($type))
                    .' (got '.self::param($params, 'received').').';
            case 'const':
                return $at.' must equal '.Values::stringify($params['const'] ?? null).'.';
            case 'enum':
                $choices = self::choices($params);
                // An option source's lookup knows no list to name.
                return $choices !== null ? $at.' must be one of '.$choices.'.' : $at.' is not one of its choices.';
            case 'minimum':
                return $at.' must be at least '.self::param($params, 'minimum').' (got '.self::param($params, 'value').').';
            case 'maximum':
                return $at.' must be at most '.self::param($params, 'maximum').' (got '.self::param($params, 'value').').';
            case 'exclusiveMinimum':
                return $at.' must be more than '.self::param($params, 'exclusiveMinimum').' (got '.self::param($params, 'value').').';
            case 'exclusiveMaximum':
                return $at.' must be less than '.self::param($params, 'exclusiveMaximum').' (got '.self::param($params, 'value').').';
            case 'multipleOf':
                return $at.' must be a multiple of '.self::param($params, 'multipleOf').' (got '.self::param($params, 'value').').';
            case 'minLength':
                return $at.' must be at least '.self::param($params, 'minLength').' '.self::characters($params['minLength'] ?? null).' long (got '.self::param($params, 'length').').';
            case 'maxLength':
                return $at.' must be at most '.self::param($params, 'maxLength').' '.self::characters($params['maxLength'] ?? null).' long (got '.self::param($params, 'length').').';
            case 'pattern':
                return $at.' does not match the expected pattern.';
            case 'format':
                $format = $params['format'] ?? null;
                return $at.' must be '.(is_string($format) && isset(self::FORMATS[$format]) ? self::FORMATS[$format] : 'undefined').'.';
            case 'minItems':
                return $at.' must have at least '.self::param($params, 'minItems').' '.self::items($params['minItems'] ?? null)
                    .' (got '.self::param($params, 'count').').';
            case 'maxItems':
                return $at.' must have at most '.self::param($params, 'maxItems').' '.self::items($params['maxItems'] ?? null)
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
        if (self::isMessage($form) && self::fits($form, $listless)) {
            $said = self::apply($form, $params, $sources->info);
            if ($said !== null) return $said;
        }

        foreach ($lookup->scopes as $scope) {
            if ($scope->base > count($lookup->mpath)) continue;
            $template = Values::get(self::navigate($scope->messages, $lookup->mpath, $scope->base), $code);
            if (is_string($template) && self::fits($template, $listless)) return self::fill($template, $params);
        }
        if ($lookup->own !== null && self::fits($lookup->own, $listless)) return self::fill($lookup->own, $params);

        $app = $sources->app[$code] ?? null;
        if (self::isMessage($app) && self::fits($app, $listless)) {
            $said = self::apply($app, $params, $sources->info);
            if ($said !== null) return $said;
        }

        return self::defaultMessage($code, $params, $at);
    }
}
