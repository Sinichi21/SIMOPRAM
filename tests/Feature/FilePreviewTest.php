<?php

use App\Http\Middleware\PreviewFileResponse;
use App\Models\Activity;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

test('public PDF attachments open inline and download only on explicit request', function () {
    Storage::fake('local');
    Storage::disk('local')->put('guide.pdf', '%PDF-1.4 guide');
    $activity = Activity::factory()->publicRegistration()->create(['attachments' => [
        ['path' => 'guide.pdf', 'name' => 'panduan.pdf', 'mime' => 'application/pdf'],
    ]]);
    $url = route('public.content.attachment', ['activities', $activity->id, 0]);
    $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->headers->get('Content-Disposition'))->toStartWith('inline;');
    $this->get($url.'?download=1')->assertDownload('panduan.pdf');
    $this->get(route('public.activities.show', $activity))->assertSee('target="_blank"', false)->assertSee('Lihat panduan.pdf');
    $activity->update(['is_public' => false]);
    $this->get($url)->assertNotFound();
    $this->get($url.'?download=1')->assertNotFound();
});

test('unsupported files show a preview page without rendering untrusted active content', function () {
    Storage::fake('local');
    Storage::disk('local')->put('document.doc', '<script>alert(1)</script>');
    $activity = Activity::factory()->publicRegistration()->create(['attachments' => [
        ['path' => 'document.doc', 'name' => 'document.doc'],
    ]]);
    $url = route('public.content.attachment', ['activities', $activity->id, 0]);
    $this->get($url)->assertOk()
        ->assertSee('Pratinjau berkas')
        ->assertSeeInOrder(['DOC', 'document.doc', 'Unduh berkas', 'Pratinjau isi tidak tersedia.'])
        ->assertDontSee('<script>alert(1)</script>', false);
    $this->get($url.'?download=1')->assertDownload('document.doc');
});

test('zip attachments show the download card without a content excerpt', function () {
    Storage::fake('local');
    Storage::disk('local')->put('arsip.zip', "PK\x05\x06".str_repeat("\0", 18));
    $activity = Activity::factory()->publicRegistration()->create(['attachments' => [['path' => 'arsip.zip', 'name' => 'arsip.zip']]]);
    $url = route('public.content.attachment', ['activities', $activity->id, 0]);

    $this->get($url)->assertOk()
        ->assertSee('file-preview simpram-app app-content')
        ->assertSee('file-preview__header app-page-heading')
        ->assertSeeInOrder(['ZIP', 'arsip.zip', 'Unduh berkas', 'Pratinjau isi tidak tersedia.'])
        ->assertDontSee('Cuplikan isi berkas');
    $this->get($url.'?download=1')->assertDownload('arsip.zip');
});

test('Livewire file responses become preview events while other effects are preserved', function () {
    $request = Request::create('/livewire/update', 'POST', server: ['HTTP_X_LIVEWIRE' => '']);
    $file = ['name' => 'rekap.csv', 'content' => base64_encode("Nama,Status\nSiswa,Hadir"), 'contentType' => 'text/csv'];
    $response = app(PreviewFileResponse::class)->handle($request, fn () => response()->json(['components' => [
        ['snapshot' => '{}', 'effects' => ['download' => $file, 'html' => '<div>Rekap</div>']],
    ]]));
    $data = $response->getData(true);
    expect($data['components'][0]['effects'])->not->toHaveKey('download')
        ->and($data['components'][0]['effects']['html'])->toBe('<div>Rekap</div>')
        ->and($data['components'][0]['effects']['dispatches'][0])->toBe([
            'name' => 'file-preview',
            'params' => $file + [
                'previewText' => null,
                'previewTable' => ['sheet' => null, 'rows' => [['Nama', 'Status'], ['Siswa', 'Hadir']]],
            ],
        ]);
});

test('CSV attachments keep multiline fields and empty cells in the table', function () {
    Storage::fake('local');
    $filename = 'lampiran.csv';
    Storage::disk('local')->put($filename, "\xEF\xBB\xBFNama;Status;Catatan\n\"Siswa, A\";;\"Baris satu\n<script>alert(1)</script>\"");
    $activity = Activity::factory()->publicRegistration()->create(['attachments' => [['path' => $filename, 'name' => $filename]]]);
    $url = route('public.content.attachment', ['activities', $activity->id, 0]);

    $this->get($url)->assertOk()
        ->assertSeeInOrder(['<td>Nama</td>', '<td>Status</td>', '<td>Catatan</td>', '<td>Siswa, A</td>', '<td></td>', "<td>Baris satu\n"], false)
        ->assertSee('<script>alert(1)</script>')
        ->assertDontSee('<script>alert(1)</script>', false);
    $this->get($url.'?download=1')->assertDownload($filename);
});

test('XML attachments show an escaped text excerpt', function () {
    Storage::fake('local');
    Storage::disk('local')->put('lampiran.xml', '<?xml version="1.0"?><data><script>alert(1)</script></data>');
    $activity = Activity::factory()->publicRegistration()->create(['attachments' => [['path' => 'lampiran.xml', 'name' => 'lampiran.xml']]]);
    $url = route('public.content.attachment', ['activities', $activity->id, 0]);

    $this->get($url)->assertOk()
        ->assertSee('Cuplikan isi berkas.')
        ->assertSee('<script>alert(1)</script>')
        ->assertDontSee('<script>alert(1)</script>', false);
    $this->get($url.'?download=1')->assertDownload('lampiran.xml');
});

