<?php

namespace Tests\Unit;

use App\Features\Admin\Support\AdminPath;
use Tests\TestCase;

/**
 * `ADMIN_PATH` decides where the console lives. Anything unusable falls back to
 * "admin" rather than registering odd routes, and the helpers used by the
 * layout/JS always produce a rooted path.
 */
class AdminPathTest extends TestCase
{
    public function test_it_keeps_usable_paths_and_normalises_slashes(): void
    {
        $this->assertSame('admin', AdminPath::normalise('admin'));
        $this->assertSame('admin', AdminPath::normalise('  admin  '));
        $this->assertSame('admin', AdminPath::normalise('/admin/'));
        $this->assertSame('control-room', AdminPath::normalise('/control-room'));
        $this->assertSame('manage/console', AdminPath::normalise('manage//console/'));
        $this->assertSame('v2.admin_1', AdminPath::normalise('v2.admin_1'));
    }

    public function test_it_falls_back_to_the_default_for_unusable_values(): void
    {
        $this->assertSame('admin', AdminPath::normalise(null));
        $this->assertSame('admin', AdminPath::normalise(''));
        $this->assertSame('admin', AdminPath::normalise('   '));
        $this->assertSame('admin', AdminPath::normalise('///'));
        $this->assertSame('admin', AdminPath::normalise('has space'));
        $this->assertSame('admin', AdminPath::normalise('que?ry'));
        $this->assertSame('admin', AdminPath::normalise('hash#tag'));
        $this->assertSame('admin', AdminPath::normalise('../etc'));
        $this->assertSame('admin', AdminPath::normalise('a/../b'));
        $this->assertSame('admin', AdminPath::normalise('http://example.test/admin'));
    }

    public function test_the_base_path_used_by_the_layout_follows_the_configuration(): void
    {
        config(['admin.path' => 'manage/console']);
        $this->assertSame('/manage/console', AdminPath::base());

        config(['admin.path' => '/admin/']);
        $this->assertSame('/admin', AdminPath::base());

        // A bad value can never collapse the console onto the site root.
        config(['admin.path' => '']);
        $this->assertSame('/admin', AdminPath::base());
    }
}
