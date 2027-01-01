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
| The same file owns the publication of a value in the environment: the
| model of the ports (issue #62) and the model of the files of the mode
| (issue #63) both resolve a value before Laravel loads the env files,
| and the application has to read the resolved value.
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

if (! function_exists('glitchvy_env_publish')) {
    /**
     * Publish a value in the environment, so Laravel reads it.
     *
     * The repository of Laravel is immutable: a variable that is already in
     * the environment survives the load of the env files, so a value that
     * the model resolved (the port, the mode) is the one that the
     * application reads.
     */
    function glitchvy_env_publish(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
