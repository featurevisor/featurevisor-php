<?php

/** Parse native runner arguments without interpreting their contents as shell text. */
function cliOptionTypes(): array {
    return [
        'assertionPattern' => 'string', 'entityType' => 'string', 'context' => 'string',
        'environment' => 'string', 'feature' => 'string', 'keyPattern' => 'string',
        'n' => 'string', 'onlyFailures' => 'boolean', 'quiet' => 'boolean',
        'showDatafile' => 'boolean', 'variable' => 'string', 'variation' => 'boolean',
        'verbose' => 'boolean', 'inflate' => 'string', 'withScopes' => 'boolean',
        'withTags' => 'boolean', 'schemaVersion' => 'string',
        'projectDirectoryPath' => 'string', 'populateUuid' => 'array', 'target' => 'array',
        'set' => 'string', 'json' => 'boolean', 'pretty' => 'boolean', 'case' => 'string',
        'coverage' => 'boolean', 'uncovered' => 'boolean', 'help' => 'boolean',
    ];
}

function canonicalCliOption(string $name): string {
    $name = preg_replace_callback('/-([a-z])/', static fn(array $match): string => strtoupper($match[1]), $name);
    if ($name === 'rootDirectoryPath') return 'projectDirectoryPath';
    return $name === 'h' ? 'help' : $name;
}

function parseCliArguments(array $argv): array {
    $types = cliOptionTypes();
    $values = [];
    foreach ($types as $key => $type) $values[$key] = $type === 'array' ? [] : null;
    $command = null;
    $seen = [];
    for ($index = 1; $index < count($argv); $index++) {
        $argument = $argv[$index];
        if (substr($argument, 0, 1) !== '-') {
            if ($command !== null) throw new InvalidArgumentException('Unexpected argument: '.$argument);
            $command = $argument;
            continue;
        }
        if (!preg_match('/^(--[a-zA-Z][a-zA-Z-]*|-(n|h))(=|$)/', $argument)) {
            throw new InvalidArgumentException('Unknown option: '.$argument);
        }
        $parts = explode('=', ltrim($argument, '-'), 2);
        $key = canonicalCliOption($parts[0]);
        if (!isset($types[$key])) throw new InvalidArgumentException('Unknown option: '.$parts[0]);
        $type = $types[$key];
        if ($type !== 'array' && isset($seen[$key])) {
            throw new InvalidArgumentException('Option supplied more than once: --'.$parts[0]);
        }
        $seen[$key] = true;
        if ($type === 'boolean') {
            $value = $parts[1] ?? null;
            if ($value === null && isset($argv[$index + 1]) && in_array($argv[$index + 1], ['true', 'false'], true)) {
                $value = $argv[++$index];
            }
            if ($value !== null && !in_array($value, ['true', 'false'], true)) {
                throw new InvalidArgumentException('--'.$parts[0].' must be true or false');
            }
            $values[$key] = $value !== 'false';
            continue;
        }
        if (count($parts) === 2) {
            $value = $parts[1];
        } else {
            $value = $argv[$index + 1] ?? null;
            if ($value === null || (substr($value, 0, 1) === '-' && !in_array($key, ['n', 'inflate'], true))) {
                throw new InvalidArgumentException('--'.$parts[0].' requires a value');
            }
            if (substr($value, 0, 2) === '--') throw new InvalidArgumentException('--'.$parts[0].' requires a value');
            $index++;
        }
        if ($value === '' && !in_array($key, ['keyPattern', 'assertionPattern', 'schemaVersion'], true)) {
            throw new InvalidArgumentException('--'.$parts[0].' requires a nonempty value');
        }
        if ($type === 'array') $values[$key][] = $value;
        else $values[$key] = $value;
    }
    $values['0'] = $command;
    $values['targets'] = array_values(array_unique($values['target']));
    unset($values['target']);
    $values['rootDirectoryPath'] = $values['projectDirectoryPath'] ?? getcwd();
    return $values;
}

function parseCliOption(array $argv, string $key) {
    $values = parseCliArguments($argv);
    $key = canonicalCliOption($key);
    return $values[$key === 'target' ? 'targets' : $key] ?? null;
}

function parseCliOptions(array $argv, string $key): array {
    $value = parseCliOption($argv, $key);
    return is_array($value) ? $value : ($value === null ? [] : [$value]);
}

function validateCliArguments(array $options): void {
    if (!in_array($options['0'], ['test', 'benchmark', 'assess-distribution'], true)) {
        throw new InvalidArgumentException('Expected test, benchmark or assess-distribution. Use --help for usage.');
    }
    if ($options['n'] !== null && (filter_var($options['n'], FILTER_VALIDATE_INT) === false || (int) $options['n'] < 1)) {
        throw new InvalidArgumentException('--n must be a positive integer');
    }
    validateInflateOption($options['inflate']);
    if ($options['entityType'] !== null && !in_array($options['entityType'], ['feature', 'segment', 'variable', 'scenario', 'schema'], true)) {
        throw new InvalidArgumentException('--entity-type must be feature, segment, variable, scenario or schema');
    }
    if ($options['context'] !== null) {
        $context = json_decode($options['context'], false, 512, JSON_THROW_ON_ERROR);
        if (!$context instanceof stdClass) throw new InvalidArgumentException('--context must be a JSON object');
    }
}

function printCliHelp(): void {
    echo <<<'HELP'
Usage: featurevisor <test|benchmark|assess-distribution> [options]

Node.js owns project parsing, test expansion and datafile building.
The PHP SDK evaluates the generated inputs.

  --project-directory-path PATH   Project directory (also --root-directory-path)
  --set NAME                     Select one Set
  --target KEY                   Select a Target, repeat for multiple Targets
  --key-pattern PATTERN           Filter test keys
  --assertion-pattern PATTERN     Filter test assertions
  --entity-type TYPE             feature, segment, variable or scenario
  --case ID                      Select an exact expanded test case
  --json --pretty                Test report output
  --coverage --uncovered         Test coverage output
  --only-failures --show-datafile Test diagnostics
  --quiet --verbose              Diagnostic verbosity
  --feature KEY --variable KEY   Evaluation selectors
  --variation                    Select a variation, not a variable
  --environment NAME             Required when environments are configured
  --context JSON                 Context object
  --populate-uuid KEY            Generate a UUID per distribution context attribute, repeatable
  --n N, -n N                    Positive evaluation count (default 1000)
  --inflate N                    Positive datafile inflation factor
  --help, -h                     Show this help

CamelCase option names remain supported. Values accept --name=value or --name value.
Distribution also supports --variation and feature --variable as PHP extensions.

HELP;
}
