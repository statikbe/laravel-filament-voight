<?php

namespace Statikbe\FilamentVoight\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Statikbe\FilamentVoight\Models\BoardCardComment;
use Statikbe\FilamentVoight\Models\Project;

/**
 * @extends Factory<BoardCardComment>
 */
class BoardCardCommentFactory extends Factory
{
    protected $model = BoardCardComment::class;

    public function definition(): array
    {
        return [
            'board_id' => BoardFactory::new(),
            'project_id' => Project::factory(),
            'body' => fake()->sentence(),
        ];
    }
}
