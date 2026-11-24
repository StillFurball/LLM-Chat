<?php

use App\Jobs\ScanCv;
use App\Models\CvScan;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.llm.system_prompt' => 'Anda adalah asisten karier.',
        'services.llm.ollama.url' => 'http://ollama.test',
        'services.llm.ollama.model' => 'qwen3:14b',
        'services.llm.senopati.url' => null,
    ]);
});

/**
 * A minimal .docx: a zip archive whose word/document.xml holds one paragraph per line.
 *
 * @param  array<int, string>  $paragraphs
 */
function fakeDocx(array $paragraphs): string
{
    $body = collect($paragraphs)
        ->map(fn (string $paragraph) => '<w:p><w:r><w:t>'.htmlspecialchars($paragraph, ENT_XML1).'</w:t></w:r></w:p>')
        ->implode('');

    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>');
    $zip->close();

    $contents = file_get_contents($path);
    unlink($path);

    return $contents;
}

test('scanning a txt cv records its checks and word count, writes the ai review into a new chat and deletes the file', function () {
    Storage::fake('local');
    Storage::disk('local')->put('cv-scans/budi.txt', "Budi Santoso\r\nbudi@example.com\r\nPendidikan\r\nS1 Informatika ITS\r\nPengalaman Kerja\r\nBackend developer di PT Maju\r\nKeahlian\r\nLaravel, MySQL");
    $user = User::factory()->create();
    $scan = CvScan::factory()->for($user)->create(['file_name' => 'cv-budi.txt', 'path' => 'cv-scans/budi.txt']);
    Http::fake(['ollama.test/api/chat' => Http::response([
        'model' => 'qwen3:14b',
        'message' => ['content' => 'Tambahkan ringkasan profil di bagian atas.'],
        'prompt_eval_count' => 120,
        'eval_count' => 30,
    ])]);

    ScanCv::dispatchSync($scan);

    $scan->refresh();
    expect($scan)
        ->status->toBe(CvScan::STATUS_COMPLETED)
        ->progress->toBe(100)
        ->word_count->toBe(17)
        ->checks->toBe([
            ['label' => 'Kontak (email atau telepon)', 'passed' => true],
            ['label' => 'Ringkasan profil', 'passed' => false],
            ['label' => 'Pendidikan', 'passed' => true],
            ['label' => 'Pengalaman kerja', 'passed' => true],
            ['label' => 'Keahlian', 'passed' => true],
            ['label' => 'Panjang 150–800 kata', 'passed' => false],
        ]);
    $chatSession = $user->chatSessions()->sole();
    expect($scan->chat_session_id)->toBe($chatSession->id);
    expect($chatSession->title)->toBe('Ulasan CV: cv-budi.txt');
    $request = "Tolong tinjau CV saya (cv-budi.txt). Sebutkan kekuatannya, bagian yang perlu diperbaiki, dan saran konkret untuk tiap perbaikan.\n\n"
        ."Budi Santoso\nbudi@example.com\nPendidikan\nS1 Informatika ITS\nPengalaman Kerja\nBackend developer di PT Maju\nKeahlian\nLaravel, MySQL";
    expect($chatSession->messages()->oldest('id')->get(['user_id', 'role', 'content', 'model', 'tokens_used'])->toArray())->toBe([
        ['user_id' => $user->id, 'role' => 'user', 'content' => $request, 'model' => null, 'tokens_used' => null],
        ['user_id' => $user->id, 'role' => 'assistant', 'content' => 'Tambahkan ringkasan profil di bagian atas.', 'model' => 'qwen3:14b', 'tokens_used' => 150],
    ]);
    Http::assertSent(fn (Request $request) => $request['messages'][1]['content'] === $chatSession->messages()->oldest('id')->value('content'));
    Storage::disk('local')->assertMissing('cv-scans/budi.txt');
});

test('scanning a docx cv reads the text of each paragraph', function () {
    Storage::fake('local');
    Storage::disk('local')->put('cv-scans/sari.docx', fakeDocx(['Ringkasan', 'Sari & Co', '0812-3456-7890']));
    $scan = CvScan::factory()->create(['file_name' => 'CV Sari.DOCX', 'path' => 'cv-scans/sari.docx']);
    Http::fake(['ollama.test/api/chat' => Http::response(['model' => 'qwen3:14b', 'message' => ['content' => 'Bagus.']])]);

    ScanCv::dispatchSync($scan);

    $scan->refresh();
    expect($scan->word_count)->toBe(5);
    expect(collect($scan->checks)->where('passed', true)->pluck('label')->all())->toBe(['Kontak (email atau telepon)', 'Ringkasan profil']);
    Http::assertSent(fn (Request $request) => str_ends_with($request['messages'][1]['content'], "\n\nRingkasan\nSari & Co\n0812-3456-7890"));
});

test('the scan completes with its checks but without a chat when no ai provider can review the cv', function () {
    Storage::fake('local');
    Storage::disk('local')->put('cv-scans/budi.txt', 'Pendidikan S1 Informatika');
    $scan = CvScan::factory()->create(['file_name' => 'cv.txt', 'path' => 'cv-scans/budi.txt']);
    Http::fake(['ollama.test/api/chat' => Http::response('Model tidak tersedia', 500)]);

    ScanCv::dispatchSync($scan);

    $scan->refresh();
    expect($scan)
        ->status->toBe(CvScan::STATUS_COMPLETED)
        ->chat_session_id->toBeNull()
        ->word_count->toBe(3);
    $this->assertDatabaseCount('chat_sessions', 0);
});

test('a cv without readable text fails the scan with a message, asks no ai and deletes the file', function (string $fileName, string $contents, string $error) {
    Storage::fake('local');
    Storage::disk('local')->put('cv-scans/cv', $contents);
    $scan = CvScan::factory()->create(['file_name' => $fileName, 'path' => 'cv-scans/cv']);

    ScanCv::dispatchSync($scan);

    expect($scan->refresh())
        ->status->toBe(CvScan::STATUS_FAILED)
        ->error->toBe($error);
    Http::assertNothingSent();
    Storage::disk('local')->assertMissing('cv-scans/cv');
})->with([
    'blank text file' => ['cv.txt', " \r\n ", 'CV tidak berisi teks yang bisa dibaca.'],
    'docx that is not a zip archive' => ['cv.docx', 'bukan docx', 'File .docx tidak bisa dibuka.'],
]);

test('an unexpected failure marks the scan failed without exposing the exception and deletes the file', function () {
    Storage::fake('local');
    Storage::disk('local')->put('cv-scans/cv.txt', 'Pendidikan');
    $scan = CvScan::factory()->processing()->create(['path' => 'cv-scans/cv.txt']);

    (new ScanCv($scan))->failed(new RuntimeException('SQLSTATE[HY000]: disk penuh'));

    expect($scan->refresh())
        ->status->toBe(CvScan::STATUS_FAILED)
        ->error->toBe('Terjadi kesalahan saat memindai CV. Silakan coba lagi.');
    Storage::disk('local')->assertMissing('cv-scans/cv.txt');
});
