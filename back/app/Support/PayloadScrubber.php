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

    private const BEARER_PRESENT_REGEX = '/bearer\s/i';

    /** The string is exactly a header value: `Bearer <run>`. */
    private const BEARER_HEADER_VALUE_REGEX = '/^\s*Bearer\s+[^\s"\'`]+\s*$/i';

    private const TOKEN_RUN_REGEX = '/^[A-Za-z0-9\-._~+\/]+=*$/';

    private const TOKEN_CREDENTIAL_MARK_REGEX = '/[0-9\-._~+\/=]/';

    private const TRAILING_PUNCTUATION_REGEX = '/[.,;:!?]+$/';

    /**
     * A purely alphabetic run only counts as a credential when it is this
     * long, so prose that follows the word "bearer" stays readable.
     */
    private const MIN_OPAQUE_TOKEN_LENGTH = 16;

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
            return self::MASK;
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
     * Mask credential-shaped `Bearer <token>` runs. A string that is exactly
     * a header value is always redacted; anywhere else the run must look like
     * a token, so ordinary prose is left alone.
     */
    private static function maskBearer(string $value): string
    {
        if (! preg_match(self::BEARER_PRESENT_REGEX, $value)) {
            return $value;
        }

        if (preg_match(self::BEARER_HEADER_VALUE_REGEX, $value)) {
            return (string) preg_replace_callback(
                self::BEARER_REGEX,
                fn (array $m): string => $m[1].$m[2].self::MASK,
                $value,
            );
        }

        return (string) preg_replace_callback(
            self::BEARER_REGEX,
            fn (array $m): string => self::isCredentialShaped($m[3])
                ? $m[1].$m[2].self::MASK
                : $m[0],
            $value,
        );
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

        return (bool) preg_match(self::TOKEN_CREDENTIAL_MARK_REGEX, $core);
    }
}
