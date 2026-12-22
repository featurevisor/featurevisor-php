<?php

namespace Featurevisor\Schemas\Internal;

use Featurevisor\CompareVersions;
use Featurevisor\Conditions;

/**
 * What each `format` accepts: the text Featurevisor's own operators compare. Any
 * other shape of text is a project's `pattern`.
 *
 * @internal
 */
final class Formats
{
    /** The `format` values this release checks. */
    public const NAMES = ['date-time', 'date', 'semver'];

    /** Whether a value names a format this release reads. */
    public static function knows($format): bool
    {
        return in_array($format, self::NAMES, true);
    }

    /** Whether text meets a format, which any text does for one this release does not read. */
    public static function matches($format, string $text): bool
    {
        switch ($format) {
            case 'date-time':
                return Conditions::getPortableTimestamp($text) !== null;
            case 'date':
                // A day that exists, in the years timestamps cover.
                return strlen($text) === 10 && Conditions::getPortableTimestamp($text.'T00:00:00Z') !== null;
            case 'semver':
                return CompareVersions::isValidVersion($text);
            default:
                return true;
        }
    }
}
