<?php

namespace App\Jobs;

use App\Models\CvScan;
use App\Services\LlmClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;
use ZipArchive;

/**
 * Reads an uploaded CV, checks its sections, asks the LLM for a review and writes that review into a new chat.
 * Each step records its progress on the CvScan, which the CvScanner component polls.
 */
#[Tries(1)]
class ScanCv implements ShouldQueue
{
    use Queueable;

    /**
     * Keeps the review prompt inside the model's context window.
     */
    private const int MAX_REVIEWED_CHARACTERS = 8000;

    /**
     * Guards against a .docx whose document.xml decompresses to something huge.
     */
    private const int MAX_DOCX_XML_BYTES = 5 * 1024 * 1024;

    private const int MIN_IDEAL_WORDS = 150;

    private const int MAX_IDEAL_WORDS = 800;

    /**
     * The headings a CV is expected to have, in Indonesian or English.
     *
     * @var array<string, string>
     */
    private const array SECTIONS = [
        'Ringkasan profil' => '/\b(ringkasan|profil|summary|profile|tentang saya|about me)\b/iu',
        'Pendidikan' => '/\b(pendidikan|education)\b/iu',
        'Pengalaman kerja' => '/\b(pengalaman|experience|riwayat kerja|work history)\b/iu',
        'Keahlian' => '/\b(keahlian|kemampuan|skills?)\b/iu',
    ];

    public function __construct(public CvScan $scan) {}

    public function handle(LlmClient $llm): void
    {
        $this->scan->reportProgress(10, 'Membaca file CV');

        try {
            $text = $this->readText();
        } catch (UnexpectedValueException $exception) {
            $this->scan->update(['status' => CvScan::STATUS_FAILED, 'error' => $exception->getMessage()]);

            return;
        } finally {
            // The text is all the scan needs; the CV itself is personal data, so it is not kept.
            Storage::disk('local')->delete($this->scan->path);
        }

        $this->scan->reportProgress(35, 'Memeriksa bagian-bagian CV');
        $wordCount = count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $this->scan->update(['checks' => $this->checkSections($text, $wordCount), 'word_count' => $wordCount]);

        $this->scan->reportProgress(60, 'Meminta ulasan dari AI');
        $chatSessionId = $this->writeReview($llm, $text);

        $this->scan->update([
            'status' => CvScan::STATUS_COMPLETED,
            'progress' => 100,
            'step' => 'Selesai',
            'chat_session_id' => $chatSessionId,
        ]);
    }

    /**
     * Shown to the user, so it never carries the exception's details; those go to the log.
     */
    public function failed(?Throwable $exception): void
    {
        Storage::disk('local')->delete($this->scan->path);

        $this->scan->update([
            'status' => CvScan::STATUS_FAILED,
            'error' => 'Terjadi kesalahan saat memindai CV. Silakan coba lagi.',
        ]);
    }

    /**
     * @throws UnexpectedValueException when the file holds no readable text
     */
    private function readText(): string
    {
        $disk = Storage::disk('local');

        $text = Str::lower(pathinfo($this->scan->file_name, PATHINFO_EXTENSION)) === 'docx'
            ? $this->readDocx($disk->path($this->scan->path))
            : (string) $disk->get($this->scan->path);

        // Text files saved by older Windows editors are not UTF-8, which the database and the LLM expect.
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        $text = trim(str_replace("\r\n", "\n", $text));

        if ($text === '') {
            throw new UnexpectedValueException('CV tidak berisi teks yang bisa dibaca.');
        }

        return $text;
    }

    /**
     * A .docx is a zip archive; its text lives in word/document.xml.
     *
     * @throws UnexpectedValueException when the file is not a readable .docx
     */
    private function readDocx(string $path): string
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new UnexpectedValueException('File .docx tidak bisa dibuka.');
        }

        try {
            $entry = $zip->statName('word/document.xml');

            if ($entry === false || $entry['size'] > self::MAX_DOCX_XML_BYTES) {
                throw new UnexpectedValueException('Isi file .docx tidak bisa dibaca.');
            }

            $xml = (string) $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }

        $xml = preg_replace(['/<\/w:p>/', '/<w:br\b[^>]*\/>/', '/<w:tab\b[^>]*\/>/'], ["\n", "\n", ' '], $xml);

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * @return array<int, array{label: string, passed: bool}>
     */
    private function checkSections(string $text, int $wordCount): array
    {
        $checks = [[
            'label' => 'Kontak (email atau telepon)',
            'passed' => preg_match('/[\w.+-]+@[\w-]+\.[\w.-]+|(\+62|\b0)\s?8[\d\s-]{7,14}/u', $text) === 1,
        ]];

        foreach (self::SECTIONS as $label => $pattern) {
            $checks[] = ['label' => $label, 'passed' => preg_match($pattern, $text) === 1];
        }

        $checks[] = [
            'label' => 'Panjang '.self::MIN_IDEAL_WORDS.'–'.self::MAX_IDEAL_WORDS.' kata',
            'passed' => $wordCount >= self::MIN_IDEAL_WORDS && $wordCount <= self::MAX_IDEAL_WORDS,
        ];

        return $checks;
    }

    /**
     * Ask the LLM to review the CV and store the exchange as a new chat, so the user can keep asking about it.
     *
     * @return int|null the new chat's id, or null when no provider could review the CV
     */
    private function writeReview(LlmClient $llm, string $text): ?int
    {
        $request = "Tolong tinjau CV saya ({$this->scan->file_name}). Sebutkan kekuatannya, bagian yang perlu diperbaiki, "
            ."dan saran konkret untuk tiap perbaikan.\n\n".Str::limit($text, self::MAX_REVIEWED_CHARACTERS);

        try {
            $reply = $llm->chat([['role' => 'user', 'content' => $request]]);
        } catch (Throwable $exception) {
            Log::warning('Ulasan CV dari AI gagal.', ['cv_scan_id' => $this->scan->id, 'exception' => $exception]);

            return null;
        }

        return DB::transaction(function () use ($request, $reply): int {
            $session = $this->scan->user->chatSessions()->create([
                'title' => Str::limit('Ulasan CV: '.$this->scan->file_name, 50),
            ]);

            $session->messages()->createMany([
                ['user_id' => $session->user_id, 'role' => 'user', 'content' => $request],
                [
                    'user_id' => $session->user_id,
                    'role' => 'assistant',
                    'content' => $reply['content'],
                    'model' => $reply['model'],
                    'tokens_used' => $reply['tokens'],
                ],
            ]);

            return $session->id;
        });
    }
}
