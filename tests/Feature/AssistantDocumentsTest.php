<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AssistantTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AssistantDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const FOLDER = 'root-folder';

    protected function setUp(): void
    {
        parent::setUp();
        // A throwaway key made only for this test, since PHP on Windows can't generate one without an openssl.cnf.
        $privateKey = file_get_contents(base_path('tests/Fixtures/test-service-account-key.pem'));
        config([
            'association.documents_folder_id' => self::FOLDER,
            'services.google_drive.credentials_base64' => base64_encode(json_encode(['client_email' => 'portal@example.iam.gserviceaccount.com', 'private_key' => $privateKey])),
        ]);
    }

    public function test_document_tools_are_offered_only_when_drive_is_connected(): void
    {
        $names = fn () => array_column((new AssistantTools(User::factory()->create()))->definitions(), 'name');
        $this->assertContains('read_document', $names());

        config(['services.google_drive.credentials_base64' => null]);
        $this->assertNotContains('read_document', $names());
        $this->assertNotContains('search_documents', $names());
    }

    public function test_assistant_finds_and_reads_files_in_the_association_folder_only(): void
    {
        $this->fakeDrive();
        $tools = new AssistantTools(User::factory()->create());

        $all = $tools->run('search_documents', []);
        $this->assertSame(['Bylaws', 'Minutes/2025 annual meeting.pdf'], array_column($all['files'], 'path'));

        $this->assertSame(['Bylaws'], array_column($tools->run('search_documents', ['query' => 'bylaws'])['files'], 'path'));
        $this->assertSame(['Minutes/2025 annual meeting.pdf'], array_column($tools->run('search_documents', ['query' => 'pets'])['files'], 'path'), 'Content matches outside the folder are dropped.');

        $doc = $tools->run('read_document', ['file_id' => 'doc-1']);
        $this->assertSame('Article 1. Dogs under 40 pounds are allowed.', $doc['text']);
        $this->assertSame('https://drive.google.com/file/d/doc-1/view', $doc['link']);

        $pdf = $tools->resultContent('read_document', ['file_id' => 'pdf-1']);
        $this->assertSame(['document', 'text'], array_column($pdf, 'type'));
        $this->assertSame(base64_encode('%PDF-1.4 minutes'), $pdf[0]['source']['data']);

        $this->assertArrayHasKey('error', $tools->run('read_document', ['file_id' => 'outside-1']));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'outside-1'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'oauth2.googleapis.com/token') && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer');
    }

    private function fakeDrive(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'drive-token', 'expires_in' => 3600]);
            }
            if (str_contains($url, '/files/doc-1/export')) {
                return Http::response('Article 1. Dogs under 40 pounds are allowed.');
            }
            if (str_contains($url, '/files/pdf-1')) {
                return Http::response('%PDF-1.4 minutes');
            }
            $query = $request->data()['q'] ?? '';
            if (str_contains($query, 'fullText')) {
                if (! str_contains($query, 'pets')) {
                    return Http::response(['files' => []]);
                }

                return Http::response(['files' => [['id' => 'outside-1'], ['id' => 'pdf-1']]]);
            }
            $children = [
                self::FOLDER => [
                    ['id' => 'doc-1', 'name' => 'Bylaws', 'mimeType' => 'application/vnd.google-apps.document', 'modifiedTime' => '2024-05-01T00:00:00Z'],
                    ['id' => 'minutes', 'name' => 'Minutes', 'mimeType' => 'application/vnd.google-apps.folder'],
                ],
                'minutes' => [['id' => 'pdf-1', 'name' => '2025 annual meeting.pdf', 'mimeType' => 'application/pdf', 'modifiedTime' => '2025-03-01T00:00:00Z', 'size' => '16']],
            ];
            foreach ($children as $folder => $files) {
                if (str_contains($query, "'{$folder}' in parents")) {
                    return Http::response(['files' => $files]);
                }
            }

            return Http::response([], 404);
        });
    }
}
