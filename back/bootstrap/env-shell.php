<?php

/*
|--------------------------------------------------------------------------
| The value of an exported variable
|--------------------------------------------------------------------------
|
| One helper owns the lookup of a variable of the shell. The resolver of
| the ports, the resolver of the mode and the channel of the runtime all
| need it, and two copies of the same semantics could drift apart: a
| correction to the lookup would otherwise have to be made in more than
| one global function (GitHub issue #62).
|
| The sources are read in this order: $_SERVER, $_ENV and getenv(). The
| first value that is a string and is not empty decides, and an empty
| value counts as absent.
|
*/

if (! function_exists('glitchvy_env_shell_value')) {
    /**
     * The value of an exported variable. An empty value counts as absent.
     */
    function glitchvy_env_shell_value(string $name): ?string
    {
        $candidates = [
            $_SERVER[$name] ?? null,
            $_ENV[$name] ?? null,
            getenv($name) ?: null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }
}
