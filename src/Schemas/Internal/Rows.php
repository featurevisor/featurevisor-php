<?php

namespace Featurevisor\Schemas\Internal;

/**
 * A list as form data reads it: its rows by index, then those `[]` or a repeated name add, in the order they were
 * posted. Its rows are numbered from 0 in that order once everything is read, so a form that removed a row reads the
 * rest.
 *
 * @internal
 */
final class Rows
{
    /** @var array<int, mixed> */
    public array $byIndex = [];
    /** @var array<int, mixed> */
    public array $added = [];
}
