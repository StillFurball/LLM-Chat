<?php

namespace App\Livewire;

use App\Jobs\ScanCv;
use App\Models\CvScan;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Uploads a CV for the ScanCv job and polls its progress while the job runs in the background.
 *
 * @property-read CvScan|null $scan
 */
class CvScanner extends Component
{
    use WithFileUploads;

    public ?TemporaryUploadedFile $cv = null;

    #[Locked]
    public ?int $scanId = null;

    /**
     * A scan that is still running when the page is reloaded keeps its progress bar.
     */
    public function mount(): void
    {
        $this->scanId = Auth::user()->cvScans()
            ->whereIn('status', [CvScan::STATUS_QUEUED, CvScan::STATUS_PROCESSING])
            ->latest('id')
            ->value('id');
    }

    /**
     * Picking a file starts the scan straight away.
     */
    public function updatedCv(): void
    {
        $this->pindai();
    }

    public function pindai(): void
    {
        $this->validate();

        $scan = Auth::user()->cvScans()->create([
            'file_name' => Str::limit($this->cv->getClientOriginalName(), 200),
            'path' => $this->cv->store('cv-scans', 'local'),
        ]);

        ScanCv::dispatch($scan);

        $this->scanId = $scan->id;
        $this->reset('cv');
    }

    /**
     * Ask ChatBox to open the chat the review was written into.
     */
    public function openReview(): void
    {
        $chatSessionId = $this->scan?->chat_session_id;

        if ($chatSessionId !== null) {
            $this->dispatch('session-selected', sessionId: $chatSessionId);
        }
    }

    /**
     * Hide the result card so another CV can be uploaded.
     */
    public function dismiss(): void
    {
        $this->reset('scanId');
    }

    #[Computed]
    public function scan(): ?CvScan
    {
        return $this->scanId === null ? null : Auth::user()->cvScans()->find($this->scanId);
    }

    public function render(): View
    {
        return view('livewire.cv-scanner');
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function rules(): array
    {
        return ['cv' => ['required', 'file', 'extensions:docx,txt,md', 'max:2048']];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'cv.required' => 'Pilih file CV terlebih dahulu.',
            'cv.extensions' => 'CV harus berformat .docx, .txt, atau .md.',
            'cv.max' => 'Ukuran CV maksimal 2 MB.',
        ];
    }
}
