<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Phase 4: categories have only `name` and `photo` columns — do NOT
 * add `description` here (the Category model lists it in $fillable
 * but the column does not exist; see CHANGELOG-Phase-3).
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Category>
 */
class CategoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'photo' => 'categories/test.jpg',
        ];
    }
}
