<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The theme (public/assets/css/style.css) redefines `fs-N` as N/16 rem —
 * `fs-4` is 4px, not Bootstrap's 1.5rem — and loads after Bootstrap, so it
 * wins. Bootstrap's single-digit sizes therefore render as unreadable 1–9px
 * text: the platform's money tiles and the manager dashboard both shipped
 * like that (found in Firefox, 2026-11-24). Use the theme's pixel classes
 * (fs-16, fs-20, fs-24, fs-28, fs-32, fs-40) instead.
 */
class ThemeFontSizeClassesTest extends TestCase
{
    public function test_no_view_uses_a_single_digit_font_size_class(): void
    {
        $offenders = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            foreach (preg_split('/\R/', $file->getContents()) as $i => $line) {
                if (preg_match('/class="[^"]*\bfs-[1-9]\b/', $line)) {
                    $offenders[] = $file->getRelativePathname() . ':' . ($i + 1);
                }
            }
        }

        $this->assertSame([], $offenders, "These use Bootstrap's fs-1…fs-9, which this theme turns into 1–9px text:\n  " . implode("\n  ", $offenders));
    }
}
