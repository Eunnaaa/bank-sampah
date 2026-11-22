<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuditLog extends Model
{
    public const LEGACY_PAYOUT_ACTIONS = ['AUTHORIZE_WITHDRAWAL', 'RECORD_WITHDRAWAL'];

    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    use HasUuids;

    protected $table = 'audit_logs';

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime'];

    protected $fillable = [
        'tenant_id', 'actor_id', 'actor_name', 'action', 'target_type', 'target_id', 'details', 'ip_address',
    ];

    protected function details(): Attribute
    {
        return Attribute::get(fn (?string $details): ?string => match (true) {
            $this->action === 'AUTHORIZE_WITHDRAWAL' && str_starts_with($details ?? '', 'Warga menyetujui pencairan Rp ') => Str::before($details, ' via '),
            $this->action === 'RECORD_WITHDRAWAL' && str_starts_with($details ?? '', 'Pencairan saldo [') => str_contains($details, '] Rp ') ? 'Pencairan saldo Rp '.Str::afterLast($details, '] Rp ') : 'Pencairan saldo',
            default => $details,
        });
    }
}
