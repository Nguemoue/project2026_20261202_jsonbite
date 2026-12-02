#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * jsonbite — JSON_NUMERIC_CHECK eats the leading zero.
 * Zero-dependency CLI. Reads tokens only. Does not execute the scanned project.
 */

const JSONBITE_SKIP_DIRS = ['vendor', 'node_modules', '.git'];
const JSONBITE_EXTS = ['php', 'phtml', 'inc'];
const JSONBITE_RANK = ['low' => 1, 'medium' => 2, 'high' => 3];
const JSONBITE_BIT = 32;
const JSONBITE_PREC = ['|' => 1, '^' => 2, '&' => 3];

/**
 * JSON flag constants. Values are stable across PHP 8.1–8.4.
 *
 * @var array<string, int>
 */
const JSONBITE_FLAGS = [
    'JSON_HEX_TAG' => 1,
    'JSON_HEX_AMP' => 2,
    'JSON_HEX_APOS' => 4,
    'JSON_HEX_QUOT' => 8,
    'JSON_FORCE_OBJECT' => 16,
    'JSON_NUMERIC_CHECK' => 32,
    'JSON_UNESCAPED_SLASHES' => 64,
    'JSON_PRETTY_PRINT' => 128,
    'JSON_UNESCAPED_UNICODE' => 256,
    'JSON_PARTIAL_OUTPUT_ON_ERROR' => 512,
    'JSON_PRESERVE_ZERO_FRACTION' => 1024,
    'JSON_UNESCAPED_LINE_TERMINATORS' => 2048,
    'JSON_INVALID_UTF8_IGNORE' => 1048576,
    'JSON_INVALID_UTF8_SUBSTITUTE' => 2097152,
    'JSON_BIGINT_AS_STRING' => 2,
    'JSON_THROW_ON_ERROR' => 4194304,
];

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(jsonbite_main($argv));
}

function jsonbite_main(array $argv): int
{
    $opts = jsonbite_parse_args($argv);
    if ($opts['error'] !== null) {
        fwrite(STDERR, $opts['error'] . PHP_EOL);
        return 2;
    }
    if ($opts['help']) {
        fwrite(STDOUT, jsonbite_help($opts['lang']));
        return 0;
    }
    if ($opts['self']) {
        return jsonbite_self_test();
    }
    if ($opts['prove']) {
        return jsonbite_prove($opts['lang'], jsonbite_color($opts));
    }
    if ($opts['paths'] === []) {
        fwrite(STDERR, jsonbite_t($opts['lang'], 'need-path') . PHP_EOL);
        return 2;
    }

    $findings = [];
    foreach ($opts['paths'] as $path) {
        if (!file_exists($path)) {
            fwrite(STDERR, jsonbite_t($opts['lang'], 'not-found', ['path' => $path]) . PHP_EOL);
            return 2;
        }
        foreach (jsonbite_collect($path) as $file) {
            $code = jsonbite_read($file);
            if ($code === null) {
                fwrite(STDERR, jsonbite_t($opts['lang'], 'unreadable', ['path' => $file]) . PHP_EOL);
                continue;
            }
            foreach (jsonbite_analyze($code) as $finding) {
                $finding['file'] = $file;
                $findings[] = $finding;
            }
        }
    }

    $findings = jsonbite_filter($findings, $opts['min'], $opts['ignore']);
    jsonbite_emit($findings, $opts);

    return $findings === [] ? 0 : 1;
}

/**
 * @return array{
 *   help: bool, prove: bool, self: bool, json: bool, noColor: bool,
 *   lang: string, min: string, ignore: list<string>, paths: list<string>,
 *   error: ?string
 * }
 */
function jsonbite_parse_args(array $argv): array
{
    $opts = [
        'help' => false,
        'prove' => false,
        'self' => false,
        'json' => false,
        'noColor' => false,
        'lang' => jsonbite_default_lang(),
        'min' => 'high',
        'ignore' => [],
        'paths' => [],
        'error' => null,
    ];

    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if ($arg === '--') {
            for ($j = $i + 1; $j < $count; $j++) {
                $opts['paths'][] = $argv[$j];
            }
            break;
        }
        if ($arg === '--help' || $arg === '-h') {
            $opts['help'] = true;
            continue;
        }
        if ($arg === '--prove') {
            $opts['prove'] = true;
            continue;
        }
        if ($arg === '--self-test') {
            $opts['self'] = true;
            continue;
        }
        if ($arg === '--json') {
            $opts['json'] = true;
            continue;
        }
        if ($arg === '--no-color') {
            $opts['noColor'] = true;
            continue;
        }
        if ($arg === '--lang' || str_starts_with($arg, '--lang=')) {
            $value = jsonbite_opt_value($argv, $i, '--lang');
            if ($value === null || !in_array($value, ['fr', 'en'], true)) {
                $opts['error'] = 'lang: fr|en';
                return $opts;
            }
            $opts['lang'] = $value;
            continue;
        }
        if ($arg === '--min' || str_starts_with($arg, '--min=')) {
            $value = jsonbite_opt_value($argv, $i, '--min');
            if ($value === null || !isset(JSONBITE_RANK[$value])) {
                $opts['error'] = 'min: high|medium|low';
                return $opts;
            }
            $opts['min'] = $value;
            continue;
        }
        if ($arg === '--ignore' || str_starts_with($arg, '--ignore=')) {
            $value = jsonbite_opt_value($argv, $i, '--ignore');
            if ($value === null) {
                $opts['error'] = 'ignore: rule,rule';
                return $opts;
            }
            foreach (explode(',', $value) as $rule) {
                $rule = trim($rule);
                if ($rule !== '') {
                    $opts['ignore'][] = $rule;
                }
            }
            continue;
        }
        if (str_starts_with($arg, '-')) {
            $opts['error'] = 'unknown option: ' . $arg;
            return $opts;
        }
        $opts['paths'][] = $arg;
    }

    return $opts;
}

