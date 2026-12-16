<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ApiClient extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'api_clients';

    protected $fillable = [
        'client_id',
        'name',
        'secret',
        'allowed_account_ids',
        'is_active',
    ];

    protected $casts = [
        'allowed_account_ids' => 'array',
        'is_active' => 'boolean',
    ];

    /**
     * Check if this client is permitted to debit a given account.
     */
    public function canDebitAccount(string $accountId): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $allowed = $this->allowed_account_ids ?? [];

        if (in_array('*', $allowed, true)) {
            return true;
        }

        return in_array($accountId, $allowed, true);
    }

    /**
     * Resolve an ApiClient by client_id from database, or fallback to config if defined.
     */
    public static function findByClientId(string $clientId): ?self
    {
        $client = static::where('client_id', $clientId)->first();
        if ($client) {
            return $client;
        }

        // Fallback to configured static M2M clients
        $configured = config("sentinelpay.m2m_clients.{$clientId}");
        if ($configured && is_array($configured)) {
            $instance = new static([
                'client_id'           => $clientId,
                'name'                => $configured['name'] ?? $clientId,
                'secret'              => $configured['secret'] ?? '',
                'allowed_account_ids' => $configured['allowed_accounts'] ?? [],
                'is_active'           => $configured['is_active'] ?? true,
            ]);
            $instance->id = (string) Str::uuid();
            return $instance;
        }

        return null;
    }
}
