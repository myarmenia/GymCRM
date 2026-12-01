<?php

namespace App\Services\Audit\Snapshots;

use App\Models\HdmOperation;

class HdmOperationSnapshotFactory
{
    public function make(HdmOperation $operation): array
    {
        return [
            'id' => $operation->id,
            'transaction_type' => $operation->transaction_type,
            'operationable_type' => class_basename($operation->operationable_type),
            'operationable_id' => $operation->operationable_id,
            'status' => $operation->status,
            'crn' => $operation->crn,
            'rseq' => $operation->rseq,
            'error_code' => $this->safeErrorCode($operation->error_message),
        ];
    }

    private function safeErrorCode(mixed $errorMessage): ?string
    {
        $payload = is_string($errorMessage) ? json_decode($errorMessage, true) : null;
        $candidate = data_get($payload, 'error.code')
            ?? data_get($payload, 'error')
            ?? data_get($payload, 'code');

        return is_string($candidate)
            && preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $candidate)
                ? $candidate
                : null;
    }
}
