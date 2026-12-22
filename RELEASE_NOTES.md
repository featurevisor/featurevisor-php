# Release notes

## 4.4.0

Upgrading from 4.3.0:

- Validating answers with the value as the rules read it, which is a change. `$result->value` and what `parse` returns leave out a field the schema excludes, or leaves out when it is blank, and trim the text the schema trims. A value the rules read as it is comes back as you gave it, an object from your request included. One they change comes back as arrays and lists, with an empty object kept as an empty `stdClass`, so `json_encode` still writes `{}`. The value you gave is never changed. Before, the value you gave always came back.
- A field with a `title` is worded with it: `Display name is required.` where it was `Value at "displayName" is required.`. A field without one keeps the old words. Check the messages your tests compare.
- `before` and `after` read a date alone, such as `2026-12-24`, on either side, as midnight UTC. A condition that compared one never matched before.
- A `format` this release does not read, a keyword it does not know and a limit that reads nothing now fail the values they apply to closed with a `refineError` and one `schema_keyword_unsupported`, `schema_read_missing` or `schema_read_invalid` diagnostic. Before, they were left out and let values through. The three formats are `date`, `date-time` and `semver`. Any other shape of text, such as an email address, is a `pattern`.
- A mutation whose path reaches nothing, such as a `set` under a field that is not there or an `append` to a list that is not there, fails the value with `refineError` and one `schema_mutation_error`, and a mutation or an `issues` entry whose conditions hold a construct this SDK does not read fails the node with `refineError` and `schema_keyword_unsupported` with `keyword` `conditions`. The main SDK's module API gains an optional `findUnsupportedCondition` for it.
- An object with no public properties, such as a closure or one that only holds private ones, is refused by `type`, where it read as an empty object and passed. A `Traversable`, such as an `ArrayObject`, is read as the array of what it yields.
- `$field->constraints()` gives an integer above an exclusive bound the next bound as its `min`, and a `step` of its `multipleOf`, where it gave 1.
- Releases before this one do not know `blank`, so they accept an empty text for a required field whose schema says `blank: absent`. Setting `engines` on a target does not stop that, so upgrade every application that checks such a form before you rely on it.
- The experimental schemas package takes JavaScript's public names. `ValidationException` is `SchemaException`, `ValidationResult` is `SchemaResult`, `Constraints` is `FieldConstraints`, `Progress` is `SchemaProgress` and `Issue` is `SchemaIssue`. `FlattenedIssues::of($issues)` is `Schemas::flattenIssues($issues)`, beside `Schemas::orderIssues`, and `flatten()` is `getFlattened()` on the exception, beside `getSchema()` and `getIssues()`, and `flattened()` on the result. There are no aliases, and the main SDK is untouched.
- `isSearchable()` is `canSearch()`, as in every port. Rename it, with no alias.
- `FieldConstraints::$step` is a number like `min` and `max`, not an integer, so a `multipleOf` of 0.5 is never cut to 0.
- The scope of a package's evaluation has `read($source)`, which answers an attribute, a global variable or a feature's variable as a condition's `valueFrom` does, or `Conditions::missingValue()` for one with no value. Schemas move with the SDK, so update both together.

What is new:

