<?php

namespace App\Models;

use Database\Factories\CvScanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A CV uploaded for a background scan, with the progress the ScanCv job reports while it runs.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $chat_session_id
 * @property string $file_name
 * @property string $path
 * @property string $status
 * @property int $progress
 * @property string|null $step
 * @property array<int, array{label: string, passed: bool}>|null $checks
 * @property int|null $word_count
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['chat_session_id', 'file_name', 'path', 'status', 'progress', 'step', 'checks', 'word_count', 'error'])]
class CvScan extends Model
{
    /** @use HasFactory<CvScanFactory> */
    use HasFactory;

    public const string STATUS_QUEUED = 'queued';

    public const string STATUS_PROCESSING = 'processing';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_FAILED = 'failed';

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The chat the AI review was written into, when the review succeeded.
     *
     * @return BelongsTo<ChatSession, $this>
     */
    public function chatSession(): BelongsTo
    {
        return $this->belongsTo(ChatSession::class);
    }

    /**
     * Whether the job has yet to finish, so the page should keep polling.
     */
    public function isRunning(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_PROCESSING], true);
    }

    /**
     * Record how far the job got, so the polling page can show it.
     */
    public function reportProgress(int $progress, string $step): void
    {
        $this->update(['status' => self::STATUS_PROCESSING, 'progress' => $progress, 'step' => $step]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checks' => 'array',
            'progress' => 'integer',
            'word_count' => 'integer',
        ];
    }
}
