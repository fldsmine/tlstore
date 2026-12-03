<?php

namespace App\Application\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Storing an upload under a name we choose, not the one PHP sniffs.
 *
 * `$file->store()` names a file after `UploadedFile::guessExtension()`, which
 * is derived from the MIME type detected in the file's *bytes* — not from the
 * name it arrived with. That is usually helpful and occasionally wrong: an APK
 * is a ZIP container, so on a server whose `fileinfo` reports
 * `application/zip` (or `application/x-zip-compressed`, or
 * `application/java-archive`) a perfectly good `tlstore.apk` is written to the
 * disk as `4f2c….zip`. Every link that then points at that path — the console
 * drawer, the update check, the public download page — hands people a "zip"
 * an Android phone will not install.
 *
 * Android builds therefore go through `storeApk()`: the name is still random
 * (no user-supplied paths, no overwritten releases), but the extension is the
 * one the caller declares instead of whatever a MIME guesser decided.
 */
final class Uploads
{
    /** The extension an uploaded Android build keeps on disk. */
    public const APK_EXTENSION = 'apk';

    /**
     * The MIME types an APK can be detected as. A build is a ZIP archive with an
     * `AndroidManifest.xml` inside, so detection depends on the libmagic build
     * of the host: any of these is the same file whose name ends in `.apk`.
     *
     * @var array<int, string>
     */
    public const APK_MIME_TYPES = [
        'application/vnd.android.package-archive',
        'application/zip',
        'application/x-zip',
        'application/x-zip-compressed',
        'application/java-archive',
    ];

    /**
     * Validation rules for an uploaded Android build.
     *
     * The name must end in `.apk` (`extensions`, the client's name) and the
     * bytes must be a ZIP container (`mimetypes`). `mimes:apk` is deliberately
     * not used: it compares the *sniffed* extension against `apk`, so on hosts
     * where an APK sniffs as a ZIP it rejects the build it should accept.
     *
     * @return array<int, string>
     */
    public static function apkRules(int $maxKilobytes = 204800): array
    {
        return [
            'nullable',
            'file',
            'extensions:'.self::APK_EXTENSION,
            'mimetypes:'.implode(',', self::APK_MIME_TYPES),
            'max:'.$maxKilobytes,
        ];
    }

    /**
     * Store an upload as `<random>.<extension>` and return the disk-relative
     * path, e.g. `app-releases/4f2c….apk`.
     */
    public static function storeWithExtension(
        UploadedFile $file,
        string $extension,
        string $directory,
        string $disk = 'public',
    ): string {
        $extension = ltrim(trim($extension), '.');
        $name = Str::random(40).($extension === '' ? '' : '.'.$extension);

        $path = $file->storeAs(trim($directory, '/'), $name, $disk);

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('The upload could not be stored.');
        }

        return $path;
    }

    /** Store an uploaded Android build, keeping the `.apk` extension. */
    public static function storeApk(UploadedFile $file, string $directory = 'app-releases', string $disk = 'public'): string
    {
        return self::storeWithExtension($file, self::APK_EXTENSION, $directory, $disk);
    }
}
