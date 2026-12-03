<?php

namespace Tests\Feature\OwnerPrivate;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 351 S-351.1: /owner/private's creative preview modal (markup, state and helpers) now comes from shared partials
 * that /ads_manager/daily-output also uses. /owner/private must render exactly as before: its modal markup, the
 * modal's state and its four helpers are compared with what the page rendered before spec 351 (fixture taken from the
 * base, whitespace collapsed because an @include indents only its first line).
 */
class CreativeModalSharedTest extends OwnerPrivateTestCase
{
    private const FIXTURE = __DIR__.'/fixtures/creative-modal-before-351.json';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // The layout's task badge and /owner/private's page list read these (as FitToWidthTest).
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->string('page_name')->nullable();
        });
        Schema::create('fee_settings', function (Blueprint $t) {
            $t->id();
            $t->string('setting_key');
            $t->decimal('setting_value', 14, 6)->nullable();
            $t->date('effective_date')->nullable();
            $t->string('description')->nullable();
            $t->string('host_scope')->nullable();
            $t->timestamps();
        });
    }

    /**
     * The three parts of the modal in a rendered /owner/private, whitespace collapsed.
     *
     * @return array{markup: string, state: string, helpers: string}
     */
    public static function parts(string $html): array
    {
        $cut = function (string $from, string $to) use ($html): string {
            $a = strpos($html, $from);
            $b = $a === false ? false : strpos($html, $to, $a + strlen($from));
            if ($a === false || $b === false) {
                return '';
            }

            return trim(preg_replace('/\s+/u', ' ', substr($html, $a, $b - $a)));
        };

        return [
            'markup' => $cut('<template x-if="creativeModal.open">', '<script>'),
            'state' => $cut('creativeModal: {', '},'),
            'helpers' => $cut('async openCreativePreview(level, id, entityName, pageName){', 'async saveSnapshot(){'),
        ];
    }

    public static function roles(): array
    {
        return ['CEO' => ['CEO'], 'Marketing' => ['Marketing']];
    }

    #[DataProvider('roles')]
    public function test_S1_owner_private_renders_the_creative_modal_markup_and_script_exactly_as_before(string $role): void
    {
        $this->actingAs($this->user($role, strtolower($role).'@example.test'));
        $html = $this->get('/owner/private')->assertOk()->getContent();

        $before = json_decode((string) file_get_contents(self::FIXTURE), true);
        $now = self::parts($html);
        foreach (['markup', 'state', 'helpers'] as $part) {
            $this->assertNotSame('', $now[$part], "{$role}: {$part} is missing");
            $this->assertSame($before[$part], $now[$part], "{$role}: {$part} changed");
        }

        // Exactly one modal, one state and one set of helpers: the include doesn't double anything.
        foreach (['<template x-if="creativeModal.open">', 'creativeModal: {', 'async openCreativePreview(', 'fbEmbedSrc(adLink) {', 'pageInitial(pageName) {', 'avatarColor(pageName) {'] as $s) {
            $this->assertSame(1, substr_count($html, $s), "{$role}: expected exactly one: {$s}");
        }
        // The callers in the expanded campaigns panel are unchanged.
        $this->assertStringContainsString("openCreativePreview('adset', aset.ad_set_id, campRowName(aset, 'adsets'), row.page_name)", $html);
    }

    public function test_S1_the_embed_stays_limited_to_facebook_plugins(): void
    {
        $this->actingAs($this->user('CEO'));
        $helpers = self::parts($this->get('/owner/private')->assertOk()->getContent())['helpers'];

        $embed = substr($helpers, (int) strpos($helpers, 'fbEmbedSrc(adLink) {'));

        preg_match_all("#return '([^']*)#", $embed, $m);
        $this->assertSame(['', 'https://www.facebook.com/plugins/video.php?href=', 'https://www.facebook.com/plugins/post.php?href='], $m[1]);
    }
}
