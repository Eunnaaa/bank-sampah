<?php

namespace App\Models;

use Database\Factories\CollectionScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Jadwal pengepulan atau penimbangan sampah di pos RT.
 */
class CollectionSchedule extends Model
{
    /** @use HasFactory<CollectionScheduleFactory> */
    use HasFactory, HasUuids;

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_DONE = 'done';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_SCHEDULED => 'Terjadwal',
        self::STATUS_DONE => 'Selesai',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    protected $fillable = ['tenant_id', 'created_by', 'officer_id', 'title', 'collection_date', 'start_time', 'end_time', 'location', 'notes', 'status'];

    protected $attributes = ['status' => self::STATUS_SCHEDULED];

    protected $casts = [
        'collection_date' => 'date',
    ];

    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    #[Scope]
    protected function upcoming(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SCHEDULED)
            ->whereDate('collection_date', '>=', now(config('app.business_timezone'))->toDateString())
            ->orderBy('collection_date')->orderBy('start_time');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? self::STATUSES[self::STATUS_SCHEDULED];
    }

    public function timeRange(): string
    {
        return substr($this->start_time, 0, 5).($this->end_time ? ' sampai '.substr($this->end_time, 0, 5) : '').' WIB';
    }

    /**
     * Nama petugas bertugas, atau keterangan umum jika jadwal terbuka untuk semua petugas.
     */
    public function officerLabel(): string
    {
        return $this->officer?->full_name ?? 'Semua petugas';
    }

    /**
     * Ringkasan jadwal untuk pilihan dan kartu pengajuan setoran warga.
     */
    public function summaryLabel(): string
    {
        return $this->collection_date->translatedFormat('l, d F Y').' · '.$this->timeRange().' · '.$this->location.' · Petugas: '.$this->officerLabel();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'created_by');
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'officer_id');
    }
}
