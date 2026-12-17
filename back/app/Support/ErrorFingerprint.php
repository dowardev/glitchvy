<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Support;

/**
 * Computes the grouping key of an error.
 *
 * The fingerprint is what turns a stream of events into issues: two
 * events that fail the same way share a fingerprint and therefore
 * belong to the same issue. It is computed on the server so every
 * client groups the same way, including a client that does not use
 * the SDK.
 *
 * The fingerprint has to survive a deploy. A fingerprint built from a
 * line number, a timestamp, a memory address or an id inside the
 * message would split the same bug into a new issue on every deploy
 * and every request, which defeats the purpose.
 */
final class ErrorFingerprint
{
    /**
     * How many stack frames take part in the fingerprint.
     *
     * The top frames are the specific ones: the deepest frames are
     * often the same runtime helper for every error of the project.
     */
    private const FRAMES_IN_FINGERPRINT = 3;

    /**
     * How many characters of the message are kept when the event has
     * no usable stack trace.
     */
    private const MESSAGE_LENGTH = 120;

    /**
     * Compute the fingerprint of an error.
     *
     * The fingerprint is the error type plus the normalized top frames
     * of the stack trace. When the event carries no usable stack, the
     * normalized message is used instead, so the error is still
     * grouped with its own occurrences.
     */
    public static function compute(
        ?string $errorName,
        ?string $errorMessage = null,
        ?string $errorStack = null,
        ?string $errorType = null,
    ): string {
        $type = self::normalizeType($errorName ?? $errorType);
        $frames = self::frames($errorStack ?? '');

        $key = $frames === []
            ? $type.'|message:'.self::normalizeMessage($errorMessage ?? '')
            : $type.'|frames:'.implode('>', $frames);

        return hash('sha256', $key);
    }

    /**
     * Build the human-readable title of an issue.
     *
     * The title is what the list shows, so it has to say where the
     * error comes from without opening the issue.
     */
    public static function title(
        ?string $errorName,
        ?string $errorMessage = null,
        ?string $errorStack = null,
        ?string $errorType = null,
    ): string {
        $name = trim((string) ($errorName ?? $errorType ?? ''));
        $name = $name === '' ? 'Unknown error' : $name;

        $frames = self::frames($errorStack ?? '');
        $suffix = $frames === []
            ? self::normalizeMessage($errorMessage ?? '')
            : $frames[0];

        if ($suffix === '') {
            return mb_substr($name, 0, 255);
        }

        return mb_substr($name.' — '.$suffix, 0, 255);
    }

    /**
     * Normalize the error type.
     *
     * The case is kept (the type names the exception, not a sentence)
     * and the whitespace is collapsed, so a type that arrives with a
     * trailing newline groups with the same type.
     */
    private static function normalizeType(string $type): string
    {
        $type = trim($type);

        if ($type === '') {
            return 'unknown';
        }

        return mb_substr((string) preg_replace('/\s+/', ' ', $type), 0, 200);
    }

    /**
     * Normalize the message of an error.
     *
     * The numbers, the addresses and the uuids are replaced by a
     * placeholder: the same bug reported by two users with two
     * different ids in the message is the same bug.
     *
     * The quoted values are KEPT. They are the part of the message
     * that tells two different problems apart ("Cannot delete
     * 'invoice'" is not "Cannot delete 'subscription'"), and
     * replacing them merged unrelated problems into one issue. The
     * identifiers that really change per request (numbers, uuids and
     * hexadecimal runs) are still normalized, inside the quotes too.
     */
    private static function normalizeMessage(string $message): string
    {
        $message = mb_strtolower(trim($message));

        if ($message === '') {
            return '';
        }

        $patterns = [
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/' => '<uuid>',
            '/0x[0-9a-f]+/' => '<addr>',
            '/\b[0-9a-f]{12,}\b/' => '<hex>',
            '/\b\d+\b/' => '<n>',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $message = (string) preg_replace($pattern, $replacement, $message);
        }

        $message = (string) preg_replace('/\s+/', ' ', $message);

        return mb_substr($message, 0, self::MESSAGE_LENGTH);
    }

