<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Read-only access to the association's shared Google Drive folder, through a Google service account the folder is shared with.
 */
class GoogleDriveDocuments
{
    /** Longest text handed to the assistant from one document: about 60,000 words, enough for the full bylaws. */
    public const MAX_TEXT_CHARACTERS = 300_000;

    /** Largest PDF passed to the assistant, which also keeps one request well under the Messages API size limit. */
    public const MAX_PDF_BYTES = 10_000_000;

    /** Largest Word, Excel or PowerPoint file downloaded for text extraction; most of a large one is usually embedded pictures. */
    public const MAX_OFFICE_BYTES = 25_000_000;

    /** Largest photo passed to the assistant; its base64 form must stay under the API's 5 MB image limit. */
    public const MAX_IMAGE_BYTES = 3_700_000;

    /** Image types the Messages API accepts. */
    private const IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    private const FOLDER = 'application/vnd.google-apps.folder';

    /** Google's own file types, exported to a format the assistant can read. */
    private const EXPORTS = [
        'application/vnd.google-apps.document' => 'text/plain',
        'application/vnd.google-apps.presentation' => 'text/plain',
        'application/vnd.google-apps.spreadsheet' => 'text/csv',
    ];

    public function isConfigured(): bool
    {
        return $this->credentials() !== null && config('association.documents_folder_id');
    }

    /**
     * Every file in the folder and its subfolders, cached for ten minutes.
     *
     * @return array<string, array{id: string, name: string, path: string, mime_type: string, modified: string, size: int|null}>
     */
    public function files(): array
    {
        return Cache::remember('assistant.drive.files', now()->addMinutes(10), function (): array {
            $files = [];
            $folders = [[config('association.documents_folder_id'), '']];
            // A cap on folders visited keeps a sharing mistake (a folder shared into itself) from looping forever.
            for ($visited = 0; $folders !== [] && $visited < 200; $visited++) {
                [$folderId, $path] = array_shift($folders);
                foreach ($this->children($folderId) as $item) {
                    $itemPath = ltrim($path.'/'.$item['name'], '/');
                    if ($item['mimeType'] === self::FOLDER) {
                        $folders[] = [$item['id'], $itemPath];

                        continue;
                    }
                    $files[$item['id']] = ['id' => $item['id'], 'name' => $item['name'], 'path' => $itemPath, 'mime_type' => $item['mimeType'],
                        'modified' => substr($item['modifiedTime'] ?? '', 0, 10), 'size' => isset($item['size']) ? (int) $item['size'] : null];
                }
            }

            return $files;
        });
    }

    /**
     * Files in the folder whose contents mention the given words, by Google Drive's full-text search.
     *
     * @return list<string> File ids, best match first.
     */
    public function searchContents(string $words): array
    {
        $files = $this->files();
        $query = "fullText contains '".addcslashes($words, "'\\")."' and trashed = false";
        $ids = $this->drive()->get('https://www.googleapis.com/drive/v3/files', [
            'q' => $query, 'fields' => 'files(id)', 'pageSize' => 100, 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true',
        ])->throw()->json('files.*.id', []);

        // The service account may see other files too, so only ones inside the association folder count.
        return array_values(array_filter($ids, fn (string $id) => isset($files[$id])));
    }

