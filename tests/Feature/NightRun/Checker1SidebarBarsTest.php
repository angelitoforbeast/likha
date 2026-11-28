<?php

namespace Tests\Feature\NightRun;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Spec 318: the bars fixed to the window on Checker 1 (heading, filter bar, AI Checker bar) and on Page + FB name start at
 * the content edge (`lk-content-x`, which follows the sidebar's open and rail widths) instead of `left: 0; width: 100vw`,
 * so the sidebar no longer covers the title, the date input and the left of the rows.
 */
class Checker1SidebarBarsTest extends NightAstraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Every view goes through the AppServiceProvider composer that counts the user's tasks.
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
    }

    private function page(string $url): TestResponse
    {
        return $this->actingAs($this->user())->get($url)->assertOk();
    }

    /** The opening tag of the element with this id or first class, as rendered. */
    private function tag(string $html, string $pattern): string
    {
        $this->assertSame(1, preg_match($pattern, $html, $m), "found {$pattern}");

        return $m[0];
    }

    /** The page's own `.sticky-header { ... }` rule. */
    private function stickyRule(string $html): string
    {
        return $this->tag($html, '/\.sticky-header\s*\{[^}]*\}/');
    }

    public function test_checker_1_bars_start_at_the_content_edge(): void
    {
        $order = $this->order(['PAGE' => 'Alpha Shop']);
        $html  = $this->page('/encoder/checker_1?date=' . self::ORDERS)->getContent();
        $this->assertStringContainsString('data-id="' . $order->id . '"', $html, 'the rows render');

        foreach (['/<div class="sticky-header[^"]*"/', '/<div id="fixed-header"[^>]*>/', '/<div id="aiCheckerBar"[^>]*>/'] as $pattern) {
            $tag = $this->tag($html, $pattern);
            $this->assertStringContainsString('lk-content-x', $tag);
            $this->assertStringNotContainsString('left-0', $tag);
            $this->assertStringNotContainsString('right-0', $tag);
        }

        $rule = $this->stickyRule($html);
        $this->assertStringNotContainsString('100vw', $rule);
        $this->assertDoesNotMatchRegularExpression('/\bleft\s*:/', $rule);
    }

    public function test_page_name_heading_starts_at_the_content_edge(): void
    {
        $html = $this->page('/encoder/page-name?date=' . self::ORDERS)->getContent();

        $this->assertStringContainsString('lk-content-x', $this->tag($html, '/<div class="sticky-header[^"]*"/'));
        $rule = $this->stickyRule($html);
        $this->assertStringNotContainsString('100vw', $rule);
        $this->assertDoesNotMatchRegularExpression('/\bleft\s*:/', $rule);
    }

    public function test_the_layout_moves_the_class_with_the_sidebar_and_rail(): void
    {
        $html = $this->page('/encoder/page-name?date=' . self::ORDERS)->getContent();

        // Phones (sidebar is a drawer): full width. Desktop: beside the open sidebar, or beside the rail when collapsed.
        $this->assertMatchesRegularExpression('/\.lk-content-x\s*\{\s*left:\s*0;\s*right:\s*0;/', $html);
        $desktop = substr($html, strpos($html, '@media (min-width: 1024px)'));
        $this->assertMatchesRegularExpression('/\.lk-content-x\s*\{\s*left:\s*var\(--lk-w\);\s*\}/', $desktop);
        $this->assertMatchesRegularExpression('/html\[data-nav-rail\] \.lk-content-x\s*\{\s*left:\s*var\(--lk-rail\);\s*\}/', $desktop);
    }
}
