<?php

namespace App\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency for POST requests.
 *
 * The client derives `Idempotency-Key` from the request itself (SHA-256 of user + method + path +
 * canonical body), exactly like a password hash: the same data always gives the same key. So a
 * double click, a retry after a dropped connection, or two tabs all arrive with the same key and
 * the server replays the stored response instead of charging or creating twice.
 *
 * Accepted key formats: 64 hex characters (preferred) or a UUID (older clients).
 *
 * Safety nets on the server:
 *   • the key is namespaced by user, so keys never collide between accounts
 *   • a fingerprint of the real request is stored; the same key with a different body is rejected (422)
 *   • concurrent duplicates wait on a lock, then replay the first request's response
 *   • only 2xx responses are stored, so a failed attempt can be retried with the same data
 *   • records expire (default 24 h; payment prompts pass a short TTL so a genuine re-send works)
 *
 * Usage:  ->middleware('idempotency')        24 h (default)
 *         ->middleware('idempotency:90')     90 seconds
 */
class IdempotencyMiddleware
{
    private const DEFAULT_TTL_SECONDS = 86400;

    public function handle(Request $request, Closure $next, ?string $ttl = null): Response
    {
        if (! $request->isMethod('post')) {
            return $next($request);
        }

        $clientKey = (string) $request->header('Idempotency-Key', '');

        if ($clientKey === '') {
            return $this->reject('Idempotency-Key header is required for POST requests.', 400);
        }

        if (! $this->isValidKey($clientKey)) {
            return $this->reject('Idempotency-Key must be a 64-character SHA-256 hex digest or a UUID.', 422);
        }

        $userId      = auth()->id();
        $storedId    = hash('sha256', ($userId ?? 'guest') . '|' . strtolower($clientKey));
        $fingerprint = $this->fingerprint($request);
        $ttlSeconds  = max(1, (int) ($ttl ?? self::DEFAULT_TTL_SECONDS));

        if ($replay = $this->replay($storedId, $fingerprint)) {
            return $replay;
        }

        $lock = Cache::lock('idem:' . $storedId, 30);

        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            return $this->reject('The same request is still being processed. Please wait a moment.', 409);
        }

        try {
            // Another request may have finished while we waited for the lock.
            if ($replay = $this->replay($storedId, $fingerprint)) {
                return $replay;
            }

            $response = $next($request);

            if ($response instanceof JsonResponse && $response->isSuccessful()) {
                $this->store($storedId, $userId, $fingerprint, $response, $ttlSeconds);
            }

            return $response;
        } finally {
            optional($lock)->release();
        }
    }

    private function isValidKey(string $key): bool
    {
        return Str::isUuid($key) || (bool) preg_match('/^[a-f0-9]{64}$/i', $key);
    }

    /** Stable hash of what the request actually does: method, path and canonicalised input. */
    private function fingerprint(Request $request): string
    {
        $input = $request->all();
        array_walk_recursive($input, function (&$value) {
            if ($value instanceof UploadedFile) {
                $value = 'file:' . $value->getClientOriginalName() . ':' . $value->getSize();
            }
        });

        return hash('sha256', $request->method() . '|' . $request->path() . '|' . json_encode($this->canonical($input)));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return is_scalar($value) || $value === null ? (string) $value : $value;
        }
        $isList = array_is_list($value);
        $out = array_map(fn ($v) => $this->canonical($v), $value);
        if (! $isList) {
            ksort($out);
        }

        return $out;
    }

    private function replay(string $storedId, string $fingerprint): ?JsonResponse
    {
        $record = IdempotencyKey::find($storedId);

        if (! $record) {
            return null;
        }

        if ($record->expires_at && $record->expires_at->isPast()) {
            $record->delete();

            return null;
        }

        if ($record->request_fingerprint && ! hash_equals($record->request_fingerprint, $fingerprint)) {
            return $this->reject('This Idempotency-Key was already used with a different request.', 422);
        }

        return response()->json(json_decode($record->response, true), $record->status_code ?? 200)
            ->header('Idempotency-Replayed', 'true');
    }

    private function store(string $storedId, ?string $userId, string $fingerprint, JsonResponse $response, int $ttl): void
    {
        try {
            IdempotencyKey::updateOrCreate(['id' => $storedId], [
                'user_id'             => $userId,
                'request_fingerprint' => $fingerprint,
                'response'            => json_encode($response->getData(true)),
                'status_code'         => $response->getStatusCode(),
                'expires_at'          => now()->addSeconds($ttl),
            ]);
        } catch (QueryException) {
            // A parallel request stored it first — that copy is the one that will be replayed.
        }
    }

    private function reject(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => null, 'meta' => []], $status);
    }
}
