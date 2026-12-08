<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'code', 'name', 'rt', 'rw', 'subdistrict', 'district', 'city', 'status',
        'collection_schedule', 'next_collection_date', 'collection_note',
        'collection_weekday', 'withdrawal_min_amount', 'withdrawal_daily_limit', 'withdrawal_transfer_min_amount', 'eid_withdrawal_opens_on', 'eid_withdrawal_closes_on',
    ];

    protected $casts = [
        'collection_weekday' => 'integer',
        'withdrawal_min_amount' => 'integer',
        'withdrawal_daily_limit' => 'integer',
        'withdrawal_transfer_min_amount' => 'integer',
        'eid_withdrawal_opens_on' => 'date',
        'eid_withdrawal_closes_on' => 'date',
    ];

    /**
     * Tanggal penimbangan berikutnya. Jika jadwal berulang mingguan, tanggal maju otomatis ke hari yang sama berikutnya (WIB).
     */
    protected function nextCollectionDate(): Attribute
    {
        return Attribute::get(function (?string $value): ?CarbonImmutable {
            if ($this->collection_weekday === null) {
                return $value ? CarbonImmutable::parse($value) : null;
            }

            $today = CarbonImmutable::now(config('app.business_timezone'))->startOfDay();

            return $today->dayOfWeek === $this->collection_weekday ? $today : $today->next($this->collection_weekday);
        });
    }

    public function profiles()
    {
        return $this->hasMany(Profile::class);
    }

    public function wasteCategories()
    {
        return $this->hasMany(WasteCategory::class);
    }
}
