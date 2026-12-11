<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Support;

/**
 * Second PII layer for the free-form columns of an ingested error report
 * (`data`, `user_payload`, `breadcrumbs`).
 *
 * The SDK scrubs on the client, but a client that does not use the SDK — or
 * an SDK version that missed a field — would otherwise store credentials
 * verbatim. This mirrors the SDK rules: global redact keys anywhere in the
 * tree, credential headers inside any `headers` object, and credential-shaped
 * `Bearer <token>` runs inside strings.
 */
class PayloadScrubber
{
    public const MASK = '[REDACTED]';

    /** Beyond this depth the subtree is masked instead of walked. */
    private const MAX_DEPTH = 32;

    /** Field names redacted anywhere in the tree (case-insensitive). */
    private const GLOBAL_REDACT_KEYS = [
        'password',
        'passwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'api-key',
        'access_token',
        'refresh_token',
        'credit_card',
        'creditcard',
        'card_number',
        'cardnumber',
        'cvv',
        'ssn',
        'tax_id',
    ];

    /** Header names redacted inside an object carried under `headers`. */
    private const HEADER_REDACT_KEYS = [
        'cookie',
        'authorization',
        'set-cookie',
        'x-api-key',
        'x-csrf-token',
    ];

    private const BEARER_REGEX = '/(Bearer)(\s+)([^\s"\'`]+)/i';

    /** A credential header label right before the keyword: `Authorization: Bearer abc`. */
    private const BEARER_HEADER_LABEL_REGEX = '/(?:^|[\s;,(])(authorization|proxy-authorization|cookie|set-cookie|x-api-key|x-csrf-token|access-token|api-key|token)\s*:\s*$/i';

    private const BEARER_PRESENT_REGEX = '/bearer\s/i';

    private const TOKEN_RUN_REGEX = '/^[A-Za-z0-9\-._~+\/]+=*$/';

    private const TOKEN_CREDENTIAL_MARK_REGEX = '/[0-9\-._~+\/=]/';

    private const TRAILING_PUNCTUATION_REGEX = '/[.,;:!?]+$/';

    /**
     * The closing delimiters and sentence punctuation that can trail a bearer
     * run are not part of the credential: `request failed (Bearer abcdefgh)`
     * carries the run `abcdefgh)`. They are split off before the credential
     * shape is judged and put back after the mask, so the delimiter does not
     * hide the credential and the text keeps its structure.
     */
    private const TRAILING_NOISE_REGEX = '/[.,;:!?)\]}>]+$/';

    /**
     * A run this long counts as an opaque credential on its own, whatever
     * characters it uses.
     */
    private const MIN_OPAQUE_TOKEN_LENGTH = 16;

    /**
     * The length at which a purely alphabetic run counts as a credential.
     * Below it, a run is a word of the sentence ("Bearer token", "the bearer
     * xyzzy failed") and stays readable; at or above it, the run is a
     * credential unless prose explicitly names it (see
     * `PROSE_WORDS_AFTER_BEARER`).
     */
    private const MIN_ALPHABETIC_CREDENTIAL_LENGTH = 8;

    /**
     * The words that ordinary prose puts right after "bearer" ("the bearer was
     * a friend", "Bearer authentication failed"). A run shorter than
     * `MIN_ALPHABETIC_CREDENTIAL_LENGTH` is prose on its own; this list names
     * the longer prose words, so "Bearer accepted" stays readable while
     * "Bearer abcdefgh" does not.
     */
    private const PROSE_WORDS_AFTER_BEARER = [
        'a', 'accepted', 'an', 'and', 'are', 'as', 'at', 'authentication', 'authorization',
        'authorized', 'be', 'been', 'being', 'but', 'by', 'can', 'could', 'credential',
        'credentials', 'denied', 'did', 'do', 'does', 'error', 'expired', 'expected',
        'failed', 'failure', 'for', 'from', 'granted', 'had', 'has', 'have', 'header',
        'headers', 'in', 'included', 'invalid', 'is', 'it', 'its', 'may', 'might',
        'missing', 'must', 'needed', 'no', 'not', 'obtained', 'of', 'on', 'or',
        'permission', 'permissions', 'present', 'presented', 'provided', 'received',
        'rejected', 'refused', 'refresh', 'reissued', 'released', 'renewed', 'required',
        'returned', 'revoked', 'rotated', 'scheme', 'session', 'should', 'supplied',
        'that', 'the', 'these', 'this', 'those', 'to', 'token', 'tokens', 'type',
        'undefined', 'unknown', 'unsupported', 'unexpected', 'unavailable', 'valid',
        'value', 'values', 'was', 'were', 'will', 'with', 'would',
    ];

    /**
     * Scrub a decoded JSON value, returning a new value of the same shape.
     */
    public static function scrub(mixed $value): mixed
    {
        return self::walk($value, 0, false);
    }

