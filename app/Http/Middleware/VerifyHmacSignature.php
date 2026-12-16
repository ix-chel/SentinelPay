<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates transfer request authenticity, identity, freshness, and replay protection.
 *
 * Transfers may be initiated through two authorized channels:
 *  1. Interactive / User Sessions:
 *     Authenticated via Laravel Sanctum (Authorization: Bearer <token>).
 *     Browser clients do NOT sign with or store shared HMAC secrets.
 *
 *  2. Machine-to-Machine (M2M) API Clients:
 *     Identified via X-Client-Id, validated against per-client signing secret,
 *     timestamp freshness window (±300s), and atomic per-nonce replay prevention.
 *
 * Signature Canonical Format:
 *     HMAC-SHA256("{clientId}\n{timestamp}\n{nonce}\n{rawBody}", secret)
 *
 * Any transfer request lacking a verified identity or failing cryptographic checks
 * is strictly rejected.
 */
class VerifyHmacSignature
{
    /**
     * Freshness tolerance window for request timestamps (5 minutes).
     */
    public const TIMESTAMP_TOLERANCE_SECONDS = 300;

    /**
     * Nonce cache TTL (10 minutes — exceeds timestamp tolerance window).
     */
    public const NONCE_TTL_SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        // ── 1. Check for Bearer token (Interactive / Web / Mobile User) ────────
        if ($bearerToken = $request->bearerToken()) {
            $user = auth('sanctum')->user();

            if (! $user) {
                return response()->json([
                    'status'  => 'error',
                    'error'   => 'UNAUTHORIZED',
                    'message' => 'Invalid or expired Bearer token.',
                ], Response::HTTP_UNAUTHORIZED);
            }

            // Bind authenticated user to request
            $request->setUserResolver(fn () => $user);

            return $next($request);
        }

        // ── 2. Machine-to-Machine (M2M) Request Channel ───────────────────────
        $clientId = $request->header('X-Client-Id');

        if (empty($clientId)) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'UNAUTHORIZED',
                'message' => 'Unauthorized identity. Requests must provide a valid Bearer token or authorized M2M Client ID.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $client = ApiClient::findByClientId($clientId);

        if (! $client || ! $client->is_active) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'UNAUTHORIZED',
                'message' => 'Invalid or inactive M2M client identity.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $signature = $request->header('X-Signature');
        if (empty($signature)) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'MISSING_SIGNATURE',
                'message' => 'All M2M payment requests must include an HMAC-SHA256 signature.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // ── Freshness verification (X-Timestamp) ──────────────────────────────
        $timestamp = $request->header('X-Timestamp');
        if (empty($timestamp) || ! is_numeric($timestamp)) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'MISSING_TIMESTAMP',
                'message' => 'All M2M payment requests must include a valid Unix timestamp in X-Timestamp.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $currentTimestamp = now()->timestamp;
        if (abs($currentTimestamp - (int) $timestamp) > self::TIMESTAMP_TOLERANCE_SECONDS) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'TIMESTAMP_EXPIRED',
                'message' => 'Request timestamp is outside the allowed window (±300 seconds).',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // ── Atomic Nonce Replay Prevention (X-Nonce) ─────────────────────────
        $nonce = $request->header('X-Nonce');
        if (empty($nonce) || strlen($nonce) < 16) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'MISSING_NONCE',
                'message' => 'All M2M payment requests must include an X-Nonce header with at least 16 characters.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $nonceCacheKey = "m2m:nonce:{$clientId}:{$nonce}";
        // Cache::add is atomic across concurrent worker processes
        if (! Cache::add($nonceCacheKey, 1, self::NONCE_TTL_SECONDS)) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'NONCE_REPLAYED',
                'message' => 'Request nonce has already been used. Replay detected.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // ── Canonical signature verification ──────────────────────────────────
        $rawBody = $request->getContent();
        $secret  = $client->secret;

        if (empty($secret)) {
            abort(500, 'M2M client signing secret is not configured.');
        }

        $canonicalString = "{$clientId}\n{$timestamp}\n{$nonce}\n{$rawBody}";
        $expected = hash_hmac('sha256', $canonicalString, $secret);

        // Constant-time signature comparison to eliminate timing side-channels
        if (! hash_equals($expected, $signature)) {
            return response()->json([
                'status'  => 'error',
                'error'   => 'INVALID_SIGNATURE',
                'message' => 'The X-Signature header does not match the request payload.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Bind verified M2M client to request attributes
        $request->attributes->set('m2m_client', $client);

        return $next($request);
    }
}
