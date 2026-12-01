<?php

namespace Database\Seeders;

use App\Models\CollectionSchedule;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

class CollectionScheduleSeeder extends Seeder
{
    /**
     * Jadwal pengepulan contoh untuk dua Sabtu berikutnya di RT demo.
     */
    public function run(): void
    {
        $tenant = Tenant::where('code', config('app.public_tenant_code'))->first();
        if (! $tenant) {
            return;
        }

        $saturday = now(config('app.business_timezone'))->next(6);
        foreach ([0, 7] as $offset) {
            CollectionSchedule::create([
                'tenant_id' => $tenant->id,
                'title' => 'Penimbangan rutin',
                'collection_date' => $saturday->addDays($offset)->toDateString(),
                'start_time' => '08:00',
                'end_time' => '11:00',
                'location' => 'Pos RT '.$tenant->rt,
                'notes' => 'Bawa sampah dalam keadaan kering dan terpilah.',
            ]);
        }
    }
}
