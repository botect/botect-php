<?php

declare(strict_types=1);

namespace Botect;

use Botect\Http\Response;
use stdClass;

final readonly class CheckResult
{
    private function __construct(
        public ?string $requestId,
        public string $code,
        public string $reason,
        public ?int $checksUsed,
        public ?string $commitment = null,
        public ?string $event = null,
        public ?string $customName = null,
        public ?string $mode = null,
        public bool $available = false,
        public ?string $decision = null,
        public string $action = 'allow',
        public array $signals = [],
        public ?int $policyVersion = null,
        public ?int $weightSetId = null,
        public ?int $weightVersion = null,
        public ?int $points = null,
        public ?int $challengeAt = null,
    ) {}

    public static function error(?string $id, string $code = 'CHECK_UNAVAILABLE', bool $unknown = false): self
    {
        return new self($id, $code, strtolower($code), $unknown ? null : 0, $unknown ? 'unknown' : null);
    }

    public static function errorCode(int $status, mixed $code, bool $outcome = false): string
    {
        return match ($status) {
            401 => 'UNAUTHENTICATED',
            402 => 'NO_ACTIVE_SUBSCRIPTION',
            404 => $outcome ? 'CHECK_NOT_FOUND' : 'CHECK_UNAVAILABLE',
            409 => in_array($code, $outcome ? ['OUTCOME_EXPIRED', 'OUTCOME_CONFLICT', 'OUTCOME_NOT_ELIGIBLE']
                : ['REQUEST_CONFLICT', 'REQUEST_EXPIRED'], true) ? $code : 'CHECK_UNAVAILABLE',
            413 => 'PAYLOAD_TOO_LARGE',
            415 => 'JSON_REQUIRED',
            422 => $code === 'UNKNOWN_CHECK_EVENT' ? $code : 'INVALID_PAYLOAD',
            429 => 'RATE_LIMITED',
            503 => $code === 'QUOTA_EXHAUSTED' ? $code : 'CHECK_UNAVAILABLE',
            504 => 'CHECK_TIMEOUT',
            default => 'CHECK_UNAVAILABLE',
        };
    }

    public static function parse(#[\SensitiveParameter] Response $response, string $id, string $event, ?string $name): self
    {
        $data = json_decode($response->body);
        $status = $response->status;
        $code = $data->code ?? null;
        $invalid = self::error($id, unknown: true);
        if ($status !== 200 && ! ($status === 409 && $code === 'PROOF_REQUIRED')) {
            $error = self::errorCode($status, $code);
            // Only the API's explicit rollback/timeout/quota response proves zero usage.
            if ($status >= 500 && ($code !== $error || ($data->checks_used ?? null) !== 0
                || ($data->available ?? null) !== false || ($data->action ?? null) !== 'allow'
                || ($data->reason ?? null) !== strtolower($error) || isset($data->commitment))) {
                return $invalid;
            }
            if ($error === 'CHECK_UNAVAILABLE' && $status !== 503) {
                return $invalid;
            }

            return self::error($id, $error);
        }
        if (! $data instanceof stdClass || ($data->request_id ?? null) !== $id || ($data->event ?? null) !== $event
            || ! property_exists($data, 'custom_name') || $data->custom_name !== $name
            || ! property_exists($data, 'decision') || ! self::label($data->reason ?? null)
            || ! is_array($data->signals ?? null)) {
            return $invalid;
        }
        $signals = [];
        foreach ($data->signals as $signal) {
            if (! $signal instanceof stdClass
                || ! self::label($signal->code ?? null)
                || ! self::label($signal->family ?? null)
                || ! self::label($signal->strength ?? null)
                || ! property_exists($signal, 'suppression')
                || ($signal->suppression !== null && ! self::label($signal->suppression))
                || ! is_int($signal->weight ?? null) || $signal->weight < 0
                || ! is_int($signal->points ?? null) || $signal->points < 0) {
                return $invalid;
            }
            // Ignore extensions without reflecting arbitrary response data.
            $signals[] = array_intersect_key((array) $signal, array_flip(['code', 'family', 'strength', 'weight', 'points', 'suppression']));
        }
        $mode = $data->mode ?? null;
        $active = in_array($mode, ['observe', 'enforce'], true);
        $completed = $code === 'CHECK_COMPLETED';
        $available = $completed || $code === 'CHECK_BYPASSED';
        if (($data->available ?? null) !== $available || ($data->checks_used ?? null) !== (int) $completed
            || (! $available && ($signals !== [] || $data->decision !== null))) {
            return $invalid;
        }
        $valid = match ($code) {
            'CHECK_COMPLETED' => $active && in_array($data->decision, ['allow', 'challenge', 'refuse'], true)
                && ($data->action ?? null) === ($mode === 'observe' ? 'allow' : $data->decision)
                && self::positive($data->policy_version ?? null) && self::positive($data->weight_set_id ?? null)
                && self::positive($data->weight_version ?? null) && self::positive($data->challenge_at ?? null)
                && is_int($data->points ?? null) && $data->points >= 0,
            'CHECK_BYPASSED' => $active
                && $data->decision === 'allow' && ($data->action ?? null) === 'allow',
            'CHECKS_DISABLED' => $mode === 'off' && ($data->action ?? null) === 'allow',
            'PROOF_REQUIRED' => $status === 409 && $active && ($data->action ?? null) === ($mode === 'observe' ? 'allow' : 'challenge'),
            default => false,
        };
        if (! $valid) {
            return $invalid;
        }

        return new self($id, $code, $data->reason, $data->checks_used, null, $event, $name, $mode,
            $available, $data->decision, $data->action, $signals, $completed ? $data->policy_version : null,
            $completed ? $data->weight_set_id : null, $completed ? $data->weight_version : null,
            $completed ? $data->points : null, $completed ? $data->challenge_at : null);
    }

    private static function positive(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    private static function label(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && ! preg_match('/[@\x00-\x1f\x7f]/', $value);
    }
}
