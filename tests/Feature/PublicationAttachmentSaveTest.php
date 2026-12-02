<?php

namespace Tests\Feature;

use App\Repositories\PublicationsRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression for the Dec 2026 "Server Error" on admin publication create:
 * save_attachments called PublicationAttachmentSecurity::allowedExtensions(),
 * which did not exist. This test runs the real attachment path end to end.
 */
class PublicationAttachmentSaveTest extends TestCase
{
    use DatabaseTransactions;

    private function onePagePdf(): string
    {
        return "%PDF-1.4\n1 0 obj<</Type /Catalog /Pages 2 0 R>>endobj\n"
            ."2 0 obj<</Type /Pages /Kids [3 0 R] /Count 1>>endobj\n"
            ."3 0 obj<</Type /Page /Parent 2 0 R /MediaBox [0 0 612 792]>>endobj\n"
            ."trailer<</Size 4 /Root 1 0 R>>\n%%EOF\n";
    }

    public function test_attachment_upload_stores_row_and_file_with_content_derived_name(): void
    {
        $publicationId = DB::table('publication')->insertGetId([
            'title' => 'Attachment test',
            'slug' => 'attachment-test-'.uniqid(),
            'is_approved' => 0,
            'created_at' => Carbon::now(),
        ]);

        $tmp = tempnam(sys_get_temp_dir(), 'att').'.pdf';
        file_put_contents($tmp, $this->onePagePdf());
        $file = new UploadedFile($tmp, 'tunis.pdf', 'application/pdf', null, true);

        $method = new \ReflectionMethod(PublicationsRepository::class, 'save_attachments');
        $method->setAccessible(true);
        $method->invoke(app(PublicationsRepository::class), [$file], $publicationId);

        $row = DB::table('publication_attachments')->where('publication_id', $publicationId)->first();
        $this->assertNotNull($row, 'attachment row saved');
        $this->assertStringEndsWith('.pdf', (string) $row->file);

        $stored = hub_storage_path('uploads/publications').'/'.$row->file;
        $this->assertFileExists($stored);
        @unlink($stored);
        @unlink($tmp);
    }
}