    private static function walk(mixed $value, int $depth, bool $insideHeaders): mixed
    {
        if (is_string($value)) {
            return self::maskBearer($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        if ($depth >= self::MAX_DEPTH) {
            // Too deep to walk: mask the leaves but keep the shape, so the
            // stored column stays the type the client sent.
            return self::maskLeaves($value);
        }

        if (array_is_list($value)) {
            return array_map(
                fn (mixed $item): mixed => self::walk($item, $depth + 1, $insideHeaders),
                $value,
            );
        }

        $out = [];
        foreach ($value as $key => $item) {
            $keyLower = is_string($key) ? strtolower($key) : '';
            $isHeaders = $insideHeaders || $keyLower === 'headers';

            if ($isHeaders && in_array($keyLower, self::HEADER_REDACT_KEYS, true)) {
                $out[$key] = self::MASK;

                continue;
            }

            if (in_array($keyLower, self::GLOBAL_REDACT_KEYS, true)) {
                $out[$key] = self::MASK;

                continue;
            }

            $out[$key] = self::walk($item, $depth + 1, $isHeaders);
        }

        return $out;
    }

    /**
     * Mask every leaf of a too-deep subtree, keeping the shape at every
     * level (a list stays a list, an object stays an object). Nested
     * subtrees are masked recursively instead of being discarded, so the
     * stored column keeps the structure the client sent.
     */
    private static function maskLeaves(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = is_array($item) ? self::maskLeaves($item) : self::MASK;
        }

        return $out;
    }

    /**
     * Mask credential-shaped `Bearer <token>` runs. A run is redacted when it
     * looks like a token, when the string is exactly a header value
     * (`Bearer abc`), when a credential header label precedes it
     * (`Authorization: Bearer abc`), or when the run is quoted
     * (`"Bearer abc"`). Ordinary prose such as `the bearer was a friend` is
     * left alone.
     */
    private static function maskBearer(string $value): string
    {
        if (! preg_match(self::BEARER_PRESENT_REGEX, $value)) {
            return $value;
        }

        $matches = [];
        preg_match_all(
            self::BEARER_REGEX,
            $value,
            $matches,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER,
        );

        $out = '';
        $cursor = 0;
        foreach ($matches as $m) {
            [$full, $offset] = $m[0];
            $keyword = $m[1][0];
            $gap = $m[2][0];
            $run = $m[3][0];

            $before = substr($value, 0, $offset);
            $after = substr($value, $offset + strlen($full));

            $isHeaderValue = trim($before) === '' && trim($after) === '';
            $hasHeaderLabel = (bool) preg_match(self::BEARER_HEADER_LABEL_REGEX, $before);
            $isQuoted = self::isQuotedRun($before, $after);

            // The closing delimiters and punctuation of the run are not part
            // of the credential: they are judged apart and put back after
            // the mask.
            $suffix = '';
            if (preg_match(self::TRAILING_NOISE_REGEX, $run, $noiseMatch) === 1) {
                $suffix = $noiseMatch[0];
            }
            $core = $suffix === '' ? $run : substr($run, 0, strlen($run) - strlen($suffix));

            if (! $isHeaderValue && ! $hasHeaderLabel && ! $isQuoted && ! self::isCredentialShaped($core)) {
                continue;
            }

            $out .= substr($value, $cursor, $offset - $cursor);
            $out .= $keyword.$gap.self::MASK.$suffix;
            $cursor = $offset + strlen($full);
        }

        return $out.substr($value, $cursor);
    }

    /**
     * Whether the run sits between quotes (`"Bearer abc"`), which marks a
     * pasted value rather than a word of the sentence.
     */
    private static function isQuotedRun(string $before, string $after): bool
    {
        $before = rtrim($before);
        $after = ltrim($after);
        if ($before === '' || $after === '') {
            return false;
        }
        $last = substr($before, -1);
        $first = substr($after, 0, 1);

        return in_array($last, ['"', "'", '`'], true) && $last === $first;
    }

    private static function isCredentialShaped(string $run): bool
    {
        $core = (string) preg_replace(self::TRAILING_PUNCTUATION_REGEX, '', $run);
        if ($core === '') {
            return false;
        }
        if (! preg_match(self::TOKEN_RUN_REGEX, $core)) {
            return false;
        }
        if (strlen($core) >= self::MIN_OPAQUE_TOKEN_LENGTH) {
            return true;
        }

        if (preg_match(self::TOKEN_CREDENTIAL_MARK_REGEX, $core)) {
            return true;
        }

        // A purely alphabetic run shorter than the credential threshold is a
        // word of the sentence: prose such as "Bearer token" stays readable.
        if (strlen($core) < self::MIN_ALPHABETIC_CREDENTIAL_LENGTH) {
            return false;
        }

        // From that length on it counts as a credential unless prose names it.
        return ! in_array(strtolower($core), self::PROSE_WORDS_AFTER_BEARER, true);
    }
}
