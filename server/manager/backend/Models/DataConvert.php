<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;

/**
 * PHP-only conversions for the data tools page: JSON <-> PHP array literal, JSON <-> serialize(), XML against an XSD,
 * PCRE (preg_*) runs and hashes PHP itself would produce.
 * Nothing here evaluates input: arrays are parsed from tokens and unserialize() never builds objects.
 */
final class DataConvert
{
    public const MAX_BYTES = 2_000_000;

    public const OPS = ['json-php', 'php-json', 'json-serialize', 'serialize-json', 'xml-xsd', 'regex', 'hash'];

    public const HASHES = ['md5', 'sha1', 'sha256', 'sha384', 'sha512', 'crc32b'];

    /** @var list<array{0: int|string, 1: string}> */
    private array $tokens = [];

    private int $pos = 0;

    /** @param string $extra second document: the schema for xml-xsd, a JSON {pattern, mode, replacement} for regex */
    public function convert(string $op, string $input, string $extra = ''): string
    {
        if (!in_array($op, self::OPS, true)) {
            throw new HttpException('data_tools.unknown_op', 400);
        }
        if (strlen($input) + strlen($extra) > self::MAX_BYTES) {
            throw new HttpException('data_tools.too_large', 413);
        }

        return match ($op) {
            'json-php' => $this->exportPhp($this->decodeJson($input), 0),
            'php-json' => $this->phpToJson($input),
            'json-serialize' => serialize($this->decodeJson($input)),
            'serialize-json' => $this->encodeJson($this->unserialize($input)),
            'xml-xsd' => $this->encodeJson($this->validateXsd($input, $extra)),
            'regex' => $this->encodeJson($this->regex($input, $extra)),
            'hash' => $this->encodeJson(array_combine(self::HASHES, array_map(static fn (string $algo): string => hash($algo, $input), self::HASHES))),
        };
    }