    /**
     * Extract the normalized frames of a stack trace.
     *
     * The formats of the common runtimes are recognized: the V8 stack
     * (JavaScript, Node), the PHP stack, the Python traceback and the
     * Go stack. A frame that cannot be parsed is skipped instead of
     * producing a partial key.
     */
    private static function frames(string $stack): array
    {
        $frames = [];

        foreach (preg_split('/\R/', $stack) as $line) {
            $frame = self::parseFrame(trim($line));

            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        return array_slice($frames, 0, self::FRAMES_IN_FINGERPRINT);
    }

    /**
     * Parse a single line of a stack trace.
     */
    private static function parseFrame(string $line): ?string
    {
        if ($line === '') {
            return null;
        }

        // PHP: "#0 /app/Http/Controllers/UserController.php(42): App->update()"
        if (preg_match('~^(?:#\d+\s+)?(?P<file>[^\s(]+\.[A-Za-z0-9]+)\((?P<line>\d+)\)(?::\s*(?P<fn>.*))?$~', $line, $matches) === 1) {
            return self::frameKey($matches['fn'] ?? '', $matches['file']);
        }

        // Python: 'File "/app/main.py", line 42, in handler'
        if (preg_match('~^File "(?P<file>[^"]+)", line \d+(?:, in (?P<fn>.+))?$~', $line, $matches) === 1) {
            return self::frameKey($matches['fn'] ?? '', $matches['file']);
        }

        // V8 (JavaScript and Node): "at UserController.update (/app/user.js:42:7)"
        // and "at /app/user.js:42:7". The path of a bundled application
        // carries a scheme ("webpack:///src/..."), so the file keeps its
        // colons and only the trailing line and column are cut.
        if (preg_match('~^at\s+(?:(?P<fn>[^\s(]+)\s+)?\(?(?P<file>[^\s)]+?)(?::\d+)*\)?$~', $line, $matches) === 1) {
            return self::frameKey($matches['fn'] ?? '', $matches['file']);
        }

        // Go: "main.handler()" and "runtime.gopanic(0x4a1b20)". A Go
        // frame has no file, so the function alone identifies it. The
        // shape of a Go symbol (a package, a dot and a name) is
        // required, so a line of prose is not mistaken for a frame.
        if (preg_match('~^(?P<fn>[\w.\-/]+\.[\w.()*\-/]+)\(.*\)$~', $line, $matches) === 1) {
            return self::frameKey($matches['fn'], '');
        }

        return null;
    }

    /**
     * Build the key of a frame from its function and its file.
     *
     * A frame without a file is still a frame: the Go runtime reports
     * the function and nothing else ("main.handler()"), and dropping
     * it sent every Go error to the message fallback.
     */
    private static function frameKey(string $function, string $file): ?string
    {
        $file = self::normalizeFile($file);
        $function = self::normalizeFunction($function);

        if ($file === '') {
            return $function === '' ? null : $function;
        }

        return $function === '' ? $file : $function.'@'.$file;
    }

    /**
     * Normalize the file of a frame.
     *
     * Only the last two segments of the path are kept, so the same
     * code keeps its key when the project moves between machines or
     * between build directories. The numbers are replaced, so a
     * generated path does not split the group.
     */
    private static function normalizeFile(string $file): string
    {
        $file = str_replace('\\', '/', trim($file));

        if ($file === '') {
            return '';
        }

        $segments = array_slice(explode('/', $file), -2);

        $normalized = array_map(function (string $segment): string {
            $segment = (string) preg_replace('/\.[A-Za-z0-9]+$/', '', $segment);

            return (string) preg_replace('/\d+/', '#', $segment);
        }, $segments);

        return implode('/', $normalized);
    }

    /**
     * Normalize the function of a frame.
     *
     * The arguments are dropped (they carry the values of the request,
     * not the shape of the failure) and the numbers are replaced, so
     * an anonymous or a generated function name keeps its group.
     */
    private static function normalizeFunction(string $function): string
    {
        $function = trim($function);
        $function = (string) preg_replace('/\(.*$/', '', $function);
        $function = (string) preg_replace('/\b[0-9a-f]{6,}\b/i', '#', $function);
        $function = (string) preg_replace('/\d+/', '#', $function);

        return trim($function, " \t\n\r\0\x0B./");
    }
}
