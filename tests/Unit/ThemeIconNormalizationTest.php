<?php

namespace Tests\Unit;

use App\Models\SubThemeticArea;
use App\Models\ThemeticArea;
use Tests\TestCase;

/**
 * Regression: brand-family picks (fa-accusoft, fa-amilia, fa-accessible-icon)
 * rendered as missing-glyph boxes on the theme cards, because class "fa" draws
 * the solid font only. Anything the solid font cannot draw falls back.
 */
class ThemeIconNormalizationTest extends TestCase
{
    public function test_valid_solid_icons_pass_through(): void
    {
        $this->assertSame('fa-ambulance', ThemeticArea::normalizeIcon('fa-ambulance'));
        $this->assertSame('fa-pen', ThemeticArea::normalizeIcon('fa fa-pen'));
        $this->assertSame('fa-heart', ThemeticArea::normalizeIcon('fas fa-heart'));
        $this->assertSame('fa-book', ThemeticArea::normalizeIcon('book'));
    }

    public function test_brand_and_unknown_icons_fall_back_to_pen(): void
    {
        foreach (['fa-accusoft', 'fa-amilia', 'fa-accessible-icon', 'fa-ad', '', 'fa', '<script>', 'not an icon'] as $bad) {
            $this->assertSame(ThemeticArea::DEFAULT_ICON, ThemeticArea::normalizeIcon($bad), "fallback for '{$bad}'");
        }
        $this->assertSame('fa-pen', ThemeticArea::DEFAULT_ICON);
    }

    public function test_subthemes_use_the_same_policy_with_their_own_default(): void
    {
        $this->assertSame('fa-check-circle', SubThemeticArea::normalizeIcon('fa-accusoft'));
        $this->assertSame('fa-stethoscope', SubThemeticArea::normalizeIcon('fa-stethoscope'));
    }
}
