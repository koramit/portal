<?php

namespace App\APIs;

use App\Traits\ADFSTokenAuthenticable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HealthcareServiceAPI
{
    use ADFSTokenAuthenticable;

    public function getServices(string $serviceType, ?string $identifier = null): array
    {
        $token = $this->manageADFSToken();
        if (! $token) {
            return ['ok' => false, 'found' => false];
        }

        $query = ['service-type' => $serviceType];
        if ($identifier !== null) {
            $query['identifier'] = $identifier;
        }

        try {
            $response = Http::withToken($token)->get(config('si_dsl.healthcare_service_endpoint'), $query);
        } catch (ConnectionException $e) {
            Log::error('healthcare-service@'.$e->getMessage());

            return ['ok' => false, 'found' => false];
        }

        $body = $response->object();
        if (! $response->successful() || ($body->resourceType ?? null) !== 'Bundle') {
            return ['ok' => false, 'found' => false, 'response' => $body ?? $response->body()];
        }

        if (($body->total ?? count($body->entry ?? [])) === 0) {
            return ['ok' => true, 'found' => false];
        }

        return ['ok' => true, 'found' => true, 'response' => $body];
    }
}
