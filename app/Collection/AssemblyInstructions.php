<?php

namespace App\Collection;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The building instructions of an assembly, if its owner attached them.
 *
 * Any file goes — a PDF, a scan, a LDraw model, an archive — so unlike the
 * picture it keeps the name it was uploaded with: that is what the person gets
 * back when they download it. The name lives in the path itself, one directory
 * per entry, so as with the picture there is nothing in the database to fall
 * out of step with the file.
 */
class AssemblyInstructions
{
    private const DISK = 'images';

    private const DIR = 'assemblies/instructions';

    /** Upload limit in kilobytes, as Laravel's `max` rule counts them. */
    public const MAX_KB = 10240;

    private const FALLBACK = 'instruction';

    /** Path of the file on the disk, or null when there is none. */
    public function path(int $entryId): ?string
    {
        return Storage::disk(self::DISK)->files($this->dir($entryId))[0] ?? null;
    }

    /** The file's own name, as it is offered for download. */
    public function name(int $entryId): ?string
    {
        $path = $this->path($entryId);

        return $path === null ? null : substr($path, strlen($this->dir($entryId)) + 1);
    }

    /** Replaces whatever instructions the assembly had. */
    public function put(int $entryId, UploadedFile $file): void
    {
        $this->delete($entryId);

        Storage::disk(self::DISK)->put(
            $this->dir($entryId).'/'.self::safeName($file->getClientOriginalName()),
            $file->get(),
        );
    }

    public function delete(int $entryId): void
    {
        Storage::disk(self::DISK)->deleteDirectory($this->dir($entryId));
    }

    public function absolutePath(string $path): string
    {
        return Storage::disk(self::DISK)->path($path);
    }

    /**
     * A name the file can be stored under on any filesystem.
     *
     * The client chooses it, so it may carry a path, characters Windows
     * refuses, or nothing usable at all.
     */
    public static function safeName(string $name): string
    {
        // Not basename(): on Windows it takes "a:" for a drive and drops it,
        // so the same upload would be stored differently here and in the add-on.
        // A client that sends the name in its own code page would otherwise
        // make the /u pattern below fail and lose the extension with the rest.
        $name = str_replace('\\', '/', mb_scrub($name, 'UTF-8'));
        $slash = strrpos($name, '/');
        $name = $slash === false ? $name : substr($name, $slash + 1);
        $name = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '_', $name) ?? '';
        $name = trim($name, " .\t");

        if (mb_strlen($name) > 150) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $stem = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 140);
            $name = $extension === '' ? $stem : $stem.'.'.mb_substr($extension, 0, 9);
        }

        return $name === '' ? self::FALLBACK : $name;
    }

    private function dir(int $entryId): string
    {
        return self::DIR.'/'.$entryId;
    }
}
