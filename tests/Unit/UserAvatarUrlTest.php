<?php

namespace Tests\Unit;

use App\Application\Support\Media;
use App\Models\User;
use Tests\TestCase;

/**
 * `users.avatar` / `users.cover_image` hold whatever the writer stored: a
 * disk-relative path from the app's upload endpoint, a root-relative
 * "/storage/…" path from older rows, or an absolute URL from a social login.
 * The model must expose one public URL for all of them.
 */
class UserAvatarUrlTest extends TestCase
{
    public function test_the_avatar_url_is_resolved_from_every_shape_the_column_holds(): void
    {
        $base = rtrim((string) config('filesystems.disks.public.url'), '/');
        $this->assertNotSame('', $base, 'The public disk needs a URL for the assertion to mean anything.');

        // Disk-relative path (what the mobile upload endpoint stores).
        $this->assertSame(
            $base.'/avatar/user02.jpg',
            (new User(['avatar' => 'avatar/user02.jpg']))->avatar_url
        );

        // Root-relative path already pointing at the storage symlink.
        $this->assertSame(
            $base.'/avatar/user01.avif',
            (new User(['avatar' => '/storage/avatar/user01.avif']))->avatar_url
        );

        // Absolute URLs (social logins, or a row saved from the admin form) pass through.
        $this->assertSame(
            'https://cdn.example.test/avatar/user03.png',
            (new User(['avatar' => 'https://cdn.example.test/avatar/user03.png']))->avatar_url
        );

        // Nothing stored: no <img> at all, the console shows initials.
        $this->assertNull((new User(['avatar' => null]))->avatar_url);
        $this->assertNull((new User(['avatar' => '']))->avatar_url);
        $this->assertNull((new User(['avatar' => '   ']))->avatar_url);
    }

    public function test_the_cover_image_is_normalised_the_same_way(): void
    {
        $base = rtrim((string) config('filesystems.disks.public.url'), '/');

        $this->assertSame(
            $base.'/covers/2026/09/cover.png',
            (new User(['cover_image' => 'covers/2026/09/cover.png']))->cover_image_url
        );
        $this->assertNull((new User(['cover_image' => null]))->cover_image_url);
    }

    public function test_the_raw_column_is_untouched_so_storage_paths_still_work(): void
    {
        $user = new User(['avatar' => 'avatar/user02.jpg']);

        // Anything that deletes or moves the file needs the stored path, not the URL.
        $this->assertSame('avatar/user02.jpg', $user->avatar);
        $this->assertSame(Media::url('avatar/user02.jpg'), $user->avatar_url);
    }
}
