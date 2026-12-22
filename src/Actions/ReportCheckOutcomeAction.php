<?php

declare(strict_types=1);

namespace Botect\Actions;

use Botect\ApiClient;
use Botect\CheckResult;
use Botect\Support\CheckEvent;
use Botect\Support\CheckRequestId;

final readonly class ReportCheckOutcomeAction
{
    public function __construct(private ApiClient $api) {}

    public function execute(string $requestId, string $status): array
    {
        if (! CheckRequestId::valid($requestId) || ! in_array($status, ['succeeded', 'failed'], true)) {
            return ['code' => 'INVALID_PAYLOAD', 'available' => false];
        }
        $response = $this->api->reportCheckOutcome($requestId, $status);
        $data = json_decode($response->body, true);
        if ($response->status === 200 && is_array($data)
            && ($data['request_id'] ?? null) === $requestId && ($data['status'] ?? null) === $status
            && array_key_exists('custom_name', $data) && CheckEvent::valid($data['event'] ?? null, $data['custom_name'])
            && ($data['checks_used'] ?? null) === 0 && is_string($data['reported_at'] ?? null)
            && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $data['reported_at'])) {
            return array_intersect_key($data, array_flip(['request_id', 'event', 'custom_name', 'status', 'reported_at', 'checks_used']));
        }

        return ['code' => CheckResult::errorCode($response->status, $data['code'] ?? null, true), 'available' => false];
    }
}
