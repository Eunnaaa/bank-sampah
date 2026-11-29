<?php

namespace Database\Factories;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $rt = fake()->numerify('0#');
        $rw = fake()->numerify('0#');

        return [
            'code' => 'bs-'.fake()->unique()->slug(2),
            'name' => "Bank Sampah RT {$rt} / RW {$rw}",
            'rt' => $rt,
            'rw' => $rw,
            'city' => fake()->city(),
            'status' => 'active',
        ];
    }
}
