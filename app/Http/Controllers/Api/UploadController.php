<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class UploadController extends Controller
{
    // Max accepted size of a single chunk. 
    private const MAX_CHUNK_KB = 2 * 1024;

    // Max number of chunks per file. Caps at ~225 MB
    private const MAX_CHUNKS = 150;

    private const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    // Temporary storage for images not assigned to a gallery yet.
    private const PENDING_FOLDER = 'pending';

    public function __construct(private UploadService $uploads)
    {
    }

    // Receive a single chunk of an upload. Returns progress until final chunk arrives, at which
    // point the chunks are reassembled and the public path is returned.
    public function chunk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index'     => ['required', 'integer', 'min:0'],
            'total'     => ['required', 'integer', 'min:1', 'max:' . self::MAX_CHUNKS],
            'filename'  => ['required', 'string', 'max:255'],
            'file'      => ['required', 'array', 'size:1'],
            'file.0'    => ['required', 'file', 'max:' . self::MAX_CHUNK_KB],
        ]);

        if ($data['index'] >= $data['total']) {
            return response()->json(['message' => 'Invalid chunk index.'], 422);
        }

        // Store the chunk under a directory unique to this upload.
        $dir = 'chunks/' . $data['upload_id'];
        $request->file('file')[0]->storeAs($dir, (string) $data['index'], 'local');

        $received = count(Storage::disk('local')->files($dir));

        if ($received < $data['total']) {
            return response()->json([
                'received' => $received,
                'total'    => (int) $data['total'],
            ]);
        }

        return $this->assemble($dir, (int) $data['total'], $data['filename']);
    }

    // Reassemble the chunks into a single file
    private function assemble(string $dir, int $total, string $filename): JsonResponse
    {
        $disk = Storage::disk('local');

        for ($i = 0; $i < $total; $i++) {
            if (! $disk->exists("{$dir}/{$i}")) {
                return response()->json(['message' => "Missing chunk {$i}."], 422);
            }
        }

        $assembled = tempnam(sys_get_temp_dir(), 'upload_');
        $out = fopen($assembled, 'wb');

        for ($i = 0; $i < $total; $i++) {
            $in = fopen($disk->path("{$dir}/{$i}"), 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }

        fclose($out);
        $disk->deleteDirectory($dir);

        $mime = mime_content_type($assembled);

        if (!in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            unlink($assembled);
            return response()->json(['message' => 'The file must be an image.'], 422);
        }

        // Wrap the assembled file so it can be handed to UploadService
        $file = new UploadedFile($assembled, $filename, $mime, null, true);
        $path = $this->uploads->store($file, self::PENDING_FOLDER);

        return response()->json(['path' => $path]);
    }
}
