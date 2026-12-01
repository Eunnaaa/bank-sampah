<?php

namespace Database\Factories;

use App\Models\CollectionSchedule;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CollectionSchedule>
 */
class CollectionScheduleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'title' => 'Penimbangan rutin',
            'collection_date' => now(config('app.business_timezone'))->addDays(fake()->numberBetween(1, 14))->toDateString(),
            'start_time' => '08:00',
            'end_time' => '11:00',
            'location' => 'Pos RT '.fake()->numerify('0#'),
            'notes' => null,
        ];
    }
}
