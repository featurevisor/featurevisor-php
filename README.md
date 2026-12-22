# Featurevisor PHP SDK <!-- omit in toc -->

The Featurevisor PHP SDK evaluates flags, variations and variables in PHP applications, from a datafile it holds in memory.

## Table of contents <!-- omit in toc -->

- [Install](#install)
- [Create an instance](#create-an-instance)
- [Context](#context)
- [Check a flag](#check-a-flag)
- [Get a variation](#get-a-variation)
- [Get a variable](#get-a-variable)
  - [Typed methods](#typed-methods)
  - [Composed variables](#composed-variables)
- [Default values](#default-values)
- [Evaluate everything at once](#evaluate-everything-at-once)
  - [Hand results from server to client](#hand-results-from-server-to-client)
- [Sticky values](#sticky-values)
- [Update the datafile](#update-the-datafile)
  - [Merge or replace](#merge-or-replace)
  - [Refresh on an interval](#refresh-on-an-interval)
- [Child instances](#child-instances)
- [Events](#events)
  - [`datafile_set`](#datafile_set)
  - [`context_set`](#context_set)
  - [`sticky_features_set`](#sticky_features_set)
  - [`sticky_variables_set`](#sticky_variables_set)
  - [`error`](#error)
- [Diagnostics](#diagnostics)
  - [Evaluation errors](#evaluation-errors)
- [Evaluation details](#evaluation-details)
  - [Evaluation reasons](#evaluation-reasons)
- [Modules](#modules)
  - [Dependency evaluations](#dependency-evaluations)
  - [Register a module](#register-a-module)
  - [Read the datafile from a module](#read-the-datafile-from-a-module)
- [Schemas](#schemas)
  - [Create a schemas instance](#create-a-schemas-instance)
  - [Validate a value](#validate-a-value)
  - [Read the issues](#read-the-issues)
  - [Get a handle](#get-a-handle)
  - [Read constraints and choices](#read-constraints-and-choices)
  - [Read annotations](#read-annotations)
  - [Start a form](#start-a-form)
  - [Follow the values typed so far](#follow-the-values-typed-so-far)
  - [Leave out what does not apply](#leave-out-what-does-not-apply)
  - [Show what is left](#show-what-is-left)
  - [Validate again at the right time](#validate-again-at-the-right-time)
  - [Choose the messages](#choose-the-messages)
  - [Check in code](#check-in-code)
  - [Options from your application](#options-from-your-application)
  - [Read form data](#read-form-data)
  - [Validate on the server](#validate-on-the-server)
  - [Listen for changes](#listen-for-changes)
  - [Values in other shapes](#values-in-other-shapes)
  - [Patterns](#patterns)
  - [When validation fails closed](#when-validation-fails-closed)
- [Close](#close)
- [OpenFeature](#openfeature)
  - [Installation](#installation)
  - [Provider setup](#provider-setup)
  - [Flag key mapping](#flag-key-mapping)
  - [Context mapping](#context-mapping)
  - [Resolution details](#resolution-details)
  - [Tracking](#tracking)
  - [Using an existing Featurevisor instance](#using-an-existing-featurevisor-instance)
- [CLI usage](#cli-usage)
  - [Test](#test)
  - [Benchmark](#benchmark)
  - [Assess distribution](#assess-distribution)
- [GitHub repositories](#github-repositories)
- [Development of this package](#development-of-this-package)
  - [Setting up](#setting-up)
  - [Running tests](#running-tests)
  - [Releasing](#releasing)
- [License](#license)

<!-- FEATUREVISOR_DOCS_BEGIN -->

## Install

```bash
composer require featurevisor/featurevisor-php:^4.0
```

The SDK supports PHP 8.0 and later. Upgrading an existing application? Follow the [PHP migration guide](https://featurevisor.com/docs/migrations/v4/php/).

## Create an instance

Fetch a [datafile](https://featurevisor.com/docs/building-datafiles/) and create an instance with it:

```php
<?php

use Featurevisor\Featurevisor;

require 'vendor/autoload.php';

$datafileUrl = "https://cdn.example.com/featurevisor-all.json";

$datafileContent = @file_get_contents($datafileUrl);
if ($datafileContent === false) {
  throw new RuntimeException("Could not load datafile: " . $datafileUrl);
}

// Validate JSON before initialization, keeping the original string for the SDK.
json_decode($datafileContent, false, 512, JSON_THROW_ON_ERROR);

$f = Featurevisor::createFeaturevisor([
  "datafile" => $datafileContent
]);
try {
  echo $f->isEnabled("checkout", ["userId" => "user-4"]) ? "true\n" : "false\n";
} finally {
  $f->close();
}
```

This example closes the instance at once. In a long running worker, keep it for every evaluation and close it at shutdown. `datafile` takes a JSON string, or the array `json_decode` returns with `true`. Every option is optional, so an instance can start without a datafile and [receive one later](#update-the-datafile):

| Option                              | Sets                             |
| ----------------------------------- | -------------------------------- |
| `datafile`                          | The datafile to evaluate         |
| `context`                           | The [instance context](#context) |
| `stickyFeatures`, `stickyVariables` | [Sticky values](#sticky-values)  |
| `logLevel`, `onDiagnostic`          | [Diagnostics](#diagnostics)      |
| `modules`                           | [Modules](#modules)              |

Create one instance and reuse it, per request or for the life of a worker, as in Octane, RoadRunner or FrankenPHP. On a server that handles many users in one process, give each request a [child instance](#child-instances).

## Context

Context is a plain array of [attribute](https://featurevisor.com/docs/attributes/) values. The instance keeps a context of its own, and each evaluation can add to it.

Set it when creating the instance:

```php
$f = Featurevisor::createFeaturevisor([
  "datafile" => $datafileContent,
  "context" => [
    "country" => "nl",
  ],
]);
```

Add to it later with `setContext`, or replace it by passing `true` as the second argument:

```php
$f->setContext([
  "userId" => "user-4",
]);

$f->setContext(
  [
    "userId" => "user-2",
    "country" => "nl",
  ],
  true,
);
```

Context passed to an evaluation is merged over the instance context for that call only:

```php
$context = [
  "userId" => "user-4",
  "country" => "nl",
];

$f->isEnabled("checkout", $context);
```

`getContext()` returns the instance context, and `getContext(["country" => "de"])` shows it merged with extra values without storing them.

Dates compare as portable timestamp strings or `DateTimeInterface` values, by their instant, truncated to milliseconds. Offsets stay within 14 hours and years within 1 and 9999.

## Check a flag

`isEnabled` reads a [flag](https://featurevisor.com/docs/flags/). Dutch users have the new `checkout`:

```php
$context = [
  "userId" => "user-4",
  "country" => "nl",
];

if ($f->isEnabled("checkout", $context)) {
  // show the new checkout
}
```

## Get a variation

`getVariation` returns the [variation](https://featurevisor.com/docs/variations/) of a feature, or `null` if the feature is disabled or has none:

```php
$variation = $f->getVariation("pricing", $context);

if ($variation === "treatment") {
  // show the new pricing
}
```

For `user-4` it returns `"control"`, and for `user-2` it returns `"treatment"`.

## Get a variable

`getVariable` reads a [feature variable](https://featurevisor.com/docs/variables/#feature-variables) with a feature key and a variable key. For `user-4`, the `netherlands` rule sets the buy button's label to `"Nu kopen"`:

```php
$label = $f->getVariable("buyButton", "label", $context);
```

With a context as its second argument, it reads a [global variable](https://featurevisor.com/docs/variables/#global-variables) instead. `supportEmail` returns `"support-nl@example.com"` for `user-4`:

```php
$email = $f->getVariable("supportEmail", $context);
```

A string second argument means a feature variable, and an array means context for a global variable. The typed methods below follow the same rule.

Arrays are values in PHP, so a returned array is yours to change. Objects inside it may be shared with the datafile, so copy one before changing it, and never change a datafile after passing it to the instance.

### Typed methods

Each typed method returns `null` when the value has a different type, and never converts it. `getVariableInteger` returns `null` for the string `"1"`, and `getVariableBoolean` returns `null` for `"true"`.

`getVariableNumber` reads a variable of [type `number`](https://featurevisor.com/docs/variables/#number), and also `double` in datafiles built before v4.

| Method               | Returns              |
| -------------------- | -------------------- |
| `getVariableBoolean` | `bool`               |
| `getVariableString`  | `string`             |
| `getVariableInteger` | `int`                |
| `getVariableNumber`  | `int` or `float`     |
| `getVariableArray`   | A list               |
| `getVariableObject`  | An associative array |
| `getVariableJSON`    | Any JSON value       |

```php
$settings = $f->getVariableObject("checkoutSettings", $context);
// ["currency" => "EUR", "paymentMethods" => ["card"]]
```

### Composed variables

Read a [composed global variable](https://featurevisor.com/docs/variables/#compose-values) like any other global variable. For a string `compose` alias, choose the getter for the source's type, such as `getVariableString` for an alias of `supportEmail`. It returns what the source's own getter returns, including decoded JSON and `null`, with no wrapper.

A composition is evaluated in this order:

1. A sticky value for the whole variable, which skips everything after it.
2. Root `conditions`. When they miss, no source is read and no override runs. The result is `disabledValue` when supplied, otherwise `null`, with reason `conditions_unmet`.
3. The sources, with their own sticky values, the context and modules taking part as usual.
4. The [overrides](https://featurevisor.com/docs/variables/#override-composed-values), which run as they do for any global variable.

Compositions have no `defaultValue` or `useDefaultWhenDisabled`. With no override match, the reason is `variable_composed`, and a match reports `variable_override_rule`, with `variableOverridePaths` listing every override that changed the value. Cycles, and chains of more than 256 dependencies, fail the whole evaluation.

## Default values

Pass `defaultVariationValue` or `defaultVariableValue` in the options for when an evaluation produces no value, such as a feature missing from the datafile:

```php
$label = $f->getVariable(
  "buyButton",
  "label",
  $context,
  ["defaultVariableValue" => "Buy"],
);
```

A default counts as given whenever the key is present, so `""`, `0`, `false` and `null` are all valid defaults.

A failed variation or variable returns the call's default whatever failed: a module's `beforeEvaluation` or `afterEvaluation`, the evaluation or its dependencies, a global variable's included. The detailed evaluation carries it too, with reason `error`, so `evaluateVariation`, `evaluateVariable`, the getters and observers agree. Without a default, a failed read returns `null`. A failed flag is `false`.

## Evaluate everything at once

`getFeatureEvaluations` evaluates every loaded feature, or only the keys you pass:

```php
$f->getFeatureEvaluations($context, ["checkout", "pricing", "buyButton"]);
// [
//   "checkout" => ["enabled" => true],
//   "pricing" => ["enabled" => true, "variation" => "control"],
//   "buyButton" => [
//     "enabled" => true,
//     "variation" => "treatment",
//     "variables" => ["label" => "Nu kopen", "colour" => "#2563eb"],
//   ],
// ]
```

`getVariableEvaluations` does the same for global variables:

```php
$f->getVariableEvaluations($context, ["supportEmail", "checkoutSettings"]);
```

To see what is loaded without evaluating anything:

- `getFeatureKeys()` lists every feature in the datafile, enabled or not.
- `getVariableKeys()` lists global variables, and `getVariableKeys("buyButton")` lists that feature's variables.
- `hasVariations("pricing")` is `true` when a feature has variations, and `false` for an unknown feature.

### Hand results from server to client

Both results have the shape [sticky values](#sticky-values) take. A server can evaluate once per request and pass the results to the browser, so the first render matches what the server saw. The JavaScript SDK's [sticky values](https://featurevisor.com/docs/sdks/javascript/#hand-results-from-server-to-client) read them there.

## Sticky values

Sticky values take precedence over the datafile. Use them to keep a user's result fixed, to answer before a datafile has loaded, or in unit tests:

```php
$f = Featurevisor::createFeaturevisor([
  "stickyFeatures" => [
    "checkout" => ["enabled" => true],
    "pricing" => [
      "enabled" => true,
      "variation" => "treatment",
    ],
  ],
  "stickyVariables" => [
    "supportEmail" => "support@example.com",
  ],
]);
```

A sticky feature can also set `variables`. Change sticky values later with `setStickyFeatures` and `setStickyVariables`. Both merge by default, and replace the whole map when the second argument is `true`:

```php
$f->setStickyFeatures(
  [
    "checkout" => ["enabled" => false],
  ],
  true,
);
```

## Update the datafile

`setDatafile` gives the instance a newer datafile, as a JSON string or a decoded array:

```php
$f->setDatafile($datafileContent);
```

It returns `true` when the datafile is accepted, even if nothing changed, and `false` when it is rejected or the instance is closed. A rejected datafile leaves the previous one in place and is reported through [diagnostics](#diagnostics).

### Merge or replace

By default, the new datafile is merged into the current one:

- Its features, segments and global variables replace those with the same keys.
- Definitions it does not contain are kept.
- Its `revision` and `schemaVersion` are taken.

Pass `true` to replace the current datafile entirely. Do this when refreshing a complete datafile, so definitions removed from it do not linger:

```php
$f->setDatafile($datafileContent, true);
```

Merging is what lets one instance hold datafiles for several [targets](https://featurevisor.com/docs/targets/), loaded as each part of the application needs them. See [Loading datafiles on demand](https://featurevisor.com/docs/use-cases/on-demand-datafiles/).

### Refresh on an interval

A request that builds its own instance reads the datafile each time, so cache it, such as in APCu for a few minutes. A long running worker refreshes in place, from its event loop or a timer:

```php
function refreshDatafile(Featurevisor $f, string $datafileUrl): void
{
  $datafileContent = @file_get_contents($datafileUrl);
  if ($datafileContent !== false) {
    $f->setDatafile($datafileContent, true);
  }
}
```

A failed fetch keeps the previous datafile. `setDatafile` does not throw for an invalid datafile, it reports it through diagnostics. Each accepted update emits [`datafile_set`](#datafile-set).

## Child instances

A worker that handles many users gives each request a child with its own context:

```php
$child = $f->spawn([
  "userId" => "user-4",
  "country" => "nl",
]);

$child->isEnabled("checkout");
```

- The child copies the parent's context keys when it is spawned, and its own values win. Keys the parent adds later still reach it.
- Sticky values are not inherited. Pass `["stickyFeatures" => ...]` as the second argument when the child needs some.
- A child has the parent's evaluation methods, plus `getContext`, `setContext`, `setStickyFeatures`, `setStickyVariables`, `on` and `close`.
- `close()` removes the child's listeners, including the ones it registered on its parent.

## Events

`on` subscribes to an event and returns a function that unsubscribes.

### `datafile_set`

Emitted for every accepted datafile:

```php
$unsubscribe = $f->on("datafile_set", function (array $event) {
  $revision = $event["revision"];
  $previousRevision = $event["previousRevision"];
  $revisionChanged = $event["revisionChanged"];
  $replaced = $event["replaced"];
  $features = $event["features"];
  $variables = $event["variables"];
  $segments = $event["segments"];

  // evaluate the listed features and variables again
});

$unsubscribe();
```

`replaced` says whether the datafile replaced the previous one or merged into it. `features` and `variables` list the keys whose results may have changed: those added, updated or removed, and those that depend on them through conditions, segments and composition sources, however indirectly. Evaluate those again and you have everything that changed.

`segments` lists the segments whose definitions were added, changed or, on a replace, removed. If a new datafile has the `netherlands` segment take Belgium too, `segments` is `["netherlands"]`, and `features` and `variables` include `checkout` and `supportEmail`, whose conditions read it. The first datafile lists every feature, global variable and segment. `sections` lists the changed entries of each [datafile section](#read-the-datafile-from-a-module), such as `schemas`.

### `context_set`

Emitted by `setContext`:

```php
$f->on("context_set", function (array $event) {
  $context = $event["context"]; // the new instance context
  $keys = $event["keys"]; // the top level keys whose values changed
});
```

`keys` compares values, so a key set again to the value it already holds is not listed. Starting from the instance context `["userId" => "user-4", "country" => "nl"]`:

```php
$f->setContext([
  "country" => "de",
]);
// keys: ["country"]

$f->setContext([
  "country" => "de",
  "plan" => "paid",
]);
// keys: ["plan"]

$f->setContext([
  "userId" => "user-4",
  "country" => "de",
], true);
// keys: ["plan"]
```

A replace also lists the keys it removed, as `plan` above. Arrays compare item by item, lists in order and other arrays by key, and numbers by value, so `30` and `30.0` are the same while `true` and `1` are not. An object given again as the same instance counts as changed, since it may have been changed in place.

### `sticky_features_set`

Emitted by `setStickyFeatures`, with `features`, every feature that had a sticky value before the call or has one after it, and `replaced`:

```php
$f->on("sticky_features_set", function (array $event) {
  $features = $event["features"];
});
```

### `sticky_variables_set`

Emitted by `setStickyVariables`, with `variables` and `replaced`:

```php
$f->on("sticky_variables_set", function (array $event) {
  $variables = $event["variables"];
});
```

### `error`

Emitted for every diagnostic at `error`:

```php
$f->on("error", function (array $event) {
  error_log($event["diagnostic"]["message"]);
});
```

## Diagnostics

The SDK reports what happens during evaluation as diagnostics, at one of five levels: `fatal`, `error`, `warn`, `info` and `debug`. By default, those at `info` and above go to the console with a `[Featurevisor]` prefix.

`debug` shows how each value was evaluated, which helps when a result surprises you. Set the level when creating the instance, or later:

```php
$f = Featurevisor::createFeaturevisor([
  "logLevel" => "debug",
]);

$f->setLogLevel("warn");
```

The PHP SDK does not report `condition_read_missing`, the optional `debug` diagnostic for a comparison that [reads its other side](https://featurevisor.com/docs/conditions/#compare-with-another-value) and finds nothing on one side.

To send diagnostics somewhere other than the console, pass a handler:

```php
$f = Featurevisor::createFeaturevisor([
  "onDiagnostic" => function (array $diagnostic) {
    // send $diagnostic["level"], ["code"], ["message"] and ["details"] to your observability system
  },
]);
```

Every diagnostic has `level`, `code`, `message` and a `details` array. Values about an evaluation, such as `featureKey`, `variableKey`, `reason` and `evaluation`, are in `details`. `module`, `moduleName` and `originalError` say where an error came from, when known. A handler that throws stops neither other handlers nor evaluations.

### Evaluation errors

`conditions_parse_error` is an `error` diagnostic for malformed stringified conditions. It fires once per selector per datafile load, on first read for v4 datafiles and during `setDatafile` for v3 datafiles. Its `details` contain `conditions` with the raw string, `entityType` and `entityKey`.

Replacing an entity, either in a full replacement or a partial merge, allows its diagnostic to fire again. Retained entities do not repeat it.

The whole malformed selector evaluates to `false`, even under `not`, while other entities keep working and `setDatafile` returns `true` for an otherwise valid datafile. A malformed root gate is unmet and reports `conditions_unmet`.

`condition_unsupported` is a `warn` diagnostic for conditions written for a newer release than the SDK, such as an operator or a `valueFrom` source it does not know. Its `details` contain `entityType`, `entityKey`, `construct`, naming what the SDK did not know, and the datafile's `featurevisorVersion`. It fires once per definition and datafile, and a package's conditions, such as a schema's, report it too, once per entry, set of readers and construct. The SDK remembers 4096 of those reports and then starts over, so conditions a package makes up at run time cannot grow its memory, and a construct may report once more after that. The whole conditions block that holds the construct evaluates to `false`, even under `not`, as a parse failure does. Upgrade the SDK, or keep the construct out of the datafile with [`engines`](https://featurevisor.com/docs/targets/#applications-on-older-sdks) on its target.

A comparison written wrongly, such as one with no `operator`, a group whose value is not a list, or a negative number or a fraction in a variable's `path`, does not match and never fails the evaluation: the next rule is tried, and `not` around it matches.

Dependency cycles fail the whole evaluation with reason `error`. SDK evaluation errors return the ordinary false or `null` result, and other entities keep working.

## Evaluation details

The `evaluate` methods return how a value was reached, not only the value:

```php
$f->evaluateFlag("checkout", $context);
$f->evaluateVariation("pricing", $context);
$f->evaluateVariable("buyButton", "label", $context);
$f->evaluateVariable("supportEmail", $context);
```

For `user-4`, `evaluateFlag` returns:

```php
[
  "type" => "flag",
  "key" => "checkout",
  "featureKey" => "checkout",
  "reason" => "rule",
  "bucketKey" => "user-4.checkout",
  "bucketValue" => 89312,
  "ruleKey" => "netherlands",
  "enabled" => true,
]
```

Every evaluation has a `type`, a `key` and a `reason`. `key` names the datafile entry it read: the feature's key for flags, variations and a feature's variables, the feature a module's `beforeEvaluation` redirected to, and a global variable's own key. Others appear when they apply:

- `featureKey`, absent for global variables, so check for it before using it
- `bucketKey` and `bucketValue`, from 0 to 100,000, and the `ruleKey` that matched
- `enabled`, `variation` and `variationValue`
- `variableKey`, `variableValue`, `variableSchema` and `variable`, the global variable's definition
- `variableOverrideKey` and `variableOverrideIndex` when a keyed override matched, and `variableOverridePath` for a nested one
- `variableOverridePaths`, every override path matched in order, for [accumulating overrides](https://featurevisor.com/docs/mutations/#accumulate-overrides). The singular fields describe the last match
- `conditions` when a [root gate](https://featurevisor.com/docs/conditions/) stopped the evaluation
- `error` when evaluation failed

### Evaluation reasons

[Test specs](https://featurevisor.com/docs/testing/) can assert them.

| Reason                        | Meaning                                                                          |
| ----------------------------- | -------------------------------------------------------------------------------- |
| `feature_not_found`           | The feature is not in the datafile                                               |
| `disabled`                    | The feature is disabled                                                          |
| `no_variations`               | A variation was requested from a feature without variations                      |
| `variation_disabled`          | A disabled feature returned its `disabledVariationValue`                         |
| `variable_not_found`          | The feature variable or global variable is not in the datafile                   |
| `variable_default`            | The variable returned its default value                                          |
| `variable_composed`           | A global variable read its composition sources with no override match            |
| `variable_disabled`           | A disabled feature returned the variable's disabled value                        |
| `variable_override_variation` | A feature variable override matched inside a variation                           |
| `variable_override_rule`      | A feature variable override or global variable override matched                  |
| `conditions_unmet`            | Root conditions did not match. See `conditions`                                  |
| `no_match`                    | No rule, allocation or variation matched, or the bucket fell outside the rollout |
| `forced`                      | A `force` entry supplied the result                                              |
| `sticky`                      | A sticky value supplied the result                                               |
| `rule`                        | A matching rule supplied the result                                              |
| `allocated`                   | Bucketing allocated the result                                                   |
| `error`                       | Evaluation failed. See `error`                                                   |

## Modules

A module hooks into evaluation. It can change the context before an evaluation, change the result after it, or decide how users are bucketed. Every part is optional:

```php
$auditModule = [
  "name" => "audit",

  "setup" => function (array $api) {
    $api["onDiagnostic"](function (array $diagnostic) {
      // diagnostics at this module's own level
    });
    $api["reportDiagnostic"]([
      "level" => "info",
      "code" => "module_ready",
      "message" => "Ready for revision " . $api["getRevision"](),
    ]);
  },

  "beforeEvaluation" => function (array $options): array {
    // type, featureKey, variableKey and context
    $options["context"]["plan"] = "paid";
    return $options;
  },

  "afterEvaluation" => function (array $evaluation, array $options): array {
    // change the result by returning a new one
    return $evaluation;
  },

  "observeEvaluation" => function (array $evaluation, array $options): void {
    // $options["source"] is "application", "dependency" or "bulk"
    // $options["context"] is the context after every beforeEvaluation
  },

  "bucketKey" => fn (array $options): string => $options["bucketKey"],

  // between 0 and 100,000
  "bucketValue" => fn (array $options): int => $options["bucketValue"],

  "close" => function () {
    // clean up when the instance closes
  },
];
```

Every evaluation runs four phases once each: `beforeEvaluation`, the evaluation, `afterEvaluation` and `observeEvaluation`, every module in registration order. They run for flags, variations, both kinds of variable and a package's answers, such as a [schema](#schemas) validation, with `type` `schema` and the schema's `key` instead of a `featureKey`. Check `type` before reading the keys. A variable evaluation without a `featureKey` is a global one.

- `beforeEvaluation` returns the options, changed or not, with a new `context` to change the context. One that throws, or returns anything but an array, fails the evaluation, and none of the phase's changes apply.
- `afterEvaluation` returns the evaluation, changed or not, and runs only for an evaluation that completes. One that failed in any phase skips it. One that failed while evaluating, such as when a `bucketKey` hook throws, keeps the call's default value. One that failed in a module or on a dependency cycle keeps no default, so `getVariation` and `getVariable` return null and `isEnabled` false, as in JavaScript. A module that throws, or returns anything but an array, fails the evaluation.
- `observeEvaluation` sees every evaluation the caller gets, errors included, once each, after `afterEvaluation` and after the evaluation's dependency reads have ended. What it returns is ignored. One that throws changes nothing and is reported as `module_observer_error` at `error`, once per module and datafile, while the modules after it still observe. `$options["source"]` is `dependency` when another evaluation asked for it, `bulk` for the reads `getFeatureEvaluations` and `getVariableEvaluations` make, a child's included, and `application` otherwise, a getter an observer or a module calls during a bulk read included.

Each phase uses the module membership at its start, and the bucket key and bucket value phases each use their own. Adding or removing a module during a phase does not change the iteration already in progress. A module is an array, so hooks added to it after it was added never run.

Anything a module throws in any phase fails the evaluation, an `Error` included, and none passes through.

If `setup` throws, the module is not registered. The SDK removes the diagnostic subscriptions it made, reports `module_setup_error`, and calls its `close` if it has one.

### Dependency evaluations

[Conditions](https://featurevisor.com/docs/conditions/) and [composition members](https://featurevisor.com/docs/variables/#compose-values) are evaluated through modules too. Their options include `dependencyOf`, naming the requesting evaluation by `type`, `featureKey` and `variableKey`. `dependencyPurpose` is `"condition"` for an eligibility check and `"composition"` for a consumed member value. Direct calls have neither.

When tracking consumed evaluations, skip eligibility checks, not every read with `dependencyOf`, since a variation read through a composition can be an experiment exposure. Within one call, repeated reads with the same inputs, purpose and requester are memoized, so callbacks can run fewer times than there are reads, and a dependency is observed once for each evaluation that reads it. Return the same result for the same input during one evaluation, and pass values that change through the context. A context holding more than 10,000 values, or an object other than a `stdClass`, a date or an enum case, is not memoized, so its dependencies are evaluated and observed each time they are read. The same holds when the datafile, the context or the sticky values change while a read is evaluated, from a callback such as a module's. The answers are always right.

### Register a module

Pass modules when creating the instance, or add them later:

```php
$f = Featurevisor::createFeaturevisor([
  "modules" => [$auditModule],
]);

$remove = $f->addModule($trackingModule);

// later
$remove();
$f->removeModule("audit");
```

### Read the datafile from a module

A package, such as [schemas](#schemas), reads the datafile through the API `setup` receives:

- `$api["getGeneration"]()` counts what evaluations read: the number grows with every new datafile, context, sticky value and module, before any listener hears of the change. A package that keeps what it worked out keeps this number beside it, and works it out again once the number is another.
- `$api["getEntry"]($section, $key)` returns an entry of a section, a top level key besides Featurevisor's own whose value is an object, such as `schemas`. `$api["getEntryKeys"]($section)` lists a section's keys.
- `$api["matchConditions"]($conditions, $context, $options)` answers the package's own conditions with the instance's engine, segments and feature leaves included. Its `readers` answer leaves only the package knows, such as `input`, returning `Featurevisor\Conditions::missingValue()` for no value. [`valueFrom`](https://featurevisor.com/docs/conditions/#compare-with-another-value) reads either side from them, `["input" => "email"]`, or from the context and variables as any comparison does, so an attribute compares with a field, and a field with a global variable. `$options["type"]`, the module's name when left out, and `$options["key"]` name the entry in [`dependencyOf`](#dependency-evaluations), and are the `entityType` and `entityKey` of its `condition_unsupported`. A condition that cannot be answered does not match and reports `condition_match_error` or `evaluation_error`, and one the SDK does not know reports `condition_unsupported`.
- `$api["evaluate"](["type" => ..., "key" => ..., "context" => ...], $callback)` answers for the package's own entry through every phase, as a getter evaluates a flag. Every module's `beforeEvaluation` runs first, with `type` and `key` naming the entry, and the conditions the callback answers with `$scope->matchConditions($conditions, $readers)` read the context the modules leave, in one dependency session. The callback answers `["reason" => ..., "details" => ...]`, and the evaluation, `["type" => ..., "key" => ..., "reason" => ..., "details" => ...]`, goes through `afterEvaluation` and `observeEvaluation` and is returned. A module's exception, the callback's own, or a condition that cannot be answered, such as one reading a dependency cycle, answers `reason` `error` with the `error` and one `evaluation_error`. Once a condition has failed, every later one throws the same error, so the callback cannot answer in part. To fail, throw: a callback answering `error`, or no reason, fails too.
- `$api["read"]($request, $callback)` reads for the entry without answering, such as a field's description: `beforeEvaluation` and the scope as `evaluate` has them, and the callback's result returned as it is. `afterEvaluation` and `observeEvaluation` do not run, and a condition that cannot be answered fails only itself, with an `evaluation_error`. It was named `evaluate` before the evaluation contract, so a package written for that `evaluate` moves to `read`.

Feature and variable leaves reach modules as dependencies, with `dependencyOf` naming the package's entry. A module with no evaluation callbacks, such as a package's, costs evaluations nothing.

## Schemas

Schemas validate data against the [schemas](https://featurevisor.com/docs/schemas/#validate-application-data) your datafiles deliver, with the instance you already have, and the same rules, messages and conditions as `@featurevisor/schemas` in JavaScript.

Schemas are experimental, so their API may change in a minor release, as in JavaScript. [What stays the same](https://featurevisor.com/docs/schemas/#what-stays-the-same) lists what only a major release changes.

The examples validate `signUp` as [Test the rules](https://featurevisor.com/docs/schemas/mutations/#test-the-rules) shows it whole. It words a few issues itself and gives no field a title. Where an example reads annotations or choices, it adds those of [Schema annotations](https://featurevisor.com/docs/schemas/annotations/), and says so.

Some members are this SDK's own conveniences, which JavaScript does not have: `$issue->field()`, `$result->flattened()`, `$constraints->attributes()`, `$option->title` and `$info->read($path)`. They are named where they appear.

### Create a schemas instance

The schemas package ships inside this package, under `Featurevisor\Schemas`, so there is nothing else to install. Create it from the SDK instance. Call it `$s`, as the SDK instance is `$f`:

```php
use Featurevisor\Schemas\Schemas;

$s = Schemas::create($f);
```

It holds no copy of the schemas. Every call reads the datafile `$f` has now, so a [new datafile](#update-the-datafile) applies at the next validation. Validate once `$f` has its datafile, as you would evaluate flags. Compiled schemas are kept until a datafile changes them, and compiling evaluates no code built from text. A worker can keep one instance for its life.

Create it from the SDK instance itself, and pass a child's context to validate instead of a child, since a child has a context of its own.

### Validate a value

```php
$value = [
  "email" => "user-1@example.com",
  "confirmEmail" => "user-1@example.com",
  "displayName" => "A",
  "country" => "nl",
  "accountType" => "personal",
];

$result = $s->validate("signUp", $value);

if (!$result->isValid()) {
  // show $result->issues beside the form's fields
} else {
  // send or store $result->value
}
```

- `$s->validate($key, $value)` returns a `SchemaResult` with its `issues` and, when there are none, its `value`: what was checked. It never coerces, fills defaults or strips keys the schema allows. `json_encode($result)` gives Standard Schema's one shape, `{"value": ...}` when it passes and `{"issues": [...]}` when it fails, and nothing else.
- `value` is [what was checked](https://featurevisor.com/docs/schemas/#send-what-was-checked), the value as the rules [read it](https://featurevisor.com/docs/schemas/#read-what-people-enter): without what is empty or left out, and with text trimmed. A value they read as it is comes back as you gave it, an object from your request included. One they change comes back as arrays and lists, and the value you gave never changes.
- `$s->isValid($key, $value)` returns a boolean, where you need no value back.
- `$s->parse($key, $value)` returns that same `value`, or throws `Featurevisor\Schemas\SchemaException`, for a controller or a script that wants a value or a stop.
- All three take `array $context = []` as a third argument, merged over the instance's, for the [conditions](https://featurevisor.com/docs/schemas/mutations/#read-the-context) a schema's rules read.
- A validation runs as the schema's own evaluation, through every [module](#modules) phase, with `type` `schema` and the schema's `key`. Context a module adds reaches every condition, as it does for flags. Its `reason` is `valid`, `invalid` or `schema_not_found`, and its `details` hold `valid`, the schema's `hash` and each issue by its `path`, `code` and `mutation`, never a value or a message. The validation follows what `afterEvaluation` returns: `valid` passes the value, and `error`, or another reason with no issue to show, fails it closed with one `refineError`. A condition that cannot be answered, such as one reading a dependency cycle, fails the value closed too. Describing a field, its constraints and choices, is a read that nothing observes.
- `$s->keys()` lists the schemas the datafile has, in name order by Unicode code point, and `$s->has($key)` says whether it has one.

A key the datafile does not have [fails closed](https://featurevisor.com/docs/schemas/#when-validation-fails-closed): every value fails, with one `schemaNotFound` issue, and a `schema_not_found` [diagnostic](#diagnostics) at `warn`, once per key. A target that forgot to deliver a schema is noticed rather than letting everything through. A field that a schema in the datafile lacks reports only its `schemaNotFound` issue.

A `SchemaException` has the schema's key from `getSchema()`, its issues from `getIssues()`, and `getFlattened()`, the issues by field, so one handler answers every bad request:

```php
use Featurevisor\Schemas\SchemaException;

Route::post("/sign-up", function (Request $request) use ($s) {
  try {
    $value = $s->parse("signUp", $request->all());
  } catch (SchemaException $error) {
    return response()->json($error->getFlattened(), 400);
  }

  return createAccount($value);
});
```

### Read the issues

Every issue has a `message`, a `path` of object keys and list indices, the `code` of the rule that failed, its `params` and the `schema` validated. `json_encode` writes one as JavaScript does, with `mutation` left out when no mutation named it:

```json
{
  "message": "Use at least 2 characters",
  "path": ["displayName"],
  "code": "minLength",
  "params": { "minLength": 2, "length": 1 },
  "schema": "signUp"
}
```

`$issue->field()` is this SDK's own convenience: the path as a form names a field, such as `items.0.name`.

Validation reports every issue it finds, so a form can mark every field at once. This message is the schema's own, from its [messages](https://featurevisor.com/docs/schemas/#word-the-issues). An issue the schema does not word has a default message in English. It names the path and what it found, such as `Value at "displayName" must be at most 40 characters long (got 41).`, or the field's [title](https://featurevisor.com/docs/schemas/annotations/#title-the-fields) where it has one, `Display name must be at most 40 characters long.`, with the title in `params["title"]` too. An issue whose rule a [mutation](https://featurevisor.com/docs/schemas/mutations/) set names that in `mutation`.

| Code                                   | Raised when                                                                          | Params                                                                                                           |
| -------------------------------------- | ------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------- |
| `type`                                 | The value has another type                                                           | `type`, `received`                                                                                               |
| `const`, `enum`                        | The value is not one allowed                                                         | `const`, or `options` and `titles`, or `optionSource`                                                            |
| `minimum`, `maximum`                   | A number is out of range                                                             | The limit and `value`                                                                                            |
| `exclusiveMinimum`, `exclusiveMaximum` | A number is at or past a limit it must stay within                                   | The limit and `value`                                                                                            |
| `multipleOf`                           | An integer is not a whole multiple                                                   | `multipleOf` and `value`                                                                                         |
| `minLength`, `maxLength`               | A string is too short or too long                                                    | The limit and `length`                                                                                           |
| `pattern`, `format`                    | A string has the wrong shape                                                         | `pattern` or `format`                                                                                            |
| `minItems`, `maxItems`                 | A list has too few or too many items                                                 | The limit and `count`                                                                                            |
| `uniqueItems`                          | A list repeats an item                                                               | `index` of the first repeat                                                                                      |
| `required`, `additionalProperties`     | A key is missing, or there is one it does not allow                                  | `key`, and `dependentOn`, the key that [brings it](https://featurevisor.com/docs/schemas/#require-keys-together) |
| `oneOf`                                | No branch matches, or more than one does                                             | `matches`                                                                                                        |
| `refine`                               | An `issues` entry matches, or a [check in code](#check-in-code) fails                | `refine`, the entry's key, and the entry's own `params`                                                          |
| `refineError`                          | A check in code throws, a limit has no value, or the schema itself cannot be applied | `refine`, for a check in code                                                                                    |
| `schemaNotFound`                       | The datafile has no such schema or field                                             | `schema`, and `field`                                                                                            |

The three formats are `date`, such as `2026-12-24`, `date-time` and `semver`. Any other shape of text, such as an email address, is a `pattern`. An issue about a value of an open object, worded under `"*"`, carries the value's key in `params["key"]`, so `{key} is too long` names it. A key an open object requires is worded by its own key in `messages` and its values by `"*"`, alike in the whole value and in a field's handle, and a form's messages win. A `required` issue's path is the missing key's, and an `additionalProperties` issue's is the extra key's, so a form shows both beside the field they are about.

The codes are constants too, such as `IssueCode::MIN_LENGTH` and `IssueCode::REQUIRED`, which are the strings above, so a `match` on `$issue->code` has no typo to make.

`$result->flattened()` groups the messages by field, in the shape of Zod's `flattenError`, for showing them without a form library. It serializes to JSON as `formErrors` and `fieldErrors`, and `getFlattened()` on a `SchemaException` does the same, for an error response:

```php
$result->flattened();
// {
//   "formErrors": [],
//   "fieldErrors": {
//     "displayName": ["Use at least 2 characters"]
//   }
// }
```

Validation promises no order. `Schemas::orderIssues` sorts issues as people read the form, by a handle's fields in their [order](#read-annotations), for a summary at the top or for focusing the first field with one:

```php
$signUp = $s->get("signUp");

$first = Schemas::orderIssues($result->issues, $signUp)[0] ?? null;
```

Both take any issue with a `path`, as an object or as an array, so one your server answers with, under a code of its own, goes beside its field like the rest. `SchemaIssue::of($path, $code, $message)` builds one, with empty `params` and `schema`, and `Schemas::flattenIssues($issues)` flattens any list of them:

```php
use Featurevisor\Schemas\SchemaIssue;

$taken = SchemaIssue::of(["email"], "taken", "That email is registered");
$all = Schemas::orderIssues([...$result->issues, $taken], $signUp);

return response()->json(Schemas::flattenIssues($all), 422);
```

Give `orderIssues` the handle `withInput` makes for the value when mutations bring some of the fields.

### Get a handle

A handle is one schema as an object your code holds: it validates, and describes the schema's fields, constraints, choices and annotations for a form. `$s->get($key)` gives one:

```php
$signUp = $s->get("signUp");
```

A handle is stable and reads the current datafile whenever it is used. A handle per call is fine too, since the schema's compiled rules are shared, and keeping one for the life of the application costs nothing.

| Member                                          | What it is                                                                                                            |
| ----------------------------------------------- | --------------------------------------------------------------------------------------------------------------------- |
| `validate`, `isValid`, `parse`                  | As on `$s`, without the key                                                                                           |
| `field($path)`                                  | The handle of one field, such as `field("displayName")`                                                               |
| `fields()`                                      | An object's fields' handles, in [order](#read-annotations), each with its `name()`                                    |
| `constraints()`, `fieldConstraints()`           | HTML validation attributes, `fieldConstraints()` by field path on an object, [below](#read-constraints-and-choices)   |
| `options()`, `fieldOptions()`, `option($value)` | Its choices, `fieldOptions()` by field path on an object, and one choice by value                                     |
| `renderAs()`                                    | What its rules say the field renders as, such as `"select"`                                                           |
| `annotations()`                                 | Its [annotations](#read-annotations)                                                                                  |
| `startingValues($saved, $context)`              | The values [a form starts with](#start-a-form)                                                                        |
| `fromFormData($data)`                           | A value read from [form data](#read-form-data)                                                                        |
| `withInput($input, $context)`                   | The same handle with an [input](#follow-the-values-typed-so-far), such as the values typed so far                     |
| `excluded()`                                    | Whether the field [does not apply](#leave-out-what-does-not-apply) now                                                |
| `payload()`                                     | With an input, that input [as the rules read it](#leave-out-what-does-not-apply)                                      |
| `progress()`                                    | The fields required now, and those [without a value](#show-what-is-left)                                              |
| `reads()`                                       | The fields its rules' conditions read, and on the schema's handle those its checks and option sources name in `reads` |
| `dependents($path)`                             | The fields to [validate again](#validate-again-at-the-right-time) when one changes                                    |
| `version()`                                     | Text that changes when the same value could [validate otherwise](#validate-again-at-the-right-time)                   |
| `subscribe($listener)`                          | A call when `version()` [changes](#listen-for-changes)                                                                |
| `hash()`                                        | Text the build writes, which changes with the schema or what its conditions read                                      |
| `key()`, `path()`, `name()`                     | The schema's key, and the field's path and own name                                                                   |

`field` takes a field name as form libraries write it: `address.city`, `items.0.name` or `items[0].name`, and `items[].name` for every item alike, or a row's index as a whole number, `$items->field(1)`. A key a path would read otherwise, one with a dot or a bracket, an empty one, `*` or digits, is written quoted, `labels["member.joined"]`, everywhere a path is written: a handle's `path()`, an issue's `field()`, the keys of `flattened()`, `reads()`, `dependents()`, `progress()`, constraints and messages. The reader takes such a key back, escaped quotes and a `]` inside the quotes included. It follows references, and goes into a nullable object and the [branches one field tells apart](https://featurevisor.com/docs/schemas/#tell-objects-apart). It stops at any other `oneOf`. A field's handle from a view, whose path names one place in the view's input, also runs the `issues` entries of the objects above it that are about the field, judged on the view's whole input with the given value in its place, so passwords that differ are reported by the confirmation field alone. Their paths start at the field, as its own do. A field's handle outside a view runs only its own node's entries, and a handle outside a view applies the mutations whose conditions read no input, answered with the instance's context. A field's handle reports issues with paths relative to the field, and a path the schema lacks fails closed with `schemaNotFound`.

Form libraries validate an empty field by passing no value, and PHP has none apart from `null`. So a field's handle reads `null` as the rules read it, as missing, as [Count an empty input as missing](https://featurevisor.com/docs/schemas/#count-an-empty-input-as-missing) says, unless the field says `blank: value`. `$signUp->field("taxId")->validate(null)` passes, `$signUp->field("displayName")->validate(null)` reports `required`, since `signUp` requires a display name, and `$signUp->field("password")->validate(null)` reports `type`, since its `blank: value` keeps null as a value, which is not text.

`required` holds for every key it lists, whether or not `properties` names it, so an object with only `additionalProperties`, or with no `properties` at all, still reports each missing key.

Before the datafile has arrived, or when its target does not deliver the schema, `hash()` is `null`, so a form can wait for it. Otherwise it is the hash the build wrote for the schema.

### Read constraints and choices

`constraints()` are named after HTML attributes, so they fit an input:

```php
$signUp->fieldConstraints();
// [
//   "email" => required,
//   "confirmEmail" => required,
//   "displayName" => required, minLength 2, maxLength 40,
//   "password" => minLength 8,
//   "country" => required,
//   "accountType" => required,
//   "taxId" => none,
//   "referredBy" => minLength 2,
//   "invites" => multiple,
// ]

$constraints = $signUp->field("displayName")->constraints();
$constraints->required;  // true
$constraints->minLength; // 2
$constraints->maxLength; // 40

$constraints->attributes();
// ["required" => true, "minlength" => 2, "maxlength" => 40], for a template
```

`attributes()` is this SDK's own convenience. `json_encode($constraints)` gives JavaScript's `FieldConstraints`, with what is unset left out:

```json
{ "required": true, "minLength": 2, "maxLength": 40 }
```

- `required`, when the key is required, so an input left empty fails
- `minLength` and `maxLength`, from the same rules on a string
- `min` and `max`, from a number's limits, so an `integer` with `exclusiveMinimum` of 0 has a `min` of 1
- `step`, for an `integer`: its `multipleOf`, or 1. A `number` has none, and a number input without one refuses `1.2`, so write `step="any"` before the attributes
- `multiple`, for a list, such as a multiple select, with its `minItems` and `maxItems` when the rules have them

An input left empty fails only some fields. A nullable field reads it as `null`, an unchecked box as `false` and a list with nothing chosen as `[]`, so those leave `required` out. `pattern` is left out too, since browsers compile patterns their own way, and validation still checks it.

`options()` lists a field's choices in the order of its rules, each with what its [annotations](https://featurevisor.com/docs/schemas/annotations/#label-the-choices) say, and `option($value)` finds one, for showing a value saved earlier. With the choices that [Give choices their own fields](https://featurevisor.com/docs/schemas/annotations/#give-choices-their-own-fields) gives `country`:

```php
$country = $signUp->field("country");

$country->options();
// [
//   a SchemaOption with value "nl", title "Netherlands", flag "nl" and region "benelux",
//   a SchemaOption with value "de", title "Germany", flag "de" and region "dach",
//   a SchemaOption with value "be", title "Belgium" and hidden true,
// ]

$country->option("nl")->title; // "Netherlands"
$country->option("fr");        // null
```

A field without choices has none, and a schema the datafile lacks has no constraints and no choices, so a form renders before its datafile arrives.

`renderAs()` answers the switch every generic form writes, from the field's rules alone. The answers are the constants of `RenderAs`:

| `renderAs()`                | From                                              |
| --------------------------- | ------------------------------------------------- |
| `"text"` (`RenderAs::TEXT`) | `type: string`, or a nullable one                 |
| `"date"`, `"date-time"`     | A string with that `format`                       |
| `"version"`                 | A string with `format: semver`                    |
| `"number"`                  | `type: integer` or `type: number`                 |
| `"boolean"`                 | `type: boolean`, or `const: true`                 |
| `"select"`                  | Any other `enum`, `const` or `oneOf` of constants |
| `"multiselect"`             | A list whose items are choices                    |
| `"object"`, `"list"`        | An object, or any other list                      |

Any other `oneOf` has no `renderAs()`, and the handle answers `null`. Your own annotation, such as `input: select`, still wins over it.

### Read annotations

A handle's `annotations()` are its node's own, and `fields()` gives an object's fields in their `order`. With the annotations of [Schema annotations](https://featurevisor.com/docs/schemas/annotations/):

```php
$signUp->annotations()["title"];                       // "Create your account"
$signUp->field("email")->annotations()["placeholder"]; // "user-1@example.com"
$signUp->field("country")->annotations()["default"];   // "nl"

array_map(fn ($field) => $field->path(), $signUp->fields());
// ["displayName", "email", "country", "accountType", "address", ...]
```

The three fields `order` lists come first. Fields it leaves out follow in name order, by Unicode code point, as in every SDK.

Each field from `fields()` is the handle `field` gives, with its own `name()` and its `path()`, the name form libraries and issues use. An object field's `fields()` follow its own [`order`](https://featurevisor.com/docs/schemas/annotations/#order-nested-fields), a referenced schema's included, and a handle from `withInput` follows the mutations that [change it](https://featurevisor.com/docs/schemas/annotations/#change-the-order-by-condition). A field or schema the datafile lacks has no annotations. [Schema annotations](https://featurevisor.com/docs/schemas/annotations/) writes them.

### Start a form

`startingValues()` gives the values a form starts with, each field's [`default`](https://featurevisor.com/docs/schemas/annotations/#start-a-field-with-a-value), and `startingValues($saved)` puts a saved record's own values over them:

```php
$signUp->startingValues();
// ["country" => "nl"]

$signUp->startingValues(["id" => 7, "displayName" => "Ada", "accountType" => null]);
// ["displayName" => "Ada", "country" => "nl"]
```

- A key the schema does not have is left out, such as the record's `id`, since it would fail the whole form.
- A field saved as `null` starts empty, never from its default, so nobody's cleared answer comes back. No record, `null` and an empty array all start from the defaults, since PHP cannot tell a record that was never saved from one saved as `null`.
- A default follows the [mutations](https://featurevisor.com/docs/schemas/mutations/) that match, in the context and for the values the form starts with. Pass an array of context second for another context.
- `$signUp->field("invites[]")->startingValues()` is what a new row of a list starts with.

It checks nothing and changes nothing you give it. Before the datafile has arrived it gives an empty object.

### Follow the values typed so far

Without an input, a handle's constraints and choices apply only the mutations whose conditions read none, answered with the instance's context. `withInput($input)` gives the same handle with an input, such as a form's values, and the [mutations](https://featurevisor.com/docs/schemas/mutations/) that match it applied. A tax ID then shows as required once a business account is chosen, before anything is sent:

```php
$values = [
  "accountType" => "business",
  "country" => "nl",
];

$signUp->field("taxId")->constraints()->required;                     // false
$signUp->withInput($values)->field("taxId")->constraints()->required; // true
```

`withInput` on a field of a view keeps the view's whole input and replaces only that field's value, so the mutations around it still see the rest. Every member follows the input, at every depth: `constraints()`, `options()`, `renderAs()`, `annotations()`, `fields()` and `field()`. Make one where you render rather than keeping one. A view follows the instance's context too, so after `$f->setContext(["plan" => "paid"])` its constraints give the display name `maxLength` 80, from the `longerNames` mutation. `reads()` lists the fields that the conditions of a handle's mutations and issues read, so a form can render again only when one of them changes. For `signUp`, that is `["accountType", "country", "confirmEmail", "email", "displayName", "invites[].admin"]`.

### Leave out what does not apply

A field the schema [excludes](https://featurevisor.com/docs/schemas/#leave-out-what-does-not-apply) stays in `fields()`, so your form chooses whether to hide it or keep its place. `excluded()` says which, and `payload()` is the input as the rules read it. `signUp` leaves the tax ID out of a personal account:

```php
$view = $signUp->withInput([
  "email" => "user-1@example.com",
  "displayName" => "Ada",
  "accountType" => "personal",
  "taxId" => "NL123456789B01",
]);

$view->field("taxId")->excluded(); // true

$view->payload();
// ["email" => "user-1@example.com", "displayName" => "Ada", "accountType" => "personal"]
```

`payload()` also leaves out what is empty and trims what the schema trims, and the fields of a variant the input has not chosen. It validates nothing, so it suits a draft. Outside a view it is `null`.

To send or store a value, use what `validate` or `parse` returns, which leaves out the same and passed every rule, as [Send what was checked](https://featurevisor.com/docs/schemas/#send-what-was-checked) explains. Nothing checks an excluded field, and a request can hold anything in one, so never store the request itself.

### Show what is left

`progress()` lists every field required now, and those of them without a value, for "2 of 6 filled" or a list of what is missing. It follows the values, inside the objects and rows they hold, and validates nothing:

```php
$progress = $signUp->withInput(["accountType" => "business", "displayName" => "Ada"])->progress();

$progress->required;
// ["email", "confirmEmail", "displayName", "country", "accountType", "taxId"]

$progress->missing;
// ["email", "confirmEmail", "country", "taxId"]
```

`progress()` counts the fields that take a value, never an object: a required object's own required fields count, whether it holds a value yet or not. An empty list is missing, and so is a value that is no longer one of the field's choices. Fields come in the order the rules ask for them, then by name, since no SDK can promise the order a datafile's maps were written in.

### Validate again at the right time

One field's change can make another wrong. `dependents($path)` gives the fields to validate again when a field changes, whether or not the rules that read it match now, so a form checks those and no others:

```php
$signUp->dependents("accountType");     // ["taxId"]
$signUp->dependents("email");           // ["confirmEmail", "displayName"]
$signUp->dependents("invites.2.admin"); // ["invites.2.name"]
```

What a [check in code](#check-in-code) or an [option source](#options-from-your-application) says it reads is in `reads()` too, and the field it checks is one of their dependents. So a city looked up by country is looked up again when the country changes.

`dependents()` keeps one promise: validate the field that changed and those it names, and every issue is right again. Some of the names can surprise:

| When this changes                    | This is a dependent                           | Why                                                 |
| ------------------------------------ | --------------------------------------------- | --------------------------------------------------- |
| `lines.0.qty`                        | The field of a check that reads `lines`       | What is inside a list or a group is part of it      |
| `other.city`                         | A field required while `other` exists         | Filling in the city makes the group exist           |
| `address.city`, in an optional group | `address.zip`, which the group requires       | A group nobody filled in requires nothing           |
| `tags.0`                             | `tags`, when its items may not repeat         | The list holds that issue, not the item             |
| `country`, which sets postcode rules | The field of a check that reads the postcode  | A check waits while a field it reads is malformed   |
| `invites.0.email`                    | `invites[].email`, checked for a unique email | A check's field keeps its `[]`, for every other row |
| Any field                            | `""`, when a check has no path                | It judges the whole value                           |

It names what reads the field itself first, then what reads the groups around it, the nearest first, then what reads the fields inside it, and last the fields of checks in code. It leaves out the fields at or inside the one that changed, since validating it covers them.

The rules can change while a worker or a form is open too. `version()` changes when the same value could validate otherwise: with a datafile that changes the schema, and with the context or the sticky values its rules read, such as a limit your application fetched late. It is the schema's hash and a digest of those answers, so a context change that changes none of them, such as a locale nothing reads, keeps it, and it holds no attribute's value in clear:

```php
$before = $signUp->version();

$f->setDatafile($newDatafile);

$signUp->version() === $before; // false, when the new datafile changes the schema
```

`hash()` is the hash the build wrote for the schema, or `null` for one the datafile lacks.

### Choose the messages

`messages` on `Schemas::create` words every schema's issues, per code, as a template or a function of the params:

```php
$s = Schemas::create($f, messages: [
  "required" => "This field is required",
  "maxLength" => fn (array $params) => "{$params['length']} of {$params['maxLength']} characters",
]);
```

`messages` on `$s->get` words one form, in the shape a schema's [messages](https://featurevisor.com/docs/schemas/#word-the-issues) take. A handle with these is a new one each time, so keep it:

```php
$leaderboardSignUp = $s->get("signUp", messages: [
  "displayName" => [
    "maxLength" => "Names on the leaderboard fit {maxLength} characters",
  ],
]);
```

A key that holds a map is a field's path, as [`field`](#get-a-handle) reads one, so `"address.city" => ["required" => "Which city?"]` words the same field as `"address" => ["city" => ["required" => "Which city?"]]`, and an item is `[]` at any index. A key that holds a message is an issue code.

For each issue, the first of these that words it wins:

1. A check in code's own message, then the form's.
2. The schema's own, and then the `message` of its [issues](https://featurevisor.com/docs/schemas/#issues) entry.
3. The application's, from `messages` on `Schemas::create`.
4. The default, in English.

`translate` on `Schemas::create` gets each issue, with the message chosen and a `MessageInfo` that holds the context, and returns what the issue says, or `null` to keep it.

With translations, `messages` holds keys, such as `errors.required`, and `translate` turns each into text:

```php
$s = Schemas::create(
  $f,
  messages: [
    "required" => "errors.required",
    "pattern" => "errors.pattern",
  ],
  translate: fn ($issue, $info) => __($issue->message, [...$issue->params, "locale" => $info->context()["locale"] ?? "en"]),
);
```

`__` is your translation function. A project writes every message as text or every one as a key, and the last step, `translate`, hands a key on unchanged. A key reaches `translate` as written, since the package fills a message's `{placeholders}` and changes nothing else. Titles and choices' titles can be keys too, which your components translate as they render them. An issue's `params["title"]` and `params["titles"]` hold them as written, so translate those keys before a message names them.

### Check in code

Some checks need your application, such as whether a display name is taken. Give them to a handle in `refine`, each a `Refinement` with a `key` and a `check`, and the `path` it checks, a `message` and `reads` as it needs them:

```php
use Featurevisor\Schemas\Refinement;

$signUp = $s->get("signUp", refine: [
  new Refinement(
    key: "nameAvailable",
    path: "displayName",
    check: fn ($displayName, $info) => !User::where("display_name", $displayName)->exists(),
    message: "That display name is taken",
  ),
]);

$result = $signUp->validate($value);
```

- `check` gets the value at its path, and a `CheckInfo` with the whole `input` and the `context`, where `$info->read("country")` reads another field, which is this SDK's own convenience. It returns `true` when the value passes, and `false` or `["params" => [...]]` when it fails, whose params join the issue's and fill its message, such as `["params" => ["slug" => $slug]]` for `That {slug} is taken`, never over `refine` or `title`. Both values are as the rules [read them](https://featurevisor.com/docs/schemas/#read-what-people-enter), so a check never sees an empty or excluded field.
- In a field's handle, `check` gets the field's value as its input, where a handle from a view at the root gets the whole input with the field's value in its place.
- It runs after the schema's rules, and only when nothing at or inside its path has an issue already, so a name that is too short never reaches your database.
- Without a `path`, the check gets the whole value, and runs only when the value has no issue at all. `reads` names other fields whose issues hold it back too, such as `items` for a check of an order's total.
- Its issue has code `refine` and `params["refine"]` `"nameAvailable"`, with the field's title. A check that throws gives `refineError`, and validation fails closed, with one `schema_check_error` [diagnostic](#schema-diagnostics) that carries the error.
- Checks run in order, synchronously, so `isValid` and `parse` behave as `validate` does. The checks that reach one place run in the order given, lookups first, and stop at the first that fails, so a typo the first finds never reaches the service the second asks.
- Its issue has the title of its field, one a mutation adds included, and an item without a title takes its list's.
- A field's handle runs a check with `reads` only when every field it reads is inside that field, since the handle holds nothing else. A check of `emergencyContacts` that reads `emergencyContacts[].primary` runs on `$signUp->field("emergencyContacts")`. On the handle of one row, `[]` names the other rows, so it does not. A check that reads another field runs on the schema's handle, and on a field's handle from [`withInput`](#follow-the-values-typed-so-far), which holds the whole input.
- A check runs only for a field the value's rules have now, so none runs in a variant the context does not offer. One that reads its own field across rows, such as a unique email, lists the other rows' fields among each row's `dependents()`.
- `params` that are not JSON values, such as a `DateTime` or a closure, fail the check closed with `schema_check_error`, as a check that throws does. An error thrown while its issue is worded reaches you.

A check runs once for every row or value its path reaches, one after another, so a list of 1,000 rows calls it 1,000 times. A check that calls a service can keep its answers by value. On a server, give the same key its own `check`, such as a database lookup, so its issue matches the browser's.

### Options from your application

Some lists only your application can answer for, such as cities for a `city` field. Give a handle an `OptionSource` in `optionSources`, with a `key`, a `path`, and a `search`, a `lookup` or both:

```php
use Featurevisor\Schemas\OptionSource;

$cities = new OptionSource(
  key: "cities",
  path: "city",
  search: fn ($query, $info) => City::where("country", $info->read("country"))->search($query)->pluck("name")->all(),
  lookup: fn ($city, $info) => City::where("country", $info->read("country"))->firstWhere("name", $city)?->only("title"),
  reads: ["country"],
  message: "Choose a city from the list",
);

$signUp = $s->get("signUp", optionSources: [$cities]);
$city = $signUp->withInput(["country" => "nl"])->field("city");

$city->search("am");
// [Amsterdam, Amersfoort], each a SchemaOption

$city->lookup("Utrecht");
// a SchemaOption with the value and title "Utrecht"
```

- `search` returns choices shaped like `options()`, or values alone. A handle's `search` passes it the values given to `withInput`, so the cities follow the country. `canSearch()` says whether a field has a source that searches.
- `lookup` returns the choice for a value, `true` when it carries nothing more, or `null` when there is none. A handle's `lookup($value)` returns the schema's own choice first, then the source's, for showing a value saved earlier.
- Validation runs `lookup` as a [check in code](#check-in-code): after the schema's rules, only for a value that is there, and not while a field `reads` names has an issue. A value it cannot find has code `enum` and `params["optionSource"]` `"cities"`, worded by `message`, and otherwise `Value at "city" is not one of its choices.` A lookup that throws gives `refineError` and `schema_check_error`, as a check does.

A field whose schema lists its own choices validates against them first, so a lookup only sees a value they allow. On a server, give the same key a `lookup` against your database, so its issue matches the browser's.

### Read form data

A form posted to a server arrives as text. Validation never coerces, so read it by the schema's types first. `fromFormData` takes the shape you have: the raw body of the request, the array your framework hands over, or a list of pairs.

```php
$value = $signUp->fromFormData(file_get_contents("php://input"));
$result = $signUp->validate($value);
```

PHP changes the names of a form before your code sees them. `$_POST` turns `address.city` into `address_city` and `items[0][name]` into nested arrays, so a name no longer reads as it was posted. The raw body keeps every name as the browser wrote it, and `fromFormData` reads them in the order they came, as `URLSearchParams` does: a plus is a space, a bad escape stays as written, bytes that are not UTF-8 read as U+FFFD, and an empty pair names no field. The other two shapes are:

```php
// The array a framework hands over, such as $_POST or $request->all()
$signUp->fromFormData(["displayName" => "Ada", "accountType" => "personal"]);

// A list of [name, value] pairs, for names that come from somewhere else
$signUp->fromFormData([["displayName", "Ada"], ["accountType", "personal"]]);
// ["displayName" => "Ada", "accountType" => "personal"]
```

In the array, a name that holds a list of texts is a name given several times, and a map inside it is names under it, so `["address" => ["city" => "Delft"]]` is `address.city`. Anything else throws an `InvalidArgumentException`. A body in `multipart/form-data` has no urlencoded form to read, so pass its fields as pairs.

| Form data                                                    | Value                                                         |
| ------------------------------------------------------------ | ------------------------------------------------------------- |
| Names such as `address.city` or `items.0.name`               | Nested arrays and lists                                       |
| `items[1][name]`, as PHP forms write them                    | The same, read from the raw body                              |
| A name given several times, or `tags[]`                      | A list, for a list field                                      |
| An empty string                                              | Missing, or `null` for a nullable field that is no list       |
| An `integer` field                                           | The number its sign and digits spell, or the text             |
| A `number` field                                             | The number its decimal, point and exponent spell, or the text |
| A number too large to hold, such as an ID                    | The text, which the field's type refuses                      |
| `on` or `true` in a `boolean` field                          | `true`                                                        |
| `false`, or a box left unchecked                             | `false`, as a checkbox sends nothing                          |
| A name the schema does not describe                          | Left out, such as a submit button's                           |
| A required list with nothing chosen                          | `[]`, as a multiple select sends nothing                      |
| A row of objects with every input empty                      | An empty row, so every row posted stays                       |
| An empty item named by its index in a list of values         | An empty string, so it keeps its place                        |
| A name with a `__proto__`, `prototype` or `constructor` step | Left out                                                      |
| A file                                                       | Not read, since a body has no files                           |

Only a box reads unticked as `false`: `type: boolean` or a choice of one boolean such as `const: true`. A choice of both `true` and `false` is a yes or no question that renders as `select`, and stays missing when nobody answers it. Each row and each value of an open object is read under the mutations its own value brings, a field several variants share is read by the variant the value chooses, and the keys of an object that allows any value are read as text. Unchecked boxes and empty required lists read this way at every depth, inside a required object no input names too. An optional object no input names stays absent, whatever it requires, as a form that never opened it leaves it. So a form that sends nothing for the `notifications` of [Rendering forms](https://featurevisor.com/docs/use-cases/rendering-forms/#add-a-group-and-a-list) has no `notifications`, and one that ticks a box in it reads the other as `false`. An optional object that holds no value once read is not there at all, in `validate`, `payload()` and form data alike, and `startingValues()` never starts an object its parent does not require from defaults alone. A saved optional object that holds no value at all, such as `{}`, starts as nothing saved, and one that holds only an excluded field's value keeps it. An empty PHP array is a list, so pass `new \stdClass()` for an empty saved object. Text a field cannot take, such as `yes` for a boolean, stays text, and validation reports its `type`. A list's rows come in index order and are numbered from 0, so a form that removed a row reads the rest in order, and no index is left out: rows are never more than the names posted. `55.000` or `1e3` in an `integer` field stays text, which its type refuses, and a key quoted in brackets, such as `labels["member.joined"]`, is one key, as `field` reads it. A name has at most 256 steps.

In a schema with mutations, `fromFormData` also reads again under a view of what it read, until two readings agree, so the fields a mutation brings for the context or for what was posted are read, such as a variant for business accounts. Give it the request's context second, `$handle->fromFormData($body, ["accountType" => "business"])`, for what the context brings, as `validate` takes one.

### Validate on the server

`parse` answers a request with a value or a `SchemaException`, whose `getFlattened()` gives the issues by field, as [Validate a value](#validate-a-value) shows. A form post reads the raw body first, and answers with what was checked:

```php
Route::post("/sign-up", function (Request $request) use ($signUp) {
  $result = $signUp->validate($signUp->fromFormData($request->getContent()));

  if (!$result->isValid()) {
    return response()->json($result->flattened(), 422);
  }

  return createAccount($result->value);
});
```

A rule changed in your project reaches the browser and the server at their next datafile, so the two never disagree. A schema whose conditions read who is asking, such as `longerNames` reading `plan`, needs the request's context. Pass it as the third argument of `parse` or `validate`:

```php
$value = $s->parse("signUp", $request->all(), ["plan" => $request->user()->plan]);
```

A worker serves one request at a time, so a context given to a call belongs to that call alone.

### Listen for changes

`subscribe` calls back when the handle's `version()` changes, and returns a function that stops it. That is a new datafile that changes the schema, through a schema it references too, and a change to the context or the sticky values that its rules read, such as a deposit limit, while one nothing reads, such as a locale, is not heard. So does a change to a segment, flag or global variable its conditions read, such as `payingAccounts` or `strictNames`, since a schema's [`hash()`](#get-a-handle) covers them:

```php
$stop = $s->get("signUp")->field("country")->subscribe(fn () => renderChoices());
```

A datafile that changes none of these calls nothing. `$s->close()` stops every listener the instance started and removes its module from the Featurevisor instance.

JavaScript also has `formAction`, which answers a form posted to a server action, and generated types per schema. Neither has a counterpart in this SDK.

### Values in other shapes

A value can be arrays, objects with public properties, `JsonSerializable` objects and backed enums, read as `json_encode` writes them, and a `Traversable` such as an `ArrayObject`, read as the array of what it yields. Any other object, such as a closure or one with private properties only, is refused by `type`. A list is an array, and any other PHP array an object. An empty array is an empty object where a schema wants one, since PHP decodes `{}` as `[]` with arrays, and that holds for [starting values](#start-a-form) and [form data](#read-form-data) too. `const` and `enum` compare an empty array as an empty list, so pass `new \stdClass()` for an empty object they list. What the package hands back, such as `$result->value`, `payload()`, `startingValues()` and `fromFormData()`, is arrays and lists, with an object an array would turn into a list, an empty one or one whose keys count from 0, kept as a `stdClass`, so `json_encode` writes `{}` or `{"0": ...}` for it. `startingValues()` of a schema the datafile lacks is that empty object too.

PHP cannot tell some things apart, so the package reads them as `json_encode` would write them:

- An array whose keys are `0`, `1`, `2` and so on in order is a list, so `["0" => "a"]` is the list `["a"]`, never an object with the key `0`.
- A decimal, a money or a date object is read through `JsonSerializable` when it has it, and otherwise as an object of its public properties. Pass the number or the text itself where a rule is about one.
- A struct or a plain object is its public properties. A backed enum is its value.
- A key that starts with NUL cannot be a PHP property, so it is kept under a name that starts with the control character SOH and then the key. No schema has such a key, so it is reported as one the schema does not allow.
- Text that is not UTF-8 counts each invalid byte as one character and matches no pattern. It never throws. Form data replaces each invalid sequence with U+FFFD, as `URLSearchParams` does in JavaScript, so what it reads can always be written as JSON.
- Numbers compare as doubles, so a number too large for a double is infinite and fails `type`, and two integers a double cannot tell apart are the same.

### Patterns

Schema patterns are JavaScript regular expressions with the `u` flag, and they mean the same here: `^` and `$` are the start and end of the value, `\s` is JavaScript's whitespace, and `.` reads an emoji as one character, as lengths do. A pattern that does not compile with `u`, such as `[a-z\_]`, fails every value with one `schema_pattern_unsupported` diagnostic.

### When validation fails closed

A value is never let through for a rule the package cannot judge. These fail the values they apply to closed, with the issue [Read the issues](#read-the-issues) lists for each:

- A mutation whose operations cannot be applied, or whose path reaches nothing, such as a `set` under a field that is not there, an `append` to a list that is not there or a `remove` past a list's end, fails the value with `refineError`. A `set` may add a key to an object or an item at a list's end, and operations apply in order, each against the rules as the earlier ones left them.
- A mutation or an `issues` entry whose conditions use a construct this SDK does not know, such as an operator from a newer release, fails the node with `refineError` and one `schema_keyword_unsupported` diagnostic whose details say `keyword` is `conditions` and name the `construct`, rather than not matching.
- A `type` the package does not know fails every value with a `type` issue.
- A schema that uses a keyword, a `format` or a read this release does not know, because the datafile comes from a newer project, fails the values it applies to with `refineError`.
- A limit or a choice read from an attribute or a variable that has no value fails the field with `refineError`, and one it cannot use does too. A lookup keyed by another field waits while that field has no value, saying nothing, unless `ifMissing` gives a value to use.
- A value nested through a schema's references more than 128 deep fails with `refineError` at the 129th.

No schema or value can run a walk without end. A schema that comes back to itself where nothing is saved starts one level deep, and one that is a variant of itself fails closed at the same depth references do.

#### Schema diagnostics

A schemas instance reports through the same [diagnostics](#diagnostics), so a schema that fails values closed shows up where flags' errors do:

| Code                         | Reported when                                                                                                                               |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| `schema_not_found`           | A key the datafile does not have is validated, at `warn`                                                                                    |
| `schema_pattern_unsupported` | A pattern does not compile                                                                                                                  |
| `schema_mutation_error`      | A mutation cannot be applied, with the error in `originalError`                                                                             |
| `schema_reference_depth`     | A value nests a schema's references to itself more than 128 deep                                                                            |
| `schema_check_error`         | A [check in code](#check-in-code) or a lookup throws, with its error                                                                        |
| `schema_read_missing`        | A [limit read from elsewhere](https://featurevisor.com/docs/schemas/mutations/#read-limits-from-elsewhere) has no value, and no `ifMissing` |
| `schema_read_invalid`        | A limit reads a value it cannot use, such as text for a `maximum`                                                                           |
| `schema_keyword_unsupported` | The schema has a rule or a `format` this release of the package does not know, or conditions with a construct this SDK does not read        |
| `schema_read_skipped`        | `ifMissing: skip` let a value pass without its limit, at `debug`                                                                            |

Each but the last fails the value closed, with the issue [Read the issues](#read-the-issues) lists for it. They are reported once until the next datafile, for each schema and what went wrong in it. `schema_read_skipped` is reported every time, so telemetry can count what passed without its limit. `schema_pattern_unsupported` holds only the `pattern` and is reported once for each pattern.

#### Bounds

A request cannot make validation do unbounded work. A name in form data has at most 256 steps, a field path longer than that is validated on its own and has no dependents, a `oneOf` whose branches lead back to its own schema judges each value once by each branch, and an index in a field path more than 1,024 past the end of a list is validated on its own, where no row is made for it. References nest at most 128 deep, and two values more than 1,024 levels deep are the same to `uniqueItems`. What the package keeps for names a request can choose is bounded too: 1,024 field handles per handle, and 1,024 missing keys reported until the next datafile.

## Close

`close()` removes event listeners and closes modules, on the instance and on a child:

```php
$f->close();
```

## OpenFeature

The provider is compatible with OpenFeature PHP SDK `2.x`, tested with `2.0.0` and `2.3.0`. OpenFeature remains optional and is not installed or loaded by the base Featurevisor SDK.

### Installation

```bash
composer require featurevisor/featurevisor-php:^4.0 open-feature/sdk:^2.3
```

### Provider setup

```php
use Featurevisor\OpenFeatureProvider;
use OpenFeature\OpenFeatureAPI;
use OpenFeature\implementation\flags\Attributes;
use OpenFeature\implementation\flags\EvaluationContext;

$provider = new OpenFeatureProvider([
    'datafile' => $datafileContent,
]);

$api = OpenFeatureAPI::getInstance();
$api->setProvider($provider);

$client = $api->getClient();
$enabled = $client->getBooleanValue(
    'checkout',
    false,
    new EvaluationContext('user-4', new Attributes(['country' => 'nl']))
);

$f->setStickyVariables(['supportEmail' => 'new@example.com']);
```

The current OpenFeature PHP SDK does not expose provider shutdown through its API. Call `$provider->shutdown()` when your application shuts down. This closes a Featurevisor instance created by the provider and releases provider subscriptions.

### Flag key mapping

| OpenFeature key         | Featurevisor evaluation          |
| ----------------------- | -------------------------------- |
| `checkout`              | Boolean flag for `checkout`      |
| `checkout:variation`    | Variation value for `checkout`   |
| `buyButton:label`       | Variable `label` for `buyButton` |
| `variable:supportEmail` | Global variable `supportEmail`   |

Boolean variables use the boolean resolver. Integer and double variables use their matching numeric resolvers. Arrays, objects, and JSON variables use the object resolver.

The first separator divides the feature key from the selector. Use `keySeparator` and `variationKey` when project keys require a different grammar:

```php
$provider = new OpenFeatureProvider(
    options: ['datafile' => $datafileContent],
    keySeparator: '/',
    variationKey: '$variation'
);
```

This makes `checkout/$variation` the variation key and `buyButton/label` a variable key.

Global variables use the `variable` prefix by default. Configure `globalVariablePrefix` when that word is already meaningful in your project:

```php
$provider = new OpenFeatureProvider(
    options: ['datafile' => $datafileContent],
    globalVariablePrefix: 'global'
);
```

This maps `global:supportEmail` to the global variable `supportEmail`.

### Context mapping

OpenFeature's targeting key maps to `userId` by default. Use `targetingKeyField` to map it to another Featurevisor context field:

```php
$provider = new OpenFeatureProvider(
    options: ['datafile' => $datafileContent],
    targetingKeyField: 'accountId'
);
```

OpenFeature context attributes are copied without mutating the incoming context. Nested arrays are preserved. Dates are normalized to UTC ISO strings with millisecond precision, matching the JavaScript provider.

The provider distinguishes an absent targeting key from an explicitly empty one when called directly. The upstream OpenFeature PHP client merges contexts using only nonempty targeting keys, so it drops an empty key before the provider receives it. To override an existing targeting field with an empty string through that client, set the configured field itself as an attribute, such as `['userId' => '']`. Clear any inherited nonempty targeting key at its source first, since it would overwrite that attribute again. A narrower empty key may not clear it.

### Resolution details

The provider maps Featurevisor evaluation results to OpenFeature details:

| Featurevisor result                                            | OpenFeature result            |
| -------------------------------------------------------------- | ----------------------------- |
| Composed variable, forced, sticky or rule match                | `TARGETING_MATCH`             |
| Traffic allocation                                             | `SPLIT`                       |
| Unmet root conditions, disabled variation or disabled variable | `DISABLED`                    |
| No match or variable default                                   | `DEFAULT`                     |
| Missing feature, variable, or variations                       | `ERROR` with `FLAG_NOT_FOUND` |
| Wrong resolver type                                            | `ERROR` with `TYPE_MISMATCH`  |
| Invalid datafile                                               | `ERROR` with `PARSE_ERROR`    |
| Evaluation failure                                             | `ERROR` with `GENERAL`        |

Errors return the default value supplied to OpenFeature. A malformed datafile uses the stable message `Could not parse datafile`. A later successful `setDatafile()` call clears the parse error.

Selected Featurevisor variations are exposed as the OpenFeature variant when available. OpenFeature PHP SDK 2.x does not expose flag metadata in resolution details, so Featurevisor metadata such as revision, rule key, and bucket value cannot currently be returned by this provider.

### Tracking

Tracking is a no-op unless `onTrack` is configured:

```php
$provider = new OpenFeatureProvider(
    options: ['datafile' => $datafileContent],
    onTrack: function ($name, $context, $details) {
        echo $name;
    }
);
```

### Using an existing Featurevisor instance

Reuse an existing Featurevisor instance:

```php
$featurevisor = Featurevisor::createFeaturevisor(['datafile' => $datafileContent]);
$provider = new OpenFeatureProvider(featurevisor: $featurevisor);
```

The caller owns an instance passed this way. Calling `$provider->shutdown()` does not close it. Call `$featurevisor->close()` when every consumer is finished with it. When the provider creates the instance from options, the provider owns and closes it. If both are supplied, `$featurevisor` takes precedence over `$options`. Shutdown is safe to call more than once.

An invalid initial datafile returns `PARSE_ERROR` during evaluation, independently of `logLevel`. The upstream PHP provider interface has no registration lifecycle to fail. A valid datafile update clears the error. Shutdown removes provider subscriptions and closes only an owned instance.

See the [OpenFeature provider guide](https://featurevisor.com/docs/sdks/openfeature/) for resolution reasons, errors, lifecycle, and providers for other languages.

## CLI usage

Install the package with Composer:

```bash
composer require featurevisor/featurevisor-php:^4.0
```

Run the commands below from the directory containing `vendor`.

The native test runner requires Node.js 24 or later. Install the Node.js CLI in your Featurevisor project:

```bash
npm install --save-dev @featurevisor/cli@^4.0.0
```

Project parsing and datafile generation use `npx featurevisor`. Evaluations run through this PHP SDK. The SDK runtime has no Node.js dependency. All three commands accept repeated `--target=<target>` options.

Use the Node.js CLI directly for authoring commands such as `init`, `lint`, `build` and `list`. Native commands delegate project parsing, test expansion and datafile generation to Node.js, then evaluate the results with this SDK.

Options use kebab case, such as `--project-directory-path`. The camelCase forms from earlier releases still work, and `--root-directory-path` is an alias for `--project-directory-path`. Pass values as `--name=value` or `--name value`. Repeat `--target` to select several targets in order. Run `<command> --help` to list every option.

`--n` and `-n` accept both value forms. Repeat `--populate-uuid` for multiple context attributes. Quote JSON and paths containing spaces.

### Test

```bash
vendor/bin/featurevisor test \
  --project-directory-path=/path/to/featurevisor-project \
  --only-failures
```

See [Testing](https://featurevisor.com/docs/testing/) for authoring specs and [Checks](https://featurevisor.com/docs/testing/#checks) for check syntax and operators.

Useful test options:

- `--key-pattern=<pattern>` and `--assertion-pattern=<pattern>` filter tests.
- `--entity-type=scenario` selects scenarios, and `--entity-type=schema` schema specs, which validate their values with `Featurevisor\Schemas` as the JavaScript CLI does. A schema spec can also say `expectedExcluded`, a list of the paths the view of its value leaves out, and `expectedConstraints` may name `minItems` and `maxItems` of a list. A spec that lint refuses fails each of its cases with the refusals of that case, and the others run. `--set=<set>` selects one project set. Omitting `--set` runs all sets.
- `--case=<id>` reruns one expanded case. Copy the opaque ID or rerun command from a failure report.
- `--json --pretty` produces an indented JSON report.
- `--coverage` reports observed rule and override selections. `--uncovered` lists features and global variables without associated specs.
- `--only-failures`, `--quiet`, `--verbose` and `--show-datafile` control diagnostic output.

Bootstrap, argument and project discovery failures may produce no JSON report. Check the exit status and standard error as well as any report. Reruns retain the PHP executable and CLI script. Without a project path, rerun from the same project directory.

Printed rerun commands use POSIX shell quoting. JSON reports also include raw argument arrays.

### Benchmark

The examples below use a project without environments. Add `--environment=<name>` if your project configures environments. In a sets project, omit `--set` to run every set or pass `--set=<name>`. Repeat `--target=<key>` to evaluate specific target datafiles. The Node.js CLI validates these options and builds the datafiles. PHP evaluates them. Replace `checkout` with a feature defined in your project.

```bash
vendor/bin/featurevisor benchmark \
  --project-directory-path=/path/to/featurevisor-project \
  --feature=checkout \
  --context='{"country":"nl"}' \
  --n=1000
```

Use `--variation` for a variation or `--variable=<key>` for a feature variable. Omit `--feature` to benchmark a global variable. Do not combine `--variation` with `--variable`. See [Benchmarking](https://featurevisor.com/docs/cli/#benchmarking).

### Assess distribution

```bash
vendor/bin/featurevisor assess-distribution \
  --project-directory-path=/path/to/featurevisor-project \
  --feature=checkout \
  --populate-uuid=userId \
  --n=1000
```

The PHP CLI also accepts `--variation` or `--variable=<key>` to assess a variation or feature variable instead of the enabled state. These selectors are specific to this runner and are not supported by the Node.js `assess-distribution` command. Repeat `--populate-uuid=<key>` to generate UUID values for multiple context attributes. See [Assess distribution](https://featurevisor.com/docs/cli/#assess-distribution).

## GitHub repositories

- SDK: [featurevisor/featurevisor-php](https://github.com/featurevisor/featurevisor-php)
- Example application: [featurevisor/featurevisor-example-php](https://github.com/featurevisor/featurevisor-example-php)

<!-- FEATUREVISOR_DOCS_END -->

<a id="getting-all-evaluations"></a>

<a id="getting-evaluations"></a>

The aggregate evaluation reference has moved to [Evaluate everything at once](#evaluate-everything-at-once).

<a id="sticky-features-and-variables"></a>

<a id="sticky"></a>

The sticky state reference has moved to [Sticky values](#sticky-values).

## Development of this package

### Setting up

Clone the repository, and install the dependencies using [Composer](https://getcomposer.org/):

```
$ composer install
```

### Running tests

```
$ composer test
```

The native tests cover runtime conformance and project integration.

Run `vendor/bin/phpunit tests/ReadmeInitializationTest.php` to execute the actual initialization snippet against a local HTTP fixture. This check also runs in the ordinary SDK suite and CI.

Run the complete local release check with:

```
$ make check
```

The OpenFeature and base SDK tests can also be run separately with `make test-openfeature` and `make test-base`.

To run the SDK against Featurevisor example-1 from the local monorepo checkout:

```
$ make test-example-1
```

### Releasing

The next release is `4.4.0`. Composer derives the package version from the Git tag, so `composer.json` deliberately has no version field. The Packagist workflow accepts v4 semantic version tags. Run `composer validate --strict`, `composer sast`, `make test-base` and `make test-openfeature` before tagging. OpenFeature remains optional for base consumers. Provider consumers also install `open-feature/sdk:^2.3`.

- Manually create a new release on [GitHub](https://github.com/featurevisor/featurevisor-php/releases)
- Tag it with a prefix of `v`, like `vX.Y.Z`
- The Packagist workflow notifies [Packagist](https://packagist.org/packages/featurevisor/featurevisor-php) after the tag is pushed

Each release's notes are in [RELEASE_NOTES.md](RELEASE_NOTES.md).

## License

MIT © [Fahad Heylaal](https://fahad19.com)
