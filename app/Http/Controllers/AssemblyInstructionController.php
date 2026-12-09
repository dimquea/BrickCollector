<?php

namespace App\Http\Controllers;

use App\Collection\AssemblyInstructions;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class AssemblyInstructionController extends Controller
{
    /**
     * Always a download, never a preview.
     *
     * The file can be anything its owner uploaded, an HTML page included, so
     * it is served as opaque bytes: an attachment, a generic type and no
     * sniffing. Shown inline, an uploaded page would run inside the
     * application's origin.
     */
    public function show(int $entry, AssemblyInstructions $instructions): Response
    {
        $path = $instructions->path($entry);

        if ($path === null) {
            return response()->noContent(404);
        }

        $response = new BinaryFileResponse($instructions->absolutePath($path), 200, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache',
        ]);

        $name = $instructions->name($entry);
        // The real name goes in filename*; old clients read the plain filename,
        // which must be ASCII, so they get a transliteration of it.
        $fallback = preg_replace('/[^\x20-\x7E]|[%\/\\\\"]/', '_', Str::ascii($name));

        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, $fallback);

        return $response;
    }
}
