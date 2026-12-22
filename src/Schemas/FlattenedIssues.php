<?php

namespace Featurevisor\Schemas;

use Featurevisor\Schemas\Internal\Paths;

/**
 * Issues' messages grouped by field, in the shape of Zod's flattenError.
 */
final class FlattenedIssues implements \JsonSerializable
{
    /**
     * Messages about the value as a whole.
     *
     * @var array<int, string>
     */
    public array $formErrors;
    /**
     * Messages by field name, such as "email" or "items.0.name".
     *
     * @var array<string, array<int, string>>
     */
    public array $fieldErrors;

    /**
     * @param array<int, string> $formErrors
     * @param array<string, array<int, string>> $fieldErrors
     */
    public function __construct(array $formErrors, array $fieldErrors)
    {
        $this->formErrors = $formErrors;
        $this->fieldErrors = $fieldErrors;
    }

    /**
     * Groups any list of issues, the ones validating gave and those a server adds, such as "That email is
     * registered". An issue is an Issue, or anything with a `path` and a `message`, as an object or an array.
     *
     * @param array<int, Issue|object|array<string, mixed>> $issues
     */
    public static function of(array $issues): self
    {
        $form = [];
        $fields = [];
        foreach ($issues as $issue) {
            $path = is_array($issue) ? ($issue['path'] ?? []) : ($issue->path ?? []);
            $message = (string) (is_array($issue) ? ($issue['message'] ?? '') : ($issue->message ?? ''));
            if ($path === []) {
                $form[] = $message;
            } else {
                $fields[Paths::join($path)][] = $message;
            }
        }
        return new self($form, $fields);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['formErrors' => $this->formErrors, 'fieldErrors' => (object) $this->fieldErrors];
    }
}
