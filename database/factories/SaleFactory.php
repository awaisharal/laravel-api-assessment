<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Sale>
 */
class SaleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = $this->faker->numberBetween(1, 10);
        $unitPrice = $this->faker->randomFloat(2, 10, 500);
        $totalAmount = $quantity * $unitPrice;

        return [
            'product_id'     => $this->faker->numberBetween(1, 100),
            'customer_id'    => $this->faker->numberBetween(1, 1000),
            'quantity'       => $quantity,
            'unit_price'     => $unitPrice,
            'total_amount'   => $totalAmount,
            'region'         => $this->faker->randomElement(['North', 'South', 'East', 'West']),
            'sale_date'      => $this->faker->dateTimeBetween('-1 year', 'now')->format('Y-m-d'),
            'payment_status' => $this->faker->randomElement(['pending', 'completed', 'failed']),
            'created_at'     => now(),
            'updated_at'     => now(),
        ];
    }
}
