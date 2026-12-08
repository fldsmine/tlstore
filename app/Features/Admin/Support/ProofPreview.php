<?php

namespace App\Features\Admin\Support;

use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Proof attachments shown in the moderation queues and consoles.
 *
 * Uploads live on the private `local` disk and are streamed through an audited,
 * role-gated route. That route answers *inline* by default so the admin can
 * preview the upload in the queue's dialog; `?download=1` is the explicit save.
 * This helper builds the payload the queue script needs for either action, so
 * every queue (deposits, ad shares, sponsored tasks, …) advertises a proof the
 * same way.
 *
 * Because those uploads are private, `Media::url()` (which points at
 * `/storage/...`) can never reach them: the file has to be found on a disk and
 * streamed. [disk] is that lookup.
 */
final class ProofPreview
{
    /**
     * Where uploads may live, in the order they are tried.
     *
     * `local` is the deployment default and holds `storage/app/private`; a row
     * written while `FILESYSTEM_DISK=public` sits in `storage/app/public`
     * instead, and an old row may still name either, so both are checked.
     */
    private const DISKS = ['local', 'public'];

    /** Extensions the browser can paint inside an <img>, used when the MIME type is inconclusive. */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'svg', 'heic', 'heif'];

    /** Used when the disk cannot report a MIME type (Flysystem returns octet-stream for some uploads). */
    private const IMAGE_MIMES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'heic' => 'image/heic',
        'heif' => 'image/heif',
    ];

    /**
     * The storage key a stored value names.
     *
     * Rows hold a disk-relative key (`sponsored-task-proofs/7/proof.jpg`), but a
     * legacy row may hold `/storage/…` or a full URL. Those all name the same
     * object inside an upload disk, so the prefix is stripped before the lookup.
     */
    public static function path(?string $path): string
    {
        $path = trim((string) $path);

        if ($path === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $path) === 1) {
            $parsed = parse_url($path, PHP_URL_PATH);
            $path = is_string($parsed) ? $parsed : '';
        }

        $path = preg_replace('#^(?:\./)?/?storage/#i', '', $path) ?? $path;

        return ltrim($path, '/');
    }

    /**
     * Which upload disk actually holds this file, or null when none does.
     *
     * This is what makes a private upload previewable: the disk is asked, the
     * URL is never guessed.
     */
    public static function disk(?string $path): ?string
    {
        $path = self::path($path);

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        foreach (self::DISKS as $name) {
            try {
                if (Storage::disk($name)->exists($path)) {
                    return $name;
                }
            } catch (Throwable) {
                // A disk this deployment does not configure is simply skipped.
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed> the evidence item, or an empty array when there is nothing to preview
     */
    public static function evidence(?string $path, string $previewUrl, string $downloadUrl, string $label = 'Proof'): array
    {
        $name = self::disk($path);
        $path = self::path($path);

        if ($name === null || $path === '') {
            return [];
        }

        $disk = Storage::disk($name);
        $mime = self::mimeType($disk, $path);
        $type = self::isImage($path, $mime);

        return [
            'label' => $label,
            'url' => $previewUrl,
            'download_url' => $downloadUrl,
            'type' => $type,
            'mime' => self::publicMime($path, $mime, $type),
            'size' => self::size(self::bytes($disk, $path)),
        ];
    }

    private static function mimeType(mixed $disk, string $path): ?string
    {
        try {
            $mime = $disk->mimeType($path);
        } catch (Throwable) {
            return null;
        }

        return filled($mime) ? (string) $mime : null;
    }

    private static function bytes(mixed $disk, string $path): int
    {
        try {
            return (int) $disk->size($path);
        } catch (Throwable) {
            return 0;
        }
    }

    private static function publicMime(string $path, ?string $mime, string $type): string
    {
        if (filled($mime) && ! in_array($mime, ['application/octet-stream', 'text/plain', 'inode/x-empty'], true)) {
            return (string) $mime;
        }

        if ($type !== 'image') {
            return 'application/octet-stream';
        }

        return self::IMAGE_MIMES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'image/*';
    }

    private static function isImage(string $path, ?string $mime): string
    {
        if (str_starts_with((string) $mime, 'image/')) {
            return 'image';
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)
            ? 'image'
            : 'file';
    }

    private static function size(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1).' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0).' KB';
        }

        return $bytes.' B';
    }
}
