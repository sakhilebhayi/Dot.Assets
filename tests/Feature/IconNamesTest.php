<?php

namespace Tests\Feature;

use App\Support\Icons;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** An icon name the set does not have draws a plain square. Every literal name used in a view must exist. */
class IconNamesTest extends TestCase
{
    public function test_every_literal_icon_name_in_the_views_exists(): void
    {
        $missing = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            $source = $file->getContents();

            // icon="name" on buttons and empty states, and name="name" on <x-ds.icon>.
            preg_match_all('/\bicon="([a-z0-9-]+)"/', $source, $a);
            preg_match_all('/<x-ds\.icon\s+name="([a-z0-9-]+)"/', $source, $b);

            foreach (array_unique(array_merge($a[1], $b[1])) as $name) {
                if (! Icons::has($name)) {
                    $missing[] = $file->getRelativePathname().': '.$name;
                }
            }
        }

        $this->assertSame([], $missing, 'These icon names do not exist in App\Support\Icons.');
    }
}