function jsonbite_opt_value(array $argv, int &$i, string $name): ?string
{
    $arg = $argv[$i];
    $prefix = $name . '=';
    if (str_starts_with($arg, $prefix)) {
        return substr($arg, strlen($prefix));
    }
    if ($arg === $name) {
        $i++;
        return $argv[$i] ?? null;
    }

    return null;
}

function jsonbite_default_lang(): string
{
    $lang = getenv('LC_ALL') ?: getenv('LC_MESSAGES') ?: getenv('LANG') ?: '';
    $lang = strtolower((string) $lang);

    return str_starts_with($lang, 'fr') ? 'fr' : 'en';
}

/**
 * @return list<string>
 */
function jsonbite_collect(string $path): array
{
    if (is_file($path)) {
        return [$path];
    }
    if (in_array(basename($path), JSONBITE_SKIP_DIRS, true)) {
        return [];
    }

    $out = [];
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );
    } catch (UnexpectedValueException) {
        return [];
    }
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }
        $full = $file->getPathname();
        $parts = preg_split('#[\\\\/]#', $full) ?: [];
        $skip = false;
        foreach ($parts as $part) {
            if (in_array($part, JSONBITE_SKIP_DIRS, true)) {
                $skip = true;
                break;
            }
        }
        if ($skip) {
            continue;
        }
        $ext = strtolower($file->getExtension());
        if (!in_array($ext, JSONBITE_EXTS, true)) {
            continue;
        }
        $out[] = $full;
    }
    sort($out);

    return $out;
}

function jsonbite_read(string $path): ?string
{
    if (!is_readable($path)) {
        return null;
    }
    $size = filesize($path);
    if ($size !== false && $size > 2_000_000) {
        return null;
    }
    $code = file_get_contents($path);
    if ($code === false || str_contains($code, "\0")) {
        return null;
    }

    return $code;
}

/**
 * @return list<array{rule: string, severity: string, line: int, snippet: string, detail: string}>
 */
function jsonbite_analyze(string $code): array
{
    $tokens = token_get_all($code);
    $lines = preg_split("/\R/", $code) ?: [];
    $findings = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token)) {
            continue;
        }
        if (jsonbite_is_numeric_name($token)) {
            $lineNo = (int) $token[2];
            $snippet = trim((string) ($lines[$lineNo - 1] ?? ''));
            if (!str_contains($snippet, 'jsonbite:ignore')) {
                $findings[] = [
                    'rule' => 'numeric-check',
                    'severity' => 'high',
                    'line' => $lineNo,
                    'snippet' => $snippet,
                    'detail' => 'name',
                ];
            }
            continue;
        }

        if (!jsonbite_is_encode_call($tokens, $i)) {
            continue;
        }
        $callLine = (int) $token[2];
        $args = jsonbite_call_args($tokens, $i);
        $flags = $args[1] ?? null;
        if ($flags === null || $flags === []) {
            continue;
        }
        if (jsonbite_tokens_have_name($flags)) {
            continue;
        }
        $flags = jsonbite_strip_named($flags);
        $cursor = 0;
        $end = count($flags);
        $folded = jsonbite_fold_expr($flags, $cursor, $end, 0);
        $clean = $folded !== null && $cursor === $end;
        if ($clean && ($folded & JSONBITE_BIT) === JSONBITE_BIT) {
            $bad = jsonbite_bit_token($flags) ?? $token;
            $lineNo = (int) (is_array($bad) ? $bad[2] : $callLine);
            $snippet = trim((string) ($lines[$lineNo - 1] ?? ''));
            if (!str_contains($snippet, 'jsonbite:ignore')) {
                $findings[] = [
                    'rule' => 'numeric-bit',
                    'severity' => 'high',
                    'line' => $lineNo,
                    'snippet' => $snippet,
                    'detail' => (string) $folded,
                ];
            }
            continue;
        }
        if (!$clean) {
            $lineNo = jsonbite_token_line($flags[0] ?? $token, $callLine);
            $snippet = trim((string) ($lines[$lineNo - 1] ?? ''));
            if (!str_contains($snippet, 'jsonbite:ignore')) {
                $findings[] = [
                    'rule' => 'numeric-dynamic',
                    'severity' => 'medium',
                    'line' => $lineNo,
                    'snippet' => $snippet,
                    'detail' => '',
                ];
            }
        }
    }

    return jsonbite_dedupe($findings);
}