    /**
     * preg_match_all or preg_replace exactly as PHP runs them; offsets are byte offsets like PHP's.
     *
     * @return array{count: int, matches?: list<array{match: ?string, offset: int, groups: array<int|string, ?string>}>, output?: string}
     */
    private function regex(string $subject, string $extra): array
    {
        $spec = json_decode($extra, true);
        $pattern = is_array($spec) ? (string) ($spec['pattern'] ?? '') : '';
        if ($pattern === '') {
            throw $this->failed('enter a pattern with delimiters, e.g. /(\\d+)/u');
        }
        $warning = '';
        // A bad pattern only raises a warning; turn it into the message the user sees.
        set_error_handler(static function (int $no, string $message) use (&$warning): bool {
            $warning = (string) preg_replace('/^preg_\w+\(\): /', '', $message);

            return true;
        });
        try {
            if (($spec['mode'] ?? 'match') === 'replace') {
                $output = preg_replace($pattern, (string) ($spec['replacement'] ?? ''), $subject, -1, $count);
                $ok = $output !== null;
            } else {
                $count = preg_match_all($pattern, $subject, $sets, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
                $ok = $count !== false;
            }
        } finally {
            restore_error_handler();
        }
        if (!$ok || $warning !== '') {
            throw $this->failed($warning !== '' ? $warning : preg_last_error_msg());
        }
        if (isset($output)) {
            return ['count' => $count, 'output' => $output];
        }
        $matches = array_map(static function (array $set): array {
            $groups = [];
            foreach ($set as $key => [$text]) {
                if ($key !== 0) {
                    $groups[$key] = $text;
                }
            }

            return ['match' => $set[0][0], 'offset' => $set[0][1], 'groups' => $groups];
        }, $sets);

        return ['count' => $count, 'matches' => $matches];
    }

    /** @return array{valid: bool, errors: list<array{line: int, message: string}>} */
    private function validateXsd(string $xml, string $xsd): array
    {
        if (trim($xml) === '' || trim($xsd) === '') {
            throw $this->failed('paste both the XML and the XSD');
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        // No network and no external files: an XSD import or a DTD entity must not reach out of the container.
        libxml_set_external_entity_loader(static fn (): null => null);
        try {
            $doc = new \DOMDocument();
            if (!$doc->loadXML($xml, LIBXML_NONET)) {
                throw $this->failed('XML: ' . $this->libxmlMessage());
            }
            libxml_clear_errors();
            $valid = $doc->schemaValidateSource($xsd);
            $errors = array_map(static fn (\LibXMLError $e): array => ['line' => $e->line, 'message' => trim($e->message)], libxml_get_errors());

            return ['valid' => $valid, 'errors' => $errors];
        } finally {
            libxml_clear_errors();
            libxml_set_external_entity_loader(null);
            libxml_use_internal_errors($previous);
        }
    }

    private function libxmlMessage(): string
    {
        $error = libxml_get_errors()[0] ?? null;

        return $error ? sprintf('line %d: %s', $error->line, trim($error->message)) : 'invalid document';
    }

    private function decodeJson(string $input): mixed
    {
        try {
            // Big integers (order ids) stay exact as strings instead of turning into floats.
            return json_decode($input, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw $this->failed($e->getMessage());
        }
    }

    private function encodeJson(mixed $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
                | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException $e) {
            throw $this->failed($e->getMessage());
        }
    }

    private function exportPhp(mixed $value, int $depth): string
    {
        if (!is_array($value)) {
            return match (true) {
                $value === null => 'null',
                is_bool($value) => $value ? 'true' : 'false',
                default => var_export($value, true),
            };
        }
        if ($value === []) {
            return '[]';
        }
        $pad = str_repeat('    ', $depth + 1);
        $list = array_is_list($value);
        $lines = [];
        foreach ($value as $key => $item) {
            $prefix = $list ? '' : var_export($key, true) . ' => ';
            $lines[] = $pad . $prefix . $this->exportPhp($item, $depth + 1) . ',';
        }

        return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $depth) . ']';
    }

    private function unserialize(string $input): mixed
    {
        $input = trim($input);
        $error = null;
        set_error_handler(static function (int $no, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            $value = unserialize($input, ['allowed_classes' => false]);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $value = false;
        } finally {
            restore_error_handler();
        }
        if ($value === false && $input !== 'b:0;') {
            throw $this->failed($error ?? 'unserialize() failed');
        }

        return $this->plain($value);
    }

    /** Objects come back as __PHP_Incomplete_Class; show them as arrays tagged with their class. */
    private function plain(mixed $value): mixed
    {
        if (is_object($value)) {
            $props = (array) $value;
            $out = ['__class' => (string) ($props['__PHP_Incomplete_Class_Name'] ?? get_class($value))];
            unset($props['__PHP_Incomplete_Class_Name']);
            foreach ($props as $name => $item) {
                // Private/protected names are "\0Class\0prop" / "\0*\0prop".
                $clean = str_contains((string) $name, "\0") ? substr((string) $name, strrpos((string) $name, "\0") + 1) : $name;
                $out[$clean] = $this->plain($item);
            }

            return $out;
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->plain($item), $value);
        }
        if (is_float($value) && !is_finite($value)) {
            return null;
        }

        return $value;
    }

    /** Parses a PHP array/scalar literal straight into JSON text, so big integers keep every digit. */
    private function phpToJson(string $input): string
    {
        $source = trim($input);
        $source = preg_replace('/^<\?php\s*/i', '', $source) ?? $source;
        $source = preg_replace('/^(?:return\s+|\$[A-Za-z_]\w*\s*=\s*)/', '', $source) ?? $source;
        $source = rtrim(rtrim($source), ';');
        if ($source === '') {
            throw $this->failed('empty input');
        }
        $this->tokens = [];
        foreach (token_get_all('<?php ' . $source . ';') as $token) {
            $token = is_array($token) ? [$token[0], $token[1]] : [$token, $token];
            if (!in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $this->tokens[] = $token;
            }
        }
        $this->pos = 0;
        $json = $this->parseValue(0);
        if (($this->tokens[$this->pos][1] ?? null) !== ';' || $this->pos !== count($this->tokens) - 1) {
            throw $this->failed('unexpected ' . $this->describe($this->tokens[$this->pos] ?? null));
        }

        return $json;
    }

    private function parseValue(int $depth): string
    {
        if ($depth > 512) {
            throw $this->failed('nesting too deep');
        }
        $token = $this->tokens[$this->pos] ?? null;
        $text = $token[1] ?? '';
        if ($text === '[') {
            $this->pos++;

            return $this->parseArray(']', $depth);
        }
        if ($token !== null && $token[0] === T_ARRAY) {
            $this->pos++;
            $this->expect('(');

            return $this->parseArray(')', $depth);
        }
        if ($text === '-' || $text === '+') {
            $this->pos++;
            $number = $this->tokens[$this->pos] ?? null;
            if ($number === null || !in_array($number[0], [T_LNUMBER, T_DNUMBER], true)) {
                throw $this->failed('unexpected ' . $this->describe($number));
            }
            $this->pos++;
            $json = $this->number($number[1]);

            return $text === '-' ? (str_starts_with($json, '-') ? substr($json, 1) : '-' . $json) : $json;
        }
        if ($token !== null && in_array($token[0], [T_LNUMBER, T_DNUMBER], true)) {
            $this->pos++;

            return $this->number($text);
        }
        if ($token !== null && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $this->pos++;

            return json_encode($this->stringValue($text), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if ($token !== null && $token[0] === T_STRING) {
            $word = strtolower($text);
            if (in_array($word, ['true', 'false', 'null'], true)) {
                $this->pos++;

                return $word;
            }
        }

        throw $this->failed('unsupported ' . $this->describe($token));
    }

    private function parseArray(string $close, int $depth): string
    {
        /** @var array<string, string> $entries key => JSON value; later duplicates win like PHP */
        $entries = [];
        $isList = true;
        $nextIndex = 0;
        while (($this->tokens[$this->pos][1] ?? null) !== $close) {
            $value = $this->parseValue($depth + 1);
            if (($this->tokens[$this->pos][0] ?? null) === T_DOUBLE_ARROW) {
                $this->pos++;
                $key = $this->arrayKey($value);
                $value = $this->parseValue($depth + 1);
                if (is_int($key)) {
                    $nextIndex = max($nextIndex, $key + 1);
                }
            } else {
                $key = $nextIndex++;
            }
            if ($key !== count($entries) || array_key_exists((string) $key, $entries)) {
                $isList = false;
            }
            $entries[(string) $key] = $value;
            if (($this->tokens[$this->pos][1] ?? null) === ',') {
                $this->pos++;
            } elseif (($this->tokens[$this->pos][1] ?? null) !== $close) {
                throw $this->failed('unexpected ' . $this->describe($this->tokens[$this->pos] ?? null));
            }
        }
        $this->pos++;
        if ($entries === []) {
            return '[]';
        }
        if ($isList) {
            return '[' . implode(',', $entries) . ']';
        }
        $parts = [];
        foreach ($entries as $key => $value) {
            $parts[] = json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ':' . $value;
        }

        return '{' . implode(',', $parts) . '}';
    }

    /** PHP casts "5", 5 and 5.7 keys to int 5; other strings stay strings. */
    private function arrayKey(string $json): int|string
    {
        $value = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
        if (is_array($value)) {
            throw $this->failed('array used as key');
        }
        if (is_bool($value)) {
            return (int) $value;
        }
        if ($value === null) {
            return '';
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^(0|-?[1-9]\d*)$/', $value) === 1 && (string) (int) $value === $value) {
            return (int) $value;
        }

        return $value;
    }

    private function number(string $text): string
    {
        $text = str_replace('_', '', $text);
        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $text) === 1) {
            return (string) hexdec($text);
        }
        if (preg_match('/^0[bB][01]+$/', $text) === 1) {
            return (string) bindec($text);
        }
        if (preg_match('/^0[oO]?[0-7]+$/', $text) === 1) {
            return (string) octdec($text);
        }
        if (preg_match('/^\d+$/', $text) === 1) {
            return ltrim($text, '0') ?: '0';
        }
        // Floats: JSON needs a digit on both sides of the dot.
        $text = preg_replace('/^\./', '0.', $text) ?? $text;
        $text = preg_replace('/\.(?=[eE]|$)/', '.0', $text) ?? $text;

        return $text;
    }

    private function stringValue(string $literal): string
    {
        $body = substr($literal, 1, -1);
        if ($literal[0] === "'") {
            return preg_replace('/\\\\([\\\\\'])/', '$1', $body) ?? $body;
        }
        if (preg_match('/(?<!\\\\)(?:\\\\\\\\)*\$[A-Za-z_{]/', $body) === 1) {
            throw $this->failed('string interpolation is not supported');
        }

        return preg_replace_callback(
            '/\\\\(?:([nrtvef\\\\$"])|([0-7]{1,3})|x([0-9a-fA-F]{1,2})|u\{([0-9a-fA-F]+)\})/',
            static function (array $m): string {
                if (($m[1] ?? '') !== '') {
                    return ['n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', '"' => '"'][$m[1]];
                }
                if (($m[2] ?? '') !== '') {
                    return chr(octdec($m[2]) & 0xFF);
                }
                if (($m[3] ?? '') !== '') {
                    return chr((int) hexdec($m[3]));
                }

                return mb_chr((int) hexdec($m[4]), 'UTF-8') ?: '';
            },
            $body,
        ) ?? $body;
    }

    private function expect(string $text): void
    {
        if (($this->tokens[$this->pos][1] ?? null) !== $text) {
            throw $this->failed('expected ' . $text . ', got ' . $this->describe($this->tokens[$this->pos] ?? null));
        }
        $this->pos++;
    }

    /** @param array{0: int|string, 1: string}|null $token */
    private function describe(?array $token): string
    {
        if ($token === null) {
            return 'end of input';
        }

        return '"' . mb_strimwidth($token[1], 0, 40, '…') . '"';
    }

    private function failed(string $detail): HttpException
    {
        return new HttpException('data_tools.convert_failed', 422, [], ['detail' => $detail]);
    }
}