test('Word attachments preview escaped text while preserving the original download', function () {
    Storage::fake('local');
    $path = Storage::disk('local')->path('guide.docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Panduan lomba &lt;script&gt;alert(1)&lt;/script&gt;</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();
    $activity = Activity::factory()->publicRegistration()->create(['attachments' => [['path' => 'guide.docx', 'name' => 'guide.docx']]]);
    $url = route('public.content.attachment', ['activities', $activity->id, 0]);
    $this->get($url)->assertOk()->assertSee('Panduan lomba')->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    $this->get($url.'?download=1')->assertDownload('guide.docx');
});

test('Excel preview reads the first worksheet without executing formulas', function (string $format) {
    Storage::fake('local');
    $filename = 'rekap.'.strtolower($format);
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->setCellValue('A1', 'Nama peserta')->setCellValue('A2', 'Siswa Preview')->setCellValue('B2', '=1+2')->setCellValue('A201', 'Di luar batas');
    IOFactory::createWriter($spreadsheet, $format)->save(Storage::disk('local')->path($filename));
    $spreadsheet->disconnectWorksheets();
    $activity = Activity::factory()->publicRegistration()->create(['attachments' => [['path' => $filename, 'name' => $filename]]]);
    $this->get(route('public.content.attachment', ['activities', $activity->id, 0]))
        ->assertOk()
        ->assertSeeInOrder(['<td>Nama peserta</td>', '<td></td>', '<td>Siswa Preview</td>', '<td>=1+2</td>'], false)
        ->assertDontSee('Di luar batas');
})->with(['Xlsx', 'Xls']);

test('authenticated streamed POST reviews the original full CSV and scopes the stored bytes to the tenant', function () {
    Storage::fake('local');
    $school = School::factory()->create();
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']))
        ->withSession(['active_school_id' => $school->id]);
    $generated = 0;
    $binary = "\xEF\xBB\BFNama;Catatan\n".implode("\n", array_map(fn (int $row): string => "Siswa-{$row};Hadir", range(1, 210)));
    Route::post('/preview-test/export', function () use ($binary, &$generated) {
        $generated++;

        return response()->streamDownload(fn () => print $binary, 'rekap-lengkap.csv', ['Content-Type' => 'text/csv']);
    })->middleware(['web', 'auth', 'school']);

    $response = $this->post('/preview-test/export')->assertStatus(303);
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
    $review = $this->get($response->headers->get('Location'))->assertOk()->assertSee('Siswa-199')->assertDontSee('Siswa-210');
    $download = $review->viewData('downloadUrl');
    $this->get($download)->assertDownload('rekap-lengkap.csv');
    expect($this->get($download)->baseResponse->getFile()->getContent())->toBe($binary);
    expect($generated)->toBe(1);

    $this->post(route('school.switch'), ['school_id' => School::factory()->create()->id])->assertRedirect();
    $this->get($download)->assertNotFound();
    $this->post(route('school.switch'), ['school_id' => $school->id])->assertRedirect();
    $this->travel(31)->minutes();
    $this->get($download)->assertForbidden();
});

test('review keeps an unsupported workbook downloadable and lets users switch valid worksheets', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->create(['system_role' => 'super_admin']));
    $book = new Spreadsheet;
    $book->getActiveSheet()->setTitle('Pertama')->setCellValue('A1', 'Data pertama');
    $book->createSheet()->setTitle('Kedua')->setCellValue('A1', 'Data kedua');
    IOFactory::createWriter($book, 'Xlsx')->save(Storage::disk('local')->path('book.xlsx'));
    $book->disconnectWorksheets();
    $binary = Storage::disk('local')->get('book.xlsx');
    Route::get('/preview-test/workbook/{kind}', fn (string $kind) => response($kind === 'invalid' ? 'Tidak terbaca' : $binary, 200, [
        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'Content-Disposition' => 'attachment; filename="rekap.xlsx"',
    ]))->middleware(['web', 'auth']);

    $response = $this->get('/preview-test/workbook/valid')->assertStatus(303);
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
    $review = $this->get($response->headers->get('Location'))->assertOk()->assertSee('Data pertama')->assertDontSee('Data kedua');
    $second = $this->get($review->viewData('sheets')->get('Kedua'))->assertOk()->assertSee('Data kedua')->assertDontSee('Data pertama');
    expect($this->get($second->viewData('downloadUrl'))->baseResponse->getFile()->getContent())->toBe($binary);

    $invalid = $this->get('/preview-test/workbook/invalid')->assertStatus(303);
    $fallback = $this->get($invalid->headers->get('Location'))->assertOk()->assertSee('Pratinjau isi tidak tersedia.');
    expect($this->get($fallback->viewData('downloadUrl'))->baseResponse->getFile()->getContent())->toBe('Tidak terbaca');
});
