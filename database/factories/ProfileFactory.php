<?php

namespace Database\Factories;

use App\Models\Profile;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    public const PIN = '1234';

    public const PASSWORD = 'kata-sandi-uji-2026';

    protected static ?string $pinHash = null;

    protected static ?string $passwordHash = null;

    /**
     * Define the model's default state: an active resident with PIN 1234.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'full_name' => fake()->name(),
            'phone_number' => '08'.fake()->unique()->numerify('##########'),
            'rt' => fake()->numerify('0#'),
            'rw' => fake()->numerify('0#'),
            'house_number' => 'Blok '.fake()->randomLetter().' No. '.fake()->numberBetween(1, 99),
            'role' => 'resident',
            'savings_type' => 'regular',
            'balance' => 0,
            'pin_hash' => static::$pinHash ??= Hash::make(self::PIN),
        ];
    }

    public function admin(): static
    {
        return $this->staff('admin');
    }

    public function officer(): static
    {
        return $this->staff('officer');
    }

    public function withoutPin(): static
    {
        return $this->state(['pin_hash' => null]);
    }

    public function deactivated(): static
    {
        return $this->state(['deactivated_at' => now()]);
    }

    public function awaitingApproval(): static
    {
        return $this->state(['registration_requested_at' => now()]);
    }

    private function staff(string $role): static
    {
        return $this->state([
            'role' => $role,
            'pin_hash' => null,
            'password_hash' => static::$passwordHash ??= Hash::make(self::PASSWORD),
        ]);
    }
}
