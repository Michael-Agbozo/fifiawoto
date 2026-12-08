<?php

namespace Database\Factories;

use App\Enums\DonationStatus;
use App\Enums\PaymentMethod;
use App\Models\Donation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Donation>
 */
class DonationFactory extends Factory
{
    protected $model = Donation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'donor_name' => $this->faker->name(),
            'donor_email' => $this->faker->safeEmail(),
            'amount_cents' => $this->faker->randomElement([2500, 5000, 10000, 25000, 50000, 100000]),
            'currency' => 'USD',
            'payment_method' => 'cash',
            'external_reference' => null,
            'received_at' => $this->faker->dateTimeBetween('-2 months', 'now')->format('Y-m-d'),
            'notes' => null,
        ];
    }

    /**
     * An online gift started but not yet confirmed by Paystack.
     */
    public function pending(): static
    {
        return $this->state(fn (): array => [
            'status' => DonationStatus::Pending,
            'payment_method' => PaymentMethod::Card->value,
            'currency' => 'GHS',
            'external_reference' => 'FDN-'.strtoupper($this->faker->unique()->bothify('????########')),
        ]);
    }

    public function failed(): static
    {
        return $this->pending()->state(fn (): array => ['status' => DonationStatus::Failed]);
    }
}
