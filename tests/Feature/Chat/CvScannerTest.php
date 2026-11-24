<?php

use App\Jobs\ScanCv;
use App\Livewire\CvScanner;
use App\Models\ChatSession;
use App\Models\CvScan;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

test('picking a cv stores it, creates a queued scan for the user and queues the scan job', function () {
    Storage::fake('local');
    Queue::fake([ScanCv::class]);
    $user = User::factory()->create();

    $scanner = Livewire::actingAs($user)->test(CvScanner::class)
        ->set('cv', UploadedFile::fake()->createWithContent('cv-budi.txt', 'Pengalaman kerja'));

    $scan = $user->cvScans()->sole();
    $scanner->assertHasNoErrors()
        ->assertSet('scanId', $scan->id)
        ->assertSet('cv', null)
        ->assertSee('cv-budi.txt')
        ->assertSee('Menunggu antrean');
    expect($scan)
        ->file_name->toBe('cv-budi.txt')
        ->status->toBe(CvScan::STATUS_QUEUED);
    Storage::disk('local')->assertExists($scan->path);
    Queue::assertPushed(ScanCv::class, fn (ScanCv $job) => $job->scan->is($scan));
});

test('picking an unsupported cv shows an error and queues nothing', function (UploadedFile $file, string $message) {
    Storage::fake('local');
    Queue::fake([ScanCv::class]);

    $scanner = Livewire::actingAs(User::factory()->create())->test(CvScanner::class)
        ->set('cv', $file);

    $scanner->assertHasErrors('cv')->assertSee($message);
    $this->assertDatabaseCount('cv_scans', 0);
    Queue::assertNotPushed(ScanCv::class);
})->with([
    'pdf' => [fn () => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'), 'CV harus berformat .docx, .txt, atau .md.'],
    'larger than 2 MB' => [fn () => UploadedFile::fake()->create('cv.txt', 2049, 'text/plain'), 'Ukuran CV maksimal 2 MB.'],
]);

test('a running scan of the user resumes its polled progress bar after a reload', function () {
    $user = User::factory()->create();
    $scan = CvScan::factory()->for($user)->processing(60, 'Meminta ulasan dari AI')->create();

    $scanner = Livewire::actingAs($user)->test(CvScanner::class);

    $scanner->assertSet('scanId', $scan->id)
        ->assertSeeHtml('wire:poll.1s')
        ->assertSeeHtml('aria-valuenow="60"')
        ->assertSee('Meminta ulasan dari AI');
});

test('the scanner ignores running scans of other users and finished scans', function () {
    $user = User::factory()->create();
    CvScan::factory()->for($user)->completed()->create();
    CvScan::factory()->processing()->create();

    $scanner = Livewire::actingAs($user)->test(CvScanner::class);

    $scanner->assertSet('scanId', null)
        ->assertDontSeeHtml('wire:poll')
        ->assertSee('Pilih file CV');
});

test('a scan that finished while polling stops polling, lists its checks and opens its review in the chat', function () {
    $user = User::factory()->create();
    [$scanner, $scan] = startCvScan($user);
    $chatSession = ChatSession::factory()->for($user)->create();
    $scan->update([
        'status' => CvScan::STATUS_COMPLETED,
        'progress' => 100,
        'checks' => [
            ['label' => 'Kontak (email atau telepon)', 'passed' => true],
            ['label' => 'Ringkasan profil', 'passed' => false],
        ],
        'word_count' => 320,
        'chat_session_id' => $chatSession->id,
    ]);

    $scanner->call('$refresh')->call('openReview');

    $scanner->assertDontSeeHtml('wire:poll')
        ->assertSeeInOrder(['Ada:', 'Kontak (email atau telepon)', 'Belum ada:', 'Ringkasan profil', '320 kata'])
        ->assertDispatched('session-selected', sessionId: $chatSession->id);
});

test('a scan finished without an ai review says so and opens no chat', function () {
    $user = User::factory()->create();
    [$scanner, $scan] = startCvScan($user);
    $scan->update(['status' => CvScan::STATUS_COMPLETED, 'progress' => 100, 'checks' => [], 'word_count' => 320]);

    $scanner->call('$refresh')->call('openReview');

    $scanner->assertSee('Ulasan AI belum tersedia karena layanan AI tidak terjangkau.')
        ->assertNotDispatched('session-selected');
});

test('a failed scan shows its error and can be dismissed to pick another cv', function () {
    $user = User::factory()->create();
    [$scanner, $scan] = startCvScan($user);
    $scan->update(['status' => CvScan::STATUS_FAILED, 'error' => 'CV tidak berisi teks yang bisa dibaca.']);

    $scanner->call('$refresh')->assertSee('CV tidak berisi teks yang bisa dibaca.');
    $scanner->call('dismiss');

    $scanner->assertSet('scanId', null)->assertSee('Pilih file CV');
});

/**
 * Upload a CV with the job queue faked, as the first step of a scan the test then finishes by hand.
 *
 * @return array{0: Testable, 1: CvScan}
 */
function startCvScan(User $user): array
{
    Storage::fake('local');
    Queue::fake([ScanCv::class]);

    $scanner = Livewire::actingAs($user)->test(CvScanner::class)
        ->set('cv', UploadedFile::fake()->createWithContent('cv.txt', 'Pengalaman kerja'));

    return [$scanner, $user->cvScans()->sole()];
}
