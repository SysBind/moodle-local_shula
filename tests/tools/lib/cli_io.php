<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
/**
 * Input and output shared by the plugin's developer tools.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\devtools;

defined('MOODLE_INTERNAL') || die();

/**
 * Class cli_io
 *
 * The tools are built for agents first: JSON in and out, a schema, field
 * masks, NDJSON for lists, and inputs treated as untrusted. The agent is not
 * a trusted operator.
 */
final class cli_io {
    /**
     * Parses the command line into a command and its options.
     *
     * Options come from --name=value flags, from --json='{...}', or from a
     * JSON object on stdin with --json=-. Flags win over the JSON payload.
     *
     * @param string[] $argv  The arguments, without the script name.
     * @param callable|null $stdin Returns stdin's content (a seam for tests).
     * @return array{0: string, 1: array<string, mixed>} The command and its options.
     * @throws \InvalidArgumentException For a malformed argument or payload.
     */
    public static function parse(array $argv, ?callable $stdin = null): array {
        $command = '';
        $flags = [];
        $payload = null;
        foreach ($argv as $arg) {
            if (strpos($arg, '--') !== 0) {
                if ($command !== '') {
                    throw new \InvalidArgumentException("Unexpected argument '" . self::printable($arg) . "'.");
                }
                $command = self::identifier($arg, 'command');
                continue;
            }
            $parts = explode('=', substr($arg, 2), 2);
            $name = self::identifier($parts[0], 'option');
            $value = $parts[1] ?? true;
            if ($name === 'json') {
                $raw = $value === '-' ? ($stdin ?? fn() => (string)file_get_contents('php://stdin'))() : (string)$value;
                $payload = json_decode($raw, true);
                if (!is_array($payload) || array_is_list($payload) && $payload !== []) {
                    throw new \InvalidArgumentException('The JSON payload must be an object.');
                }
                continue;
            }
            $flags[$name] = $value;
        }
        $options = array_merge($payload ?? [], $flags);
        if (isset($options['command'])) {
            $command = $command !== '' ? $command : self::identifier((string)$options['command'], 'command');
            unset($options['command']);
        }
        return [$command, $options];
    }

    /**
     * Validates a path an agent passed: no control characters, no traversal,
     * no percent-encoding and no query or fragment.
     *
     * @param mixed  $value The path.
     * @param string $name  The option name, for the error.
     * @return string The path.
     * @throws \InvalidArgumentException For an unsafe path.
     */
    public static function path($value, string $name): string {
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException("--{$name} must be a non-empty path.");
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new \InvalidArgumentException("--{$name} contains control characters.");
        }
        if (preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $value)) {
            throw new \InvalidArgumentException("--{$name} must not contain '..'.");
        }
        if (preg_match('/%[0-9a-f]{2}/i', $value)) {
            throw new \InvalidArgumentException("--{$name} must not be percent-encoded.");
        }
        if (strpbrk($value, '?#') !== false) {
            throw new \InvalidArgumentException("--{$name} must not contain '?' or '#'.");
        }
        return $value;
    }

    /**
     * Validates a name: lower-case letters, digits, '_' and '-'.
     *
     * @param string $value The name.
     * @param string $what  What it names, for the error.
     * @return string The name.
     * @throws \InvalidArgumentException For anything else.
     */
    public static function identifier(string $value, string $what): string {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $value)) {
            throw new \InvalidArgumentException("Invalid {$what} '" . self::printable($value) . "'.");
        }
        return $value;
    }

    /**
     * Parses a field mask.
     *
     * @param mixed    $value   The comma-separated fields, or null.
     * @param string[] $allowed The fields that exist.
     * @return string[]|null The fields, or null for all.
     * @throws \InvalidArgumentException For an unknown field.
     */
    public static function fields($value, array $allowed): ?array {
        if ($value === null || $value === true || $value === '') {
            return null;
        }
        $fields = array_values(array_filter(array_map('trim', explode(',', (string)$value))));
        $unknown = array_diff($fields, $allowed);
        if ($unknown) {
            throw new \InvalidArgumentException('Unknown field(s): ' . self::printable(implode(', ', $unknown))
                . '. Allowed: ' . implode(', ', $allowed) . '.');
        }
        return $fields;
    }

    /**
     * Keeps only the masked fields of each row.
     *
     * @param array[]       $rows   The rows.
     * @param string[]|null $fields The fields, or null for all.
     * @return array[] The rows.
     */
    public static function mask(array $rows, ?array $fields): array {
        if ($fields === null) {
            return $rows;
        }
        $keep = array_flip($fields);
        return array_map(fn(array $row) => array_intersect_key($row, $keep), $rows);
    }

    /**
     * Encodes a result as one JSON document, or as NDJSON: one line per item
     * of its list, then a summary line.
     *
     * @param array       $result  The result.
     * @param string|null $listkey The key of the list to stream, for NDJSON.
     * @param bool        $ndjson  Whether to stream.
     * @return string The output.
     */
    public static function encode(array $result, ?string $listkey, bool $ndjson): string {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        if (!$ndjson || $listkey === null || !isset($result[$listkey]) || !is_array($result[$listkey])) {
            return json_encode($result, $flags | JSON_PRETTY_PRINT) . "\n";
        }
        $out = '';
        foreach ($result[$listkey] as $item) {
            $out .= json_encode(['type' => 'item', 'item' => $item], $flags) . "\n";
        }
        unset($result[$listkey]);
        return $out . json_encode(['type' => 'summary'] + $result, $flags) . "\n";
    }

    /**
     * Builds the error document.
     *
     * @param string $code    A stable error code.
     * @param string $message The message.
     * @return array The document.
     */
    public static function error(string $code, string $message): array {
        return ['ok' => false, 'error' => ['code' => $code, 'message' => self::printable($message)]];
    }

    /**
     * Removes control characters from text read from files or arguments, so
     * nothing a scanned file holds can steer a reader of the output.
     *
     * @param string $value The text.
     * @return string The text without control characters, at most 500 bytes.
     */
    public static function printable(string $value): string {
        return substr((string)preg_replace('/[\x00-\x1f\x7f]/', '', $value), 0, 500);
    }
}
