<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class UploadController extends Controller
{
    // Max accepted size of a single chunk. 
    private const MAX_CHUNK_KB = 2 * 1024;

    // Max number of chunks per file. Caps at ~225 MB
    private const MAX_CHUNKS = 150;

    private const ALLOWED_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
    ];

    // Receive a chunk of a file. When last arrives, join and return its path
    public function chunk(Request $request) {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index'     => ['required', 'integer', 'min:0'],
            'total'     => ['required', 'integer', 'min:1', 'max:' . self::MAX_CHUNKS],
            'file'      => ['required', 'array', 'size:1'],
            'file.0'    => ['required', 'file', 'max:' . self::MAX_CHUNK_KB],
        ]);

        if ($data['index'] >= $data['total']) {
            return response()->json(['message' => 'Invalid chunk index.'], 422);
        }

        $dir = 'chunks/' . $data['upload_id'];
        $request->file('file')[0]->storeAs($dir, (string) $data['index'], 'local');

        $received = count(Storage::disk('local')->files($dir));

        if ($received < $data['total']) {
            return response()->json([
                'received' => $received,
                'total'    => (int) $data['total'],
            ]);
        }

        return $this->assemble($dir, $data['total']);
    }

    private function assemble(string $dir, int $total)
    {
        $disk = Storage::disk('local');

        // Verify that all chunks are present 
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

        if (!isset(self::ALLOWED_TYPES[$mime])) {
            unlink($assembled);
            return response()->json(['message' => 'The file must be an image.'], 422);
        }

        // TODO: run image compression

        $name = Str::uuid() . '.' . self::ALLOWED_TYPES[$mime];
        $path = Storage::disk('public')->putFileAs('gallery-temp', new File($assembled), $name);
        unlink($assembled);

        return response()->json(['path' => $path]);
    }
}