    /**
     * One file's contents: extracted text, or the PDF itself.
     *
     * @return array{type: 'text', text: string, truncated: bool}|array{type: 'pdf', base64: string}|array{type: 'image', media_type: string, base64: string}|array{type: 'unsupported', reason: string}
     */
    public function read(string $id): array
    {
        $file = $this->files()[$id] ?? null;
        if (! $file) {
            return ['type' => 'unsupported', 'reason' => 'That file is not in the association folder.'];
        }
        $mime = $file['mime_type'];
        if (isset(self::EXPORTS[$mime])) {
            return $this->text($this->drive()->get("https://www.googleapis.com/drive/v3/files/{$id}/export", ['mimeType' => self::EXPORTS[$mime]])->throw()->body());
        }
        if ($mime === 'application/pdf') {
            if (($file['size'] ?? 0) > self::MAX_PDF_BYTES) {
                return ['type' => 'unsupported', 'reason' => 'This PDF is too large to read here. Open it in Google Drive.'];
            }

            return ['type' => 'pdf', 'base64' => base64_encode($this->download($id))];
        }
        if (OfficeText::supports($mime)) {
            if (($file['size'] ?? 0) > self::MAX_OFFICE_BYTES) {
                return ['type' => 'unsupported', 'reason' => 'This file is too large to read here. Open it in Google Drive.'];
            }

            return $this->text(app(OfficeText::class)->extract($this->download($id), $mime));
        }
        if (in_array($mime, self::IMAGES, true)) {
            if (($file['size'] ?? 0) > self::MAX_IMAGE_BYTES) {
                return ['type' => 'unsupported', 'reason' => 'This image is too large to view here. Open it in Google Drive.'];
            }

            return ['type' => 'image', 'media_type' => $mime, 'base64' => base64_encode($this->download($id))];
        }
        if (str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/csv'], true)) {
            return $this->text($this->download($id));
        }

        return ['type' => 'unsupported', 'reason' => 'The assistant can read Google and Office documents, spreadsheets and slides, PDFs, photos and text files, not '.$mime.' files. Open it in Google Drive.'];
    }

    public function link(string $id): string
    {
        return 'https://drive.google.com/file/d/'.$id.'/view';
    }

    /**
     * @return list<array{id: string, name: string, mimeType: string, modifiedTime?: string, size?: string}>
     */
    private function children(string $folderId): array
    {
        $items = [];
        $pageToken = null;
        do {
            $page = $this->drive()->get('https://www.googleapis.com/drive/v3/files', array_filter([
                'q' => "'".addcslashes($folderId, "'\\")."' in parents and trashed = false",
                'fields' => 'nextPageToken, files(id, name, mimeType, modifiedTime, size)', 'pageSize' => 1000, 'orderBy' => 'name',
                'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true', 'pageToken' => $pageToken,
            ]))->throw()->json();
            $items = [...$items, ...($page['files'] ?? [])];
            $pageToken = $page['nextPageToken'] ?? null;
        } while ($pageToken);

        return $items;
    }

    private function download(string $id): string
    {
        return $this->drive()->get("https://www.googleapis.com/drive/v3/files/{$id}", ['alt' => 'media', 'supportsAllDrives' => 'true'])->throw()->body();
    }

    /**
     * @return array{type: 'text', text: string, truncated: bool}
     */
    private function text(string $contents): array
    {
        $contents = mb_convert_encoding($contents, 'UTF-8', 'UTF-8');

        return ['type' => 'text', 'text' => mb_substr($contents, 0, self::MAX_TEXT_CHARACTERS), 'truncated' => mb_strlen($contents) > self::MAX_TEXT_CHARACTERS];
    }

    private function drive(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(10)->timeout(60)->withToken($this->accessToken());
    }

    /**
     * A read-only Drive access token for the service account, from a signed JWT (Google's OAuth flow for server-to-server calls).
     */
    private function accessToken(): string
    {
        return Cache::remember('assistant.drive.token', now()->addMinutes(50), function (): string {
            $credentials = $this->credentials() ?? throw new \RuntimeException('Google Drive is not connected.');
            $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
            $now = time();
            $unsigned = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$encode(json_encode([
                'iss' => $credentials['client_email'], 'scope' => 'https://www.googleapis.com/auth/drive.readonly',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('The Google service account key could not sign a request.');
            }

            return Http::asForm()->connectTimeout(10)->timeout(30)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.$encode($signature),
            ])->throw()->json('access_token');
        });
    }

    /**
     * @return array{client_email: string, private_key: string}|null
     */
    private function credentials(): ?array
    {
        $encoded = config('services.google_drive.credentials_base64');
        $credentials = $encoded ? json_decode((string) base64_decode($encoded, true), true) : null;

        return isset($credentials['client_email'], $credentials['private_key']) ? $credentials : null;
    }
}
