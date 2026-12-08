<?php

namespace Database\Factories;

use App\Enums\SponsorshipUpdateStatus;
use App\Models\Sponsorship;
use App\Models\SponsorshipUpdate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SponsorshipUpdate>
 */
class SponsorshipUpdateFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sponsorship_id' => Sponsorship::factory()->active(),
            'subject' => fake()->sentence(5),
            'message' => fake()->paragraph(),
            'photo_ids' => [],
            'sent_at' => now(),
            'status' => SponsorshipUpdateStatus::Sent,
        ];
    }
}