function jsonbite_is_numeric_name(array $token): bool
{
    $text = ltrim($token[1], '\\');

    return ($token[0] === T_STRING || $token[0] === T_NAME_FULLY_QUALIFIED)
        && $text === 'JSON_NUMERIC_CHECK';
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_is_encode_call(array $tokens, int $index): bool
{
    $token = $tokens[$index];
    if (!is_array($token)) {
        return false;
    }
    $name = $token[1];
    if ($token[0] === T_NAME_FULLY_QUALIFIED) {
        return $name === '\\json_encode';
    }
    if ($token[0] !== T_STRING || strcasecmp($name, 'json_encode') !== 0) {
        return false;
    }
    $prev = jsonbite_prev($tokens, $index);
    if ($prev === null) {
        return true;
    }
    if (!is_array($prev)) {
        return true;
    }

    return !in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_NS_SEPARATOR], true);
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_prev(array $tokens, int $index): mixed
{
    for ($j = $index - 1; $j >= 0; $j--) {
        if (!jsonbite_ignorable($tokens[$j])) {
            return $tokens[$j];
        }
    }

    return null;
}

function jsonbite_ignorable(mixed $token): bool
{
    return is_array($token) && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT);
}

/**
 * @param list<mixed> $tokens
 * @return list<list<mixed>>
 */
