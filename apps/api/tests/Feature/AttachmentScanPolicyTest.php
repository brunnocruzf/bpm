<?php

namespace Tests\Feature;

use App\Runtime\VirusScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttachmentScanPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_required_policy_keeps_unscanned_upload_pending_and_blocks_access_until_rescan(): void
    {
        $this->seedIdentity();
        Storage::fake('attachments_local');
        config(['bpm.attachments.scan_policy' => 'required']);
        $this->mock(VirusScanner::class, fn ($mock) => $mock->shouldReceive('scan')->once()->andReturn('not_scanned'));

        $response = $this->as('cq')->post('/api/v1/attachments', ['file' => UploadedFile::fake()->create('document.txt', 5, 'text/plain')]);
        $response->assertCreated()->assertJsonPath('avStatus', 'pending');
        $id = $response->json('id');
        $this->as('cq')->getJson('/api/v1/attachments/'.$id.'/url')->assertStatus(409)->assertJsonPath('code', 'attachment_scan_pending');
    }
}
