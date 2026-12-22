<?php

namespace Featurevisor\Schemas;

/**
 * What a field's rules say it renders as, as constants for what `renderAs()` answers. The values are the strings
 * JavaScript uses, and `renderAs()` answers null for a field its rules say nothing about.
 */
final class RenderAs
{
    public const TEXT = 'text';
    public const DATE = 'date';
    public const DATE_TIME = 'date-time';
    public const VERSION = 'version';
    public const NUMBER = 'number';
    public const BOOLEAN = 'boolean';
    public const SELECT = 'select';
    public const MULTISELECT = 'multiselect';
    public const OBJECT = 'object';
    public const LIST = 'list';

    private function __construct()
    {
    }
}
