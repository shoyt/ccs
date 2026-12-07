<?php

declare(strict_types=1);

namespace CCS\Tests;

// Subprocess fixtures use the normal CLI even when the parent suite runs inside PHPDBG.
function phpCliBinary(): string
{
    if (PHP_SAPI !== 'phpdbg') {
        return PHP_BINARY;
    }
    return PHP_OS_FAMILY === 'Windows' ? dirname(PHP_BINARY).'/php.exe' : PHP_BINDIR.'/php';
}