- A handle can start a form: `startingValues($saved, $context)` gives each field's `default`, with a saved record over them, and leaves out keys the schema does not have.
- A handle reads form data: `fromFormData($data)` takes the raw body of a request, such as `file_get_contents("php://input")`, or a list of `[name, value]` pairs, and reads the names as they were posted by the schema's types, replacing invalid UTF-8 with U+FFFD as `URLSearchParams` does. `$_POST` has already turned `a.b` into `a_b`.
- `fromFormData` also reads the array a framework hands over, such as `$_POST` or `$request->all()`, where a name holds text or a list of texts and a map inside it is names under it.
- Form data keeps every row posted in index order numbered from 0, with no cap on indexes, reads an `integer` as a sign and digits alone, and leaves out a name with a `__proto__`, `prototype` or `constructor` step.
- Form data reads each row and each open value under the mutations its own value brings, a field several variants share by the variant the value chooses, and only a box reads a missing answer as `false`, never a yes or no question. A key an open object allows is read as text, and an optional object nothing was posted for is absent. Reading stops at the first reading seen before.
- `fromFormData` reads choices written as constants, such as `oneOf: [{const: 1}, {const: 2}]`, as the numbers or booleans they are, nullable or not, and a list that can be `null` by its name given several times.
- A handle says what a form shows: `excluded()`, `payload()`, `progress()` with `required` and `missing`, `dependents($path)`, `version()` and `hash()`.
- `Schemas::orderIssues($issues, $handle)` puts issues in the order of the form, and places an issue a server sent beside the others.
- Rules read what people enter before they judge it: `excluded: true` leaves a field out, `blank: absent` counts an empty input as missing, and `trim: true` trims text.
- A `oneOf` whose object branches share a field with a `const` in each is judged as one object, by the branch the value names, and the fields of the branches it does not name are left out.
- Limits and choices can be read from an attribute, a variable or a table, and `exclusiveMinimum`, `exclusiveMaximum` and `multipleOf` are rules.
- A mutation's path can go on past a reference and change that use of the schema alone, and an issue names the mutation that asked for it, not one that asked for another key.
- `renderAs()` gives `"date"` for a `date` format.
- An optional object that holds no value once read is not there, `startingValues` never starts an object its parent does not require from defaults alone, and `progress()` counts the fields that take a value, an empty list and a value that is no longer a choice as missing.
- `readOnly` on an object reaches its fields, a saved optional object that holds no value starts as nothing saved, and one with only excluded values keeps them. A construct the SDK does not know is worded with its keys in order of code points.
- A list's `FieldConstraints` hold `minItems` and `maxItems`, an item without a title takes its list's, an `enum` issue of a list of consts names the mutation that changed it, and an open object's required key is worded by its own key in a field's handle too.
- A field's handle from a view runs the `issues` entries of the objects above it about the field, `withInput` on a field keeps the view's whole input, and a handle outside a view applies the mutations whose conditions read no input, answered with the instance's context. `fromFormData` takes the context second and reads again under a view of what it read, where the schema has mutations.
- A field's handle runs a check that reads only inside the field, `dependents()` of a path also lists what reads around it and inside it, and the fields of an object its parent always requires no longer list each other.
- A check answers `true`, `false` or `["params" => [...]]`, runs in order with lookups first and stops at the first that fails on a place, and its issue has the title of a field a mutation adds. `reads()` and `dependents()` include what checks and option sources read, and `version()` is the hash with a digest of what the rules read outside the value, never the context.
- A check runs only for a field the value's rules have now, a check that reads its field across rows lists the other rows as dependents, and params that are not JSON values fail the check closed. `subscribe` follows `version()`, a context the rules read included, and a datafile set with the same revision changes it.
- A key a path would read otherwise is written quoted, `labels["member.joined"]`, wherever a path is written, and the reader takes it back. `field` takes a row's index as a whole number.
- An issue about a value of an open object carries its `key`, a lookup keyed by a field with no value waits silently, `progress()` counts a choice a lookup took away as missing, and a missing discriminator names only a mutation that changes which branches there are.
- Every result serializes with `json_encode` as JavaScript's does. `FieldConstraints` is now `JsonSerializable` too, with `required`, `minLength`, `maxLength`, `min`, `max`, `step` and `multiple`, leaving out what is unset, which `SchemaIssue`, `FlattenedIssues`, `SchemaOption` and `SchemaProgress` already did.
- A `SchemaResult` serializes to Standard Schema's one shape, `{"value": ...}` when it passes and `{"issues": [...]}` when it fails.
- `Schemas::flattenIssues($issues)` takes any list of issues, objects or arrays with a `path` and a `message`, so a server can merge its own issues with the schema's. `new SchemaIssue($message, $path, $code)` builds one, with `params` and `schema` empty unless given.
- `SchemaIssue::of($path, $code, $message)` builds an issue of your own, with the path first as in the other SDKs.
- `IssueCode` and `RenderAs` hold the codes and render names as constants. The strings are unchanged on the wire.
- A form's messages take the shape of a schema's: a key holding a message is an issue code, and a key holding a map is a field path, so `"address.city" => [...]` and `"address" => ["city" => [...]]` word the same field, and an item is `[]` at any index.
- The module API gains `getGeneration`, a number that grows whenever the datafile, the context, sticky values or the modules change, before any listener hears of it.
- A schema assertion in the test runner takes `stickyFeatures`, `stickyVariables` and `expectedConstraints`, `expectedExcluded` and, among the constraints, `minItems` and `maxItems`. A constraints path that names no field fails.
- The CLI's runner fails every case of a spec lint refuses, which the execution protocol marks with `_test.refusal`, with one error for each refusal worded `source, path: message`, and runs the other specs.

Fixes:

- What a request sends can no longer decide how long a validation takes. A `oneOf` whose branches lead back to their own schema took twice as long with every level, and a check in code beside many failing rows compared each row with every issue. A field's path of more than 256 steps is validated on its own.
- Validating every field of a view reads the view's input once for all of them, not once per field.
- A listener for `datafile_set`, `context_set` or a sticky event that your application registered before creating `Schemas` reads the new rules from a handle it holds.
- An object whose keys count from 0, such as `{"0": "a"}`, comes back from validating as a `stdClass`, as an empty object does, rather than as a list.
- A datafile set with the same revision shows at once, in handles, views and `version()`.
- A schema that comes back to itself, or is a variant of itself, never runs a walk without end, and a reference that comes back to a schema at the same value fails closed at once.
- `uniqueItems` finds a repeat in one pass whatever the length of the list.
- Issues about a key that is not valid UTF-8 can be written as JSON.
- A field's path with a NUL key no longer throws from a view.
- A schema key the datafile lacks leaves nothing behind in any per key cache, and what is kept for keys a request can name stays bounded.
- Validation is faster, and a datafile change no longer makes the SDK work out what changed for the schemas.

## 4.3.0

- Every evaluation has a `key`, the entry it read, and a package's evaluation has its own `type` and `details`.
- A module can have `observeEvaluation`, which sees every evaluation the caller gets, errors included, with where it came from as `source` and its context. One that throws is reported as `module_observer_error`, once per module and datafile, while the observers after it still observe.
- `afterEvaluation` runs for a package's evaluations too, such as a schema validation, so a module that changes every evaluation without checking `type` changes those too.
- The module API's `evaluate` now answers through every phase, with a callback answering `["reason" => ..., "details" => ...]`. A callback that answers no reason, or `error`, fails the evaluation. What `evaluate` did before is `read`, so a package built on the earlier `evaluate` moves to `read`. Schemas move with the SDK, so update both together.
- Anything a module throws in any phase fails the evaluation, an `Error` included, and none passes through.
- An `afterEvaluation` that returns anything but an array fails the evaluation, and so does a `beforeEvaluation`, a global variable's included, with an error naming the module.
- When a module's `beforeEvaluation` throws, none of the phase's changes apply, and the failed evaluation is named as asked. A failed evaluation is otherwise named as a successful one would be, after the feature a module redirected to.
- An evaluation that fails while evaluating, as when a `bucketKey` hook throws, never reaches `afterEvaluation`, and a variation or variable whose flag failed so reports one `evaluation_error`, not two.
- An `afterEvaluation` that returns a new evaluation without a `key` keeps the evaluation's key.
- `getFeatureEvaluations` and `getVariableEvaluations` mark every read as `bulk`, so a module that starts observing during one sees the rest as `bulk` rather than `application`.
- A module's name is held while its `setup` runs, so a module of that name added meanwhile, by that `setup` or a diagnostic handler, is refused as `duplicate_module` before its own `setup`.
- A dependency read twice in one evaluation is evaluated, and so seen by modules, once, when the context holds dates, `NaN`, infinities or enum cases, which turned the memo off before. A context of more than 10,000 values, or one holding an object other than a `stdClass`, a date or an enum case, is not memoized, so its dependencies are evaluated and observed each time they are read, and so are they when the datafile, the context or the sticky values change while a read is evaluated. The answers are always right.
- A schema validation whose condition fails, such as one reading a dependency cycle, fails the value closed with a `refineError`, where that condition only failed itself before. A validation whose evaluation lost its reason fails closed too.
- A package's failed evaluation is reported as `evaluation_error` from the instance, with no module name, to every diagnostic handler, the module that asked's own included. It was reported as that module's own, and skipped its handlers.
- A failed variation or variable returns the call's default whatever failed, a module's `beforeEvaluation` or `afterEvaluation`, the evaluation or its dependencies, a global variable's included, and the detailed evaluation carries it with reason `error`. Before, only a failure while evaluating returned the default, and the others returned `null`.

## 4.2.0

- Conditions written for a newer release than the SDK, such as an operator, a key or a `valueFrom` source it does not know, fail closed and report `condition_unsupported`, in definitions and in a package's conditions alike.
- A comparison can read its other side through `valueFrom`, from the context, a global variable or a feature's variable, and in a package's conditions from its readers.
- A variable comparison through a path holding a negative number, a fraction, a number past 2^53 or a part that is neither text nor a number failed the evaluation with reason `error`. It now reads nothing, so the comparison does not match. A path that is not compiled, or that names `__proto__`, `prototype` or `constructor`, still fails the evaluation.
- Any other comparison lint refuses, which Core never writes, already did not match, and still never fails the evaluation.
