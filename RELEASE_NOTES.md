# Release notes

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