function jsonbite_call_args(array $tokens, int $index): array
{
    $count = count($tokens);
    $j = $index + 1;
    while ($j < $count && jsonbite_ignorable($tokens[$j])) {
        $j++;
    }
    if ($j >= $count || $tokens[$j] !== '(') {
        return [];
    }
    $j++;
    $depth = 0;
    $args = [[]];
    $seen = false;
    for (; $j < $count; $j++) {
        $token = $tokens[$j];
        if (jsonbite_ignorable($token)) {
            continue;
        }
        $text = is_array($token) ? $token[1] : $token;
        if (($text === '(' || $text === '[' || $text === '{') && $depth >= 0) {
            $depth++;
            $args[array_key_last($args)][] = $token;
            $seen = true;
            continue;
        }
        if ($text === ')' || $text === ']' || $text === '}') {
            if ($depth === 0 && $text === ')') {
                break;
            }
            if ($depth > 0) {
                $depth--;
            }
            $args[array_key_last($args)][] = $token;
            $seen = true;
            continue;
        }
        if ($text === ',' && $depth === 0) {
            $args[] = [];
            $seen = true;
            continue;
        }
        $args[array_key_last($args)][] = $token;
        $seen = true;
    }
    if (!$seen) {
        return [];
    }
    if ($args !== [] && $args[array_key_last($args)] === []) {
        array_pop($args);
    }

    return $args;
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_tokens_have_name(array $tokens): bool
{
    foreach ($tokens as $token) {
        if (is_array($token) && jsonbite_is_numeric_name($token)) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<mixed> $tokens
 * @return list<mixed>
 */
function jsonbite_strip_named(array $tokens): array
{
    if (count($tokens) >= 2 && is_array($tokens[0]) && $tokens[0][0] === T_STRING && $tokens[1] === ':') {
        return array_slice($tokens, 2);
    }

    return $tokens;
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_fold_expr(array $tokens, int &$i, int $end, int $minPrec): ?int
{
    $value = jsonbite_fold_unary($tokens, $i, $end);
    if ($value === null) {
        return null;
    }
    while ($i < $end) {
        $op = $tokens[$i];
        if (!is_string($op) || !isset(JSONBITE_PREC[$op])) {
            break;
        }
        $prec = JSONBITE_PREC[$op];
        if ($prec < $minPrec) {
            break;
        }
        $i++;
        $right = jsonbite_fold_expr($tokens, $i, $end, $prec + 1);
        if ($right === null) {
            return null;
        }
        $value = match ($op) {
            '|' => $value | $right,
            '^' => $value ^ $right,
            '&' => $value & $right,
            default => null,
        };
        if ($value === null) {
            return null;
        }
    }

    return $value;
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_fold_unary(array $tokens, int &$i, int $end): ?int
{
    if ($i >= $end) {
        return null;
    }
    $token = $tokens[$i];
    if ($token === '(') {
        $i++;
        $value = jsonbite_fold_expr($tokens, $i, $end, 0);
        if ($value === null || $i >= $end || $tokens[$i] !== ')') {
            return null;
        }
        $i++;

        return $value;
    }
    if ($token === '+' || $token === '-' || $token === '~') {
        $op = $token;
        $i++;
        $value = jsonbite_fold_unary($tokens, $i, $end);
        if ($value === null) {
            return null;
        }

        return match ($op) {
            '+' => +$value,
            '-' => -$value,
            '~' => ~$value,
            default => null,
        };
    }
    if (!is_array($token)) {
        return null;
    }
    if ($token[0] === T_LNUMBER) {
        $i++;

        return jsonbite_parse_int($token[1]);
    }
    if ($token[0] === T_STRING || $token[0] === T_NAME_FULLY_QUALIFIED) {
        $name = ltrim($token[1], '\\');
        if (!isset(JSONBITE_FLAGS[$name])) {
            return null;
        }
        $i++;

        return JSONBITE_FLAGS[$name];
    }

    return null;
}

function jsonbite_parse_int(string $raw): ?int
{
    $text = str_replace('_', '', $raw);
    if ($text === '' || preg_match('/^(?:0x[0-9a-f]+|0b[01]+|0o[0-7]+|[0-9]+)$/i', $text) !== 1) {
        return null;
    }
    if (preg_match('/^0x/i', $text) === 1 || preg_match('/^0b/i', $text) === 1) {
        return intval($text, 0);
    }
    if (preg_match('/^0o([0-7]+)$/i', $text, $match) === 1) {
        return intval($match[1], 8);
    }
    if (preg_match('/^0[0-7]+$/', $text) === 1) {
        return intval($text, 8);
    }
    if ($text[0] === '0' && strlen($text) > 1) {
        return null;
    }

    return intval($text, 10);
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_bit_token(array $tokens): mixed
{
    $cursor = 0;
    $end = count($tokens);
    $found = jsonbite_bit_token_at($tokens, $cursor, $end, 0);

    return $found;
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_bit_token_at(array $tokens, int &$i, int $end, int $minPrec): mixed
{
    $hit = jsonbite_bit_unary($tokens, $i, $end);
    if ($i > $end) {
        return $hit;
    }
    while ($i < $end && is_string($tokens[$i] ?? null) && isset(JSONBITE_PREC[$tokens[$i]])) {
        $prec = JSONBITE_PREC[$tokens[$i]];
        if ($prec < $minPrec) {
            break;
        }
        $i++;
        $right = jsonbite_bit_token_at($tokens, $i, $end, $prec + 1);
        $hit = $hit ?? $right;
    }

    return $hit;
}

/**
 * @param list<mixed> $tokens
 */
function jsonbite_bit_unary(array $tokens, int &$i, int $end): mixed
{
    if ($i >= $end) {
        return null;
    }
    $token = $tokens[$i];
    if ($token === '(') {
        $i++;
        $hit = jsonbite_bit_token_at($tokens, $i, $end, 0);
        if ($i < $end && $tokens[$i] === ')') {
            $i++;
        }

        return $hit;
    }
    if ($token === '+' || $token === '-' || $token === '~') {
        $i++;

        return jsonbite_bit_unary($tokens, $i, $end);
    }
    if (is_array($token) && $token[0] === T_LNUMBER) {
        $i++;
        $value = jsonbite_parse_int($token[1]);
        if ($value !== null && ($value & JSONBITE_BIT) === JSONBITE_BIT) {
            return $token;
        }

        return null;
    }
    if (is_array($token) && ($token[0] === T_STRING || $token[0] === T_NAME_FULLY_QUALIFIED)) {
        $i++;
        $name = ltrim($token[1], '\\');
        $value = JSONBITE_FLAGS[$name] ?? null;
        if ($value !== null && ($value & JSONBITE_BIT) === JSONBITE_BIT) {
            return $token;
        }

        return null;
    }
    $i++;

    return null;
}

function jsonbite_token_line(mixed $token, int $fallback): int
{
    return is_array($token) ? (int) $token[2] : $fallback;
}

/**
 * @param list<array{rule: string, severity: string, line: int, snippet: string, detail: string}> $findings
 * @return list<array{rule: string, severity: string, line: int, snippet: string, detail: string}>
 */
function jsonbite_dedupe(array $findings): array
{
    $seen = [];
    $out = [];
    foreach ($findings as $finding) {
        $key = $finding['rule'] . '|' . $finding['line'] . '|' . $finding['snippet'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $finding;
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $findings
 * @param list<string> $ignore
 * @return list<array<string, mixed>>
 */
function jsonbite_filter(array $findings, string $min, array $ignore): array
{
    $floor = JSONBITE_RANK[$min];
    $out = [];
    foreach ($findings as $finding) {
        if (in_array($finding['rule'], $ignore, true)) {
            continue;
        }
        $rank = JSONBITE_RANK[$finding['severity']] ?? 0;
        if ($rank >= $floor) {
            $out[] = $finding;
        }
    }

    return $out;
}

/**
 * @param array<string, mixed> $opts
 */
function jsonbite_emit(array $findings, array $opts): void
{
    if ($opts['json']) {
        $rows = [];
        foreach ($findings as $finding) {
            $rows[] = [
                'file' => $finding['file'],
                'line' => $finding['line'],
                'rule' => $finding['rule'],
                'severity' => $finding['severity'],
                'snippet' => $finding['snippet'],
                'message' => jsonbite_message($opts['lang'], $finding),
                'fix' => jsonbite_fix($opts['lang'], $finding),
            ];
        }
        fwrite(STDOUT, json_encode(['count' => count($rows), 'findings' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        return;
    }

    $lang = $opts['lang'];
    $color = jsonbite_color($opts);
    if ($findings === []) {
        fwrite(STDOUT, jsonbite_t($lang, 'clean') . PHP_EOL);
        return;
    }

    fwrite(STDOUT, jsonbite_t($lang, 'title') . PHP_EOL . PHP_EOL);
    $file = null;
    foreach ($findings as $finding) {
        if ($finding['file'] !== $file) {
            if ($file !== null) {
                fwrite(STDOUT, PHP_EOL);
            }
            $file = $finding['file'];
            fwrite(STDOUT, $file . PHP_EOL);
        }
        $severity = strtoupper((string) $finding['severity']);
        $label = jsonbite_paint($color, $finding['severity'], str_pad($severity, 6, ' ', STR_PAD_RIGHT));
        $rule = str_pad((string) $finding['rule'], 16, ' ', STR_PAD_RIGHT);
        $line = str_pad((string) $finding['line'], 4, ' ', STR_PAD_LEFT);
        fwrite(STDOUT, '  ' . $label . '  ' . $rule . ' ' . $line . '  ' . $finding['snippet'] . PHP_EOL);
        fwrite(STDOUT, '          ' . jsonbite_message($lang, $finding) . PHP_EOL);
        fwrite(STDOUT, '          → ' . jsonbite_fix($lang, $finding) . PHP_EOL);
    }
    fwrite(STDOUT, PHP_EOL . jsonbite_t($lang, 'summary', ['count' => (string) count($findings)]) . PHP_EOL);
}

/**
 * @param array<string, mixed> $opts
 */
function jsonbite_color(array $opts): bool
{
    if ($opts['noColor'] || $opts['json']) {
        return false;
    }
    if (getenv('NO_COLOR') !== false && getenv('NO_COLOR') !== '') {
        return false;
    }

    return function_exists('stream_isatty') && stream_isatty(STDOUT);
}

function jsonbite_paint(bool $color, string $severity, string $text): string
{
    if (!$color) {
        return $text;
    }
    $code = $severity === 'high' ? '31' : '33';

    return "\033[" . $code . "m" . $text . "\033[0m";
}

/**
 * @param array<string, mixed> $finding
 */
function jsonbite_message(string $lang, array $finding): string
{
    return match ($finding['rule']) {
        'numeric-bit' => jsonbite_t($lang, 'msg-bit', ['value' => (string) $finding['detail']]),
        'numeric-dynamic' => jsonbite_t($lang, 'msg-dynamic'),
        default => jsonbite_t($lang, 'msg-name'),
    };
}

/**
 * @param array<string, mixed> $finding
 */
function jsonbite_fix(string $lang, array $finding): string
{
    return match ($finding['rule']) {
        'numeric-dynamic' => jsonbite_t($lang, 'fix-dynamic'),
        default => jsonbite_t($lang, 'fix-name'),
    };
}

/**
 * @param array<string, string> $vars
 */
function jsonbite_t(string $lang, string $key, array $vars = []): string
{
    $messages = [
        'fr' => [
            'title' => 'jsonbite — le drapeau qui mange le 0',
            'clean' => 'Rien. Pas de JSON_NUMERIC_CHECK.',
            'need-path' => 'Indique un fichier ou un dossier. php jsonbite.php --help',
            'not-found' => 'Introuvable : {path}',
            'unreadable' => 'Illisible : {path}',
            'summary' => '{count} finding(s).',
            'msg-name' => 'JSON_NUMERIC_CHECK convertit toute chaîne numérique. "0612345678" devient 612345678, "+237…" perd le +.',
            'msg-bit' => 'Ce json_encode passe {value}. Le bit 32 est JSON_NUMERIC_CHECK, même sans le nom.',
            'msg-dynamic' => 'Les drapeaux de json_encode viennent d\'une variable. Le bit 32 peut y être.',
            'fix-name' => 'Retire ce drapeau. Laisse le téléphone en chaîne. Caste seulement les vrais nombres : $row[\'id\'] = (int) $row[\'id\'].',
            'fix-dynamic' => 'Écris les drapeaux en littéral, sans le bit 32.',
            'prove-head' => 'Preuve, sur ce PHP {version} :',
            'prove-bad' => 'avec le drapeau',
            'prove-good' => 'sans le drapeau',
            'prove-tail' => 'Le 0 et le + ne reviennent pas. Un code postal "00100" part en 100, un prix "19.90" en 19.9. "CM-0612" et "06 12 34" restent des chaînes : PHP ne les voit pas comme des nombres.',
        ],
        'en' => [
            'title' => 'jsonbite — the flag that eats the leading zero',
            'clean' => 'Clean. No JSON_NUMERIC_CHECK.',
            'need-path' => 'Give a file or directory. php jsonbite.php --help',
            'not-found' => 'Not found: {path}',
            'unreadable' => 'Unreadable: {path}',
            'summary' => '{count} finding(s).',
            'msg-name' => 'JSON_NUMERIC_CHECK converts every numeric string. "0612345678" becomes 612345678, "+237…" loses the +.',
            'msg-bit' => 'This json_encode passes {value}. Bit 32 is JSON_NUMERIC_CHECK, even without the name.',
            'msg-dynamic' => 'json_encode flags come from a variable. Bit 32 may be set.',
            'fix-name' => 'Drop the flag. Keep the phone as a string. Cast only real numbers: $row[\'id\'] = (int) $row[\'id\'].',
            'fix-dynamic' => 'Pass literal flags, without bit 32.',
            'prove-head' => 'Proof, on this PHP {version}:',
            'prove-bad' => 'with the flag',
            'prove-good' => 'without the flag',
            'prove-tail' => 'The 0 and the + do not come back. Zip "00100" leaves as 100, price "19.90" as 19.9. "CM-0612" and "06 12 34" stay strings: PHP does not treat them as numbers.',
        ],
    ];
    $text = $messages[$lang][$key] ?? $messages['en'][$key] ?? $key;
    foreach ($vars as $name => $value) {
        $text = str_replace('{' . $name . '}', $value, $text);
    }

    return $text;
}

function jsonbite_help(string $lang): string
{
    if ($lang === 'fr') {
        return <<<'TXT'
jsonbite — le drapeau qui mange le 0

  php jsonbite.php --prove
  php jsonbite.php src/
  php jsonbite.php --json --min=medium app/

JSON_NUMERIC_CHECK transforme "0612345678" en 612345678
et "+237612345678" en 237612345678. Le scanner ne fait que lire.

  --lang=fr|en       langue (défaut : fr si LANG commence par fr)
  --json             sortie JSON
  --min=high         high (défaut), medium, low
  --ignore=regle     tait numeric-check, numeric-bit, numeric-dynamic
  --no-color
  --prove            montre le bug sur ce PHP
  --self-test

Une ligne avec le commentaire jsonbite:ignore est sautée.
vendor/, node_modules/ et .git/ ne sont pas parcourus.
Un fichier passé explicitement est lu quand même.

TXT;
    }

    return <<<'TXT'
jsonbite — the flag that eats the leading zero

  php jsonbite.php --prove
  php jsonbite.php src/
  php jsonbite.php --json --min=medium app/

JSON_NUMERIC_CHECK turns "0612345678" into 612345678
and "+237612345678" into 237612345678. The scanner only reads.

  --lang=fr|en       language (default: fr when LANG starts with fr)
  --json             JSON output
  --min=high         high (default), medium, low
  --ignore=rule      silence numeric-check, numeric-bit, numeric-dynamic
  --no-color
  --prove            show the bug on this PHP
  --self-test

A line containing the comment jsonbite:ignore is skipped.
vendor/, node_modules/ and .git/ are not walked.
A file passed explicitly is still read.

TXT;
}

function jsonbite_flag(): int
{
    return (int) constant('JSON_' . 'NUMERIC_CHECK');
}

function jsonbite_eval(string $code): mixed
{
    return eval($code);
}

/**
 * @return array<string, string>
 */
function jsonbite_samples(int $flag): array
{
    $encode = static function (string $value, int $flags): string {
        $literal = var_export($value, true);
        $encoded = jsonbite_eval('return json_encode(' . $literal . ', ' . $flags . ');');
        if (!is_string($encoded)) {
            return '';
        }

        return $encoded;
    };

    return [
        'bad-phone' => $encode('0612345678', $flag),
        'bad-intl' => $encode('+237612345678', $flag),
        'bad-zip' => $encode('00100', $flag),
        'bad-price' => $encode('19.90', $flag),
        'good-phone' => $encode('0612345678', 0),
        'good-intl' => $encode('+237612345678', 0),
        'good-zip' => $encode('00100', 0),
        'good-space' => $encode('06 12 34 56 78', $flag),
        'good-ref' => $encode('CM-0612', $flag),
    ];
}

function jsonbite_prove(string $lang, bool $color): int
{
    $samples = jsonbite_samples(jsonbite_flag());
    $paint = static function (string $text) use ($color): string {
        return $color ? "\033[1m" . $text . "\033[0m" : $text;
    };
    $out = [];
    $out[] = jsonbite_t($lang, 'prove-head', ['version' => PHP_VERSION]);
    $out[] = '';
    $out[] = '  ' . $paint(jsonbite_t($lang, 'prove-bad'));
    $out[] = '    "0612345678"      → ' . $samples['bad-phone'];
    $out[] = '    "+237612345678"   → ' . $samples['bad-intl'];
    $out[] = '    "00100"           → ' . $samples['bad-zip'];
    $out[] = '    "19.90"           → ' . $samples['bad-price'];
    $out[] = '';
    $out[] = '  ' . $paint(jsonbite_t($lang, 'prove-good'));
    $out[] = '    "0612345678"      → ' . $samples['good-phone'];
    $out[] = '    "+237612345678"   → ' . $samples['good-intl'];
    $out[] = '    "00100"           → ' . $samples['good-zip'];
    $out[] = '';
    $out[] = '  ' . jsonbite_t($lang, 'prove-tail');
    $out[] = '    "06 12 34 56 78"  → ' . $samples['good-space'];
    $out[] = '    "CM-0612"         → ' . $samples['good-ref'];
    fwrite(STDOUT, implode(PHP_EOL, $out) . PHP_EOL);

    return 0;
}

function jsonbite_self_test(): int
{
    $fail = static function (string $message): int {
        fwrite(STDERR, 'jsonbite self-test: ' . $message . PHP_EOL);
        return 1;
    };

    $flag = jsonbite_flag();
    if ($flag !== 32) {
        return $fail('flag value drifted: ' . $flag);
    }
    $samples = jsonbite_samples($flag);
    $expect = [
        'bad-phone' => '612345678',
        'bad-intl' => '237612345678',
        'bad-zip' => '100',
        'bad-price' => '19.9',
        'good-phone' => '"0612345678"',
        'good-intl' => '"+237612345678"',
        'good-zip' => '"00100"',
        'good-space' => '"06 12 34 56 78"',
        'good-ref' => '"CM-0612"',
    ];
    foreach ($expect as $key => $value) {
        if (($samples[$key] ?? null) !== $value) {
            return $fail($key . ' got ' . var_export($samples[$key] ?? null, true));
        }
    }

    $root = __DIR__;
    $buggy = $root . '/examples/buggy.php';
    $safe = $root . '/examples/safe.php';
    $fixed = $root . '/examples/fixed.php';
    $medium = $root . '/examples/medium.php';
    $vendor = $root . '/examples/vendor/trap.php';
    foreach ([$buggy, $safe, $fixed, $medium, $vendor] as $path) {
        if (!is_file($path)) {
            return $fail('missing ' . $path);
        }
    }

    $buggyCode = (string) file_get_contents($buggy);
    $findings = jsonbite_analyze($buggyCode);
    $high = jsonbite_filter($findings, 'high', []);
    $needles = [
        'numeric-check' => [
            'return json_encode($row, JSON_NUMERIC_CHECK);',
            'JSON_UNESCAPED_UNICODE | JSON_NUMERIC_CHECK',
            '\\JSON_NUMERIC_CHECK',
            '$flags = JSON_NUMERIC_CHECK | JSON_THROW_ON_ERROR;',
        ],
        'numeric-bit' => [
            "json_encode(['sku' => '00042'], 32)",
            '32 | 256',
            'flags: (32)',
        ],
    ];
    foreach ($needles as $rule => $snippets) {
        foreach ($snippets as $snippet) {
            $hit = false;
            foreach ($high as $finding) {
                if ($finding['rule'] === $rule && str_contains((string) $finding['snippet'], $snippet)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return $fail('missing ' . $rule . ' for ' . $snippet);
            }
        }
    }
    foreach ($high as $finding) {
        if (str_contains((string) $finding['snippet'], 'jsonbite:ignore')) {
            return $fail('ignore comment was reported');
        }
        if (str_contains((string) $finding['snippet'], 'remember:')) {
            return $fail('string mention was reported');
        }
    }

    if (jsonbite_filter(jsonbite_analyze((string) file_get_contents($safe)), 'high', []) !== []) {
        return $fail('safe.php was not silent');
    }
    if (jsonbite_filter(jsonbite_analyze((string) file_get_contents($fixed)), 'high', []) !== []) {
        return $fail('fixed.php was not silent');
    }
    if (jsonbite_filter(jsonbite_analyze((string) file_get_contents(__FILE__)), 'high', []) !== []) {
        return $fail('jsonbite.php flagged itself');
    }
    $mediumHigh = jsonbite_filter(jsonbite_analyze((string) file_get_contents($medium)), 'high', []);
    $mediumAll = jsonbite_filter(jsonbite_analyze((string) file_get_contents($medium)), 'medium', []);
    if ($mediumHigh !== [] || count($mediumAll) !== 1 || $mediumAll[0]['rule'] !== 'numeric-dynamic') {
        return $fail('medium.php did not yield one dynamic finding');
    }

    $inline = [
        '<?php json_encode($a, 0o40);' => 'numeric-bit',
        '<?php json_encode($a, 032);' => null,
        '<?php json_encode($a, 256 | 64);' => null,
        '<?php json_encode($a, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);' => null,
        '<?php json_encode($a, $flags);' => 'numeric-dynamic',
        '<?php Foo\\json_encode($a, 32);' => null,
        '<?php \\json_encode($a, 32);' => 'numeric-bit',
    ];
    foreach ($inline as $code => $rule) {
        $got = jsonbite_filter(jsonbite_analyze($code), 'medium', []);
        if ($rule === null && $got !== []) {
            return $fail('false positive on ' . $code);
        }
        if ($rule !== null && (count($got) !== 1 || $got[0]['rule'] !== $rule)) {
            return $fail('expected ' . $rule . ' on ' . $code);
        }
    }

    $walked = jsonbite_collect($root . '/examples');
    foreach ($walked as $path) {
        if (str_contains($path, 'vendor')) {
            return $fail('vendor was walked: ' . $path);
        }
    }
    if (jsonbite_collect($vendor) === []) {
        return $fail('explicit vendor file was skipped');
    }

    $fixedOut = jsonbite_exec($fixed);
    if ($fixedOut['code'] !== 0 || !str_contains($fixedOut['out'], '"0612345678"') || !str_contains($fixedOut['out'], '"+237612345678"') || !str_contains($fixedOut['out'], '"00100"') || !str_contains($fixedOut['out'], '"id":1042')) {
        return $fail('fixed.php output drifted: ' . $fixedOut['out'] . $fixedOut['err']);
    }
    $buggyOut = jsonbite_exec($buggy);
    if ($buggyOut['code'] !== 0 || !str_contains($buggyOut['out'], '612345678') || !str_contains($buggyOut['out'], '237612345678')) {
        return $fail('buggy.php did not show the bite');
    }

    $scanSafe = jsonbite_run(['--lang=en', $safe]);
    if ($scanSafe['code'] !== 0 || !str_contains($scanSafe['out'], 'Clean.')) {
        return $fail('scan safe exit ' . $scanSafe['code'] . ' ' . $scanSafe['out']);
    }
    $scanBuggy = jsonbite_run(['--lang=fr', '--no-color', $buggy]);
    if ($scanBuggy['code'] !== 1 || !str_contains($scanBuggy['out'], 'numeric-check') || !str_contains($scanBuggy['out'], 'numeric-bit')) {
        return $fail('scan buggy exit ' . $scanBuggy['code']);
    }
    $scanJson = jsonbite_run(['--json', '--min=medium', $medium]);
    $decoded = json_decode($scanJson['out'], true);
    if ($scanJson['code'] !== 1 || !is_array($decoded) || ($decoded['count'] ?? 0) !== 1) {
        return $fail('json output invalid');
    }
    $ignored = jsonbite_run(['--ignore=numeric-check,numeric-bit', $buggy]);
    if ($ignored['code'] !== 0) {
        return $fail('ignore did not silence high rules');
    }
    $prove = jsonbite_run(['--prove', '--lang=fr', '--no-color']);
    if ($prove['code'] !== 0 || !str_contains($prove['out'], '612345678') || !str_contains($prove['out'], '"0612345678"') || !str_contains($prove['out'], 'Preuve')) {
        return $fail('prove output drifted');
    }
    $examples = jsonbite_run(['--lang=en', $root . '/examples']);
    if ($examples['code'] !== 1 || str_contains($examples['out'], 'vendor')) {
        return $fail('directory scan leaked vendor or stayed clean');
    }
    $direct = jsonbite_run(['--lang=en', $vendor]);
    if ($direct['code'] !== 1 || !str_contains($direct['out'], 'trap.php')) {
        return $fail('explicit file was not scanned');
    }
    $bad = jsonbite_run(['--lang=zz']);
    if ($bad['code'] !== 2) {
        return $fail('bad lang was accepted');
    }
    $missing = jsonbite_run(['--lang=en', $root . '/nope.php']);
    if ($missing['code'] !== 2) {
        return $fail('missing path was accepted');
    }
    $help = jsonbite_run(['--help', '--lang=en']);
    if ($help['code'] !== 0 || !str_contains($help['out'], 'jsonbite')) {
        return $fail('help failed');
    }

    fwrite(STDOUT, 'jsonbite self-test: ok' . PHP_EOL);

    return 0;
}

/**
 * @return array{code: int, out: string, err: string}
 */
function jsonbite_exec(string $script): array
{
    $binary = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open([$binary, $script], $spec, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['code' => 127, 'out' => '', 'err' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'code' => proc_close($proc),
        'out' => is_string($out) ? $out : '',
        'err' => is_string($err) ? $err : '',
    ];
}

/**
 * @param list<string> $args
 * @return array{code: int, out: string, err: string}
 */
function jsonbite_run(array $args): array
{
    $binary = PHP_BINARY !== '' ? PHP_BINARY : 'php';
    $command = array_merge([$binary, __FILE__], $args);
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($command, $spec, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['code' => 127, 'out' => '', 'err' => 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return [
        'code' => $code,
        'out' => is_string($out) ? $out : '',
        'err' => is_string($err) ? $err : '',
    ];
}
