<?php

namespace Database\Factories;

use App\Models\ChatSession;
use App\Models\CvScan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CvScan>
 */
class CvScanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'file_name' => 'cv-'.fake()->firstName().'.docx',
            'path' => 'cv-scans/'.fake()->uuid().'.docx',
            'status' => CvScan::STATUS_QUEUED,
            'progress' => 0,
        ];
    }

    /**
     * Indicate that the job is partway through the scan.
     */
    public function processing(int $progress = 35, string $step = 'Memeriksa bagian-bagian CV'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CvScan::STATUS_PROCESSING,
            'progress' => $progress,
            'step' => $step,
        ]);
    }

    /**
     * Indicate that the scan finished and its review was written into a chat of the same user.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CvScan::STATUS_COMPLETED,
            'progress' => 100,
            'step' => 'Selesai',
            'word_count' => 320,
            'checks' => [
                ['label' => 'Kontak (email atau telepon)', 'passed' => true],
                ['label' => 'Ringkasan profil', 'passed' => false],
            ],
            'chat_session_id' => fn (array $attributes) => ChatSession::factory()->state(['user_id' => $attributes['user_id']]),
        ]);
    }
}
