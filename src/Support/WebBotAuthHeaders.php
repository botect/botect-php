<?php

declare(strict_types=1);

namespace Botect\Support;

use Throwable;
use UnexpectedValueException;

/** Select evidence only. Botect independently parses and verifies the signature. */
final class WebBotAuthHeaders
{
    private const EXTRA = ['user-agent', 'accept', 'accept-language', 'accept-encoding'];

    private int $offset = 0;

    private function __construct(private readonly string $input) {}

    /**
     * @param  array<string, string|list<string>>  $headers
     * @return array<string, mixed>|null
     */
    public static function extract(string $method, string $scheme, string $authority, array $headers): ?array
    {
        if ($method !== 'GET' || strcasecmp($scheme, 'https') !== 0) {
            return null;
        }

        $fields = [];
        foreach ($headers as $name => $values) {
            $name = strtolower((string) $name);
            if (in_array($name, ['signature', 'signature-input', 'signature-agent', ...self::EXTRA], true)) {
                // A second spelling of the same name is ambiguous too.
                $fields[$name] = array_key_exists($name, $fields) ? null : $values;
            }
        }
        if (! isset($fields['signature'], $fields['signature-input'], $fields['signature-agent'])) {
            return null;
        }

        try {
            $signature = self::field($fields['signature'], 1024);
            $input = self::field($fields['signature-input'], 4096);
            $agent = self::field($fields['signature-agent'], 512);
            $authority = self::authority($authority);

            $label = (new self(trim($signature, " \t")))->signatureLabel();
            $dictionary = (new self(trim($agent, " \t")))->agent($label);
            $covered = (new self(trim($input, " \t")))->covered($label, $dictionary);
            $components = [];
            foreach ($covered as $name) {
                if (in_array($name, self::EXTRA, true)) {
                    $components[$name] = self::field($fields[$name] ?? null, 1024, allowEmpty: true);
                }
            }

            $payload = [
                'signature' => $signature,
                'signature_input' => $input,
                'signature_agent' => $agent,
                'authority' => $authority,
                'components' => $components,
            ];

            return strlen(json_encode($payload, JSON_THROW_ON_ERROR)) <= 8192 ? $payload : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  list<string>  $allowedHosts */
    public static function hostAllowed(string $authority, array $allowedHosts): bool
    {
        $host = self::hostname(explode(':', $authority, 2)[0]);
        if ($host === null || ! array_is_list($allowedHosts)) {
            return false;
        }

        $matched = false;
        foreach ($allowedHosts as $entry) {
            if (! is_string($entry)) {
                return false;
            }
            $entry = trim($entry, " \t\n\r\v\f");
            $wildcard = str_starts_with($entry, '*.');
            $name = self::hostname($wildcard ? substr($entry, 2) : $entry);
            if ($name === null || ($wildcard && ! str_contains($name, '.'))) {
                return false;
            }
            // Validate the entire list even after a match.
            if ($wildcard ? str_ends_with($host, '.'.$name) : $host === $name) {
                $matched = true;
            }
        }

        return $matched;
    }

    private static function hostname(string $value): ?string
    {
        $name = strtolower(str_ends_with($value, '.') ? substr($value, 0, -1) : $value);
        if ($name === 'localhost' || str_ends_with($name, '.') || ! preg_match('/^[a-z0-9.-]+$/D', $name)
            || ! filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        return $name;
    }

    private static function field(mixed $value, int $limit, bool $allowEmpty = false): string
    {
        if (is_array($value) && count($value) === 1) {
            $value = $value[0] ?? null;
        }
        if (! is_string($value) || strlen($value) > $limit || (! $allowEmpty && trim($value, " \t") === '')
            || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/u', $value) !== 0) {
            throw new UnexpectedValueException;
        }

        return $value;
    }

    private static function authority(string $value): string
    {
        if (strlen($value) > 255 || ! preg_match('/^([a-zA-Z0-9.-]+)(?::([0-9]{1,5}))?$/D', $value, $parts)
            || ! filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new UnexpectedValueException;
        }
        $port = (int) ($parts[2] ?? 443);
        if ($port < 1 || $port > 65535) {
            throw new UnexpectedValueException;
        }

        return strtolower($parts[1]).($port === 443 ? '' : ':'.$port);
    }

    private function signatureLabel(): string
    {
        $label = $this->key();
        $this->requireLiteral('=:');
        $encoded = $this->read('~\G[A-Za-z0-9+/]+={0,2}~');
        $this->requireLiteral(':');
        $this->end();
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || base64_encode($bytes) !== $encoded) {
            throw new UnexpectedValueException;
        }

        return $label;
    }

    private function agent(string $label): bool
    {
        $dictionary = $this->input[0] !== '"';
        if ($dictionary) {
            $this->requireLiteral($label.'=');
        }
        $origin = $this->quoted();
        $this->end();
        if (! preg_match('~^https://([a-zA-Z0-9.-]+)(?::443)?/?$~iD', $origin, $parts)
            || ! filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new UnexpectedValueException;
        }

        return $dictionary;
    }

    /** @return list<string> */
    private function covered(string $label, bool $dictionary): array
    {
        $this->requireLiteral($label.'=(');
        $this->spaces();
        $seen = [];
        while (! $this->take(')')) {
            $name = $this->quoted();
            if (isset($seen[$name]) || count($seen) >= 9
                || ! in_array($name, ['@authority', '@method', '@scheme', 'signature-agent', ...self::EXTRA], true)) {
                throw new UnexpectedValueException;
            }
            $seen[$name] = true;
            if ($this->take(';')) {
                $this->spaces();
                $this->requireLiteral('key=');
                if ($name !== 'signature-agent' || ! $dictionary || $this->quoted() !== $label) {
                    throw new UnexpectedValueException;
                }
            }
            if (($this->input[$this->offset] ?? '') !== ')') {
                $this->requireLiteral(' ');
                $this->spaces();
            }
        }

        $params = [];
        while ($this->take(';')) {
            $this->spaces();
            $key = $this->key();
            if (isset($params[$key])) {
                throw new UnexpectedValueException;
            }
            $this->requireLiteral('=');
            $params[$key] = match ($key) {
                'created', 'expires' => $this->read('/\G[0-9]{1,15}/'),
                'tag', 'nonce', 'alg', 'keyid' => $this->quoted(),
                default => throw new UnexpectedValueException,
            };
        }
        $this->end();
        if (! isset($seen['@authority'], $seen['signature-agent']) || ($params['tag'] ?? null) !== 'web-bot-auth') {
            throw new UnexpectedValueException;
        }

        return array_keys($seen);
    }

    private function key(): string
    {
        return $this->read('/\G[a-z*][a-z0-9_.*-]*/');
    }

    private function quoted(): string
    {
        $this->requireLiteral('"');
        $value = '';
        while (! $this->take('"')) {
            if ($this->take('\\')) {
                $value .= $this->read('/\G["\\\\]/');
            } else {
                $value .= $this->read('/\G[\x20-\x21\x23-\x5b\x5d-\x7e]+/');
            }
        }

        return $value;
    }

    private function read(string $pattern): string
    {
        if (preg_match($pattern, $this->input, $match, 0, $this->offset) !== 1) {
            throw new UnexpectedValueException;
        }
        $this->offset += strlen($match[0]);

        return $match[0];
    }

    private function spaces(): void
    {
        $this->offset += strspn($this->input, ' ', $this->offset);
    }

    private function take(string $character): bool
    {
        if (($this->input[$this->offset] ?? null) !== $character) {
            return false;
        }
        $this->offset++;

        return true;
    }

    private function requireLiteral(string $literal): void
    {
        if (substr($this->input, $this->offset, strlen($literal)) !== $literal) {
            throw new UnexpectedValueException;
        }
        $this->offset += strlen($literal);
    }

    private function end(): void
    {
        if ($this->offset !== strlen($this->input)) {
            throw new UnexpectedValueException;
        }
    }
}
