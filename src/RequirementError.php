<?php

namespace Featurevisor;

/** A failed prerequisite traversal or cycle, not an ordinary getter failure. */
final class RequirementError extends \RuntimeException {}
