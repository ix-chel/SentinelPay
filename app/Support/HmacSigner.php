<?php

namespace App\Support;

class HmacSigner
{
    /**
     * Generate canonical M2M authentication headers.
     *
     * Canonical Format:
     *   "{clientId}\n{timestamp}\n{nonce}\n{rawBody}"
     */
    public static function createHeaders(
        string $clientId,
        string $secret,
        string $body,
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        $timestamp = $timestamp ?? now()->timestamp;
        $nonce = $nonce ?? bin2hex(random_bytes(16));
        $canonical = "{$clientId}\n{$timestamp}\n{$nonce}\n{$body}";
        $signature = hash_hmac('sha256', $canonical, $secret);

        return [
            'X-Client-Id' => $clientId,
            'X-Timestamp' => (string) $timestamp,
            'X-Nonce'     => $nonce,
            'X-Signature' => $signature,
        ];
    }
}
