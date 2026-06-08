<?php

namespace App\Http\Middleware;

use App\Exceptions\IdempotencyKeyRequiredException;
use App\Models\IdempotencyKey;
use App\Services\IdempotencyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces idempotency on mutating money endpoints. Requires an Idempotency-Key header, claims it via
 * the UNIQUE(user_id, key) DB gate, replays the cached response for a completed duplicate, and caches
 * the response of the first successful run. Server errors (5xx) release the claim so a real retry works.
 */
class EnsureIdempotency
{
    public function __construct(private readonly IdempotencyService $service) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        if (! $key) {
            throw new IdempotencyKeyRequiredException();
        }

        $userId = $request->user()->id;
        $hash = $this->requestHash($request);

        $record = $this->service->claim($userId, $key, $hash);

        // Completed duplicate -> replay the cached response verbatim, no money moves.
        if ($record->status === IdempotencyKey::STATUS_COMPLETED) {
            return response()
                ->json($record->response_body ?? [], $record->response_code ?? 200)
                ->header('Idempotent-Replayed', 'true');
        }

        // If the operation throws, release the claim so a legitimate retry is not blocked by a stale
        // 409 for the lock TTL. This is safe: at-most-once money is guaranteed at the transaction level
        // (UNIQUE(initiator_user_id, idempotency_key)), not by this key's lifecycle.
        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (\Throwable $e) {
            $this->service->release($record);

            throw $e;
        }

        $status = $response->getStatusCode();

        if ($status >= 500) {
            $this->service->release($record);

            return $response;
        }

        $body = json_decode($response->getContent() ?: '[]', true) ?? [];
        $this->service->complete($record, $status, $body);

        return $response;
    }

    /** Canonical hash of method + path + sorted body, so key-order differences don't matter. */
    private function requestHash(Request $request): string
    {
        $payload = $request->all();
        $this->ksortRecursive($payload);

        return hash('sha256', $request->method().'|'.$request->path().'|'.json_encode($payload));
    }

    private function ksortRecursive(array &$array): void
    {
        ksort($array);
        foreach ($array as &$value) {
            if (is_array($value)) {
                $this->ksortRecursive($value);
            }
        }
    }
}
