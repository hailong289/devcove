<?php

declare(strict_types=1);

namespace Manager\Support;

/**
 * Redacts credentials, tokens, private keys, and sensitive parameter values
 * before anything is written to or returned from the centralized activity log.
 */
final class ActivitySanitizer
{
    private const MAX_STRING_LENGTH = 240;

    private const MAX_TARGET_LENGTH = 160;

    private const SENSITIVE_KEY_PATTERN = '/(?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|private[_-]?key|ssh[_-]?key|access[_-]?key|secret[_-]?key|auth(?:orization)?|cookie|csrf|cert(?:ificate)?[_-]?key|client[_-]?secret|signing[_-]?key)/i';

    public static function isSensitiveKey(string $key): bool
    {
        return preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1;
    }

    public static function redactString(string $value): string
    {
        if ($value === '') {
            return '';
        }

        // PEM private key blocks (multiline)
        $value = (string) preg_replace(
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9 ]*PRIVATE KEY-----/i',
            '[REDACTED_KEY]',
            $value,
        );

        // Credentials embedded in URLs: scheme://user:pass@host
        $value = (string) preg_replace(
            '/\b([a-z][a-z0-9+.-]*:\/\/[^\/\s:@]+:)([^@\s]+)(@)/i',
            '$1[REDACTED]$3',
            $value,
        );

        // Authorization headers / bearer & basic tokens
        $value = (string) preg_replace(
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{6,}/i',
            '$1 [REDACTED]',
            $value,
        );

        // Key=value or key: value secret pairs (env lines, query strings, JSON snippets, logs)
        $value = (string) preg_replace(
            '/(["\']?[A-Za-z0-9_.-]*(?:password|passwd|passphrase|secret|token|api[_-]?key|private[_-]?key|ssh[_-]?key|access[_-]?key|secret[_-]?key|client[_-]?secret|auth[_-]?token|cookie|csrf)["\']?\s*[:=]\s*)(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|[^\s,&;\r\n\]}]+)/i',
            '$1[REDACTED]',
            $value,
        );

        return $value;
    }

    public static function sanitizeTarget(string $target): string
    {
        $clean = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', ' ', trim($target));
        $clean = self::redactString(is_string($clean) ? $clean : '');
        if (strlen($clean) > self::MAX_TARGET_LENGTH) {
            return substr($clean, 0, self::MAX_TARGET_LENGTH);
        }

        return $clean;
    }

    public static function sanitizePath(string $path): string
    {
        $path = explode('?', $path, 2)[0];
        $clean = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/', '', trim($path));
        $clean = self::redactString(is_string($clean) ? $clean : '');
        if (strlen($clean) > self::MAX_STRING_LENGTH) {
            return substr($clean, 0, self::MAX_STRING_LENGTH);
        }

        return $clean;
    }

    /**
     * Keep only safe scalar parameters; mask any sensitive keys and redact string values.
     *
     * @param array<mixed, mixed> $parameters
     * @return array<string, string|int|float|bool>
     */
    public static function sanitizeParameters(array $parameters): array
    {
        $out = [];
        foreach ($parameters as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            if (self::isSensitiveKey($key)) {
                $out[$key] = '[REDACTED]';
                continue;
            }
            if (is_bool($value) || is_int($value) || is_float($value)) {
                $out[$key] = $value;
                continue;
            }
            if (is_string($value)) {
                $clean = preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', $value);
                $clean = self::redactString(is_string($clean) ? $clean : '');
                if (strlen($clean) > self::MAX_STRING_LENGTH) {
                    $clean = substr($clean, 0, self::MAX_STRING_LENGTH) . '…';
                }
                $out[$key] = $clean;
            }
        }

        return $out;
    }
}
