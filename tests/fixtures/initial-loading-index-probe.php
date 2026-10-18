<?php

namespace Featurevisor;

/** @param mixed $value @return string|false */
function json_encode($value, int $flags = 0, int $depth = 512)
{
    InitialLoadingTest::$indexEncodings++;
    return \json_encode($value, $flags, $depth);
}
