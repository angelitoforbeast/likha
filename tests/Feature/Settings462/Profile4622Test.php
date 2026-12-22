<?php

namespace Tests\Feature\Settings462;

use App\Models\User;
use App\Support\Company;
use App\Support\CompanyProfile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/CompanySettingsTestCase.php';

/**
 * Amendment 462-2: the company card is a profile shown first (band, big logo or initials, name, chips, short profile,
 * Edit profile); Edit profile opens the form in place (logo, name, industry, business type, short profile; Save, Cancel).
 * The Owner or a CEO renames the company (its `name` row only) and uploads, replaces or removes the logo. The bot gets
 * the same through the identity API.
 */
class Profile4622Test extends CompanySettingsTestCase
{
    /** A picture of $type (png, jpeg, webp, gif) as bytes; $noise makes it big (it barely compresses). */
    private function picture(string $type = 'png', int $w = 64, int $h = 64, bool $noise = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 200));
        if ($noise) {
            for ($x = 0; $x < $w; $x++) for ($y = 0; $y < $h; $y++) imagesetpixel($im, $x, $y, mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        match ($type) { 'jpeg' => imagejpeg($im, null, 100), 'webp' => imagewebp($im, null, 100), 'gif' => imagegif($im), default => imagepng($im, null, 0) };

        return (string) ob_get_clean();
    }

    private function upload(string $bytes, string $name = 'logo.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'logo462');
        file_put_contents($path, $bytes);
        $this->files[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) @unlink($f);
        parent::tearDown();
    }

    /** POST /company/profile as $user with the page's fields (name and industry kept unless given). */
    private function save(User $user, array $fields, array $files = [])
    {
        $this->actingAs($user);

        return $this->call('POST', self::INCEPXION . '/company/profile', $fields + ['name' => Company::name('likha'), 'industry' => '', 'profile' => ''], [], $files);
    }

    private function logoPath(): ?string
    {
        return CompanyProfile::logo('likha');
    }

    /** The profile card (view part) of the page. */
    private function card(string $html): string
    {
        $this->assertMatchesRegularExpression('/<section [^>]*data-company-card[^>]*>(.*?)<\/section>/s', $html);
        preg_match('/<section [^>]*data-company-card[^>]*>(.*?)<\/section>/s', $html, $m);

        return $m[0];
    }

    // ---- the view first ----

    public function test_S1a2_the_profile_shows_first_and_the_form_waits_for_edit_profile(): void
    {
        CompanyProfile::save('likha', ['industry' => 'dental_clinic', 'industry_other' => null, 'profile' => 'Smiles for everyone.']);
        $card = $this->card($this->settingsPage($this->person('likha', 'Owner')));

        // Alpine state: the view, not the form.
        $this->assertMatchesRegularExpression('/x-data="\{\s*editing:\s*false\b/', $card);
        $this->assertMatchesRegularExpression('/<div [^>]*data-profile-view[^>]*x-show="!editing"/', $card);
        $this->assertMatchesRegularExpression('/<form [^>]*data-profile-form[^>]*x-show="editing"[^>]*x-cloak/', $card);
        $this->assertMatchesRegularExpression('/<div [^>]*data-profile-band/', $card);
        $this->assertMatchesRegularExpression('/<h2 [^>]*data-profile-name[^>]*>\s*Likha\s*<\/h2>/', $card);
        $this->assertMatchesRegularExpression('/data-profile-chip="industry"[^>]*>\s*Dental clinic\s*</', $card);
        $this->assertMatchesRegularExpression('/data-profile-chip="business_type"[^>]*>\s*Orders\s*</', $card);
        $this->assertMatchesRegularExpression('/data-profile-text[^>]*>\s*Smiles for everyone\.\s*</', $card);
        $this->assertMatchesRegularExpression('/<button [^>]*type="button"[^>]*data-edit-profile[^>]*>\s*(<i[^>]*><\/i>)?\s*Edit profile\s*<\/button>/', $card);
        $this->assertMatchesRegularExpression('/data-company-initials[^>]*>\s*LI\s*</', $card);
        // The form's parts and its two buttons; Cancel resets the form and goes back to the view.
        foreach (['Change logo', 'Company name', 'Industry', 'Your industry', 'Business type', 'Short profile'] as $label) $this->assertStringContainsString($label, $card);
        $this->assertMatchesRegularExpression('/<form [^>]*enctype="multipart\/form-data"/', $card);
        $this->assertMatchesRegularExpression('/<input [^>]*type="file"[^>]*name="logo"[^>]*accept="image\/png,image\/jpeg,image\/webp"/', $card);
        $this->assertMatchesRegularExpression('/<input [^>]*name="name"[^>]*value="Likha"/', $card);
        $this->assertMatchesRegularExpression('/<button [^>]*type="submit"[^>]*>\s*Save\s*<\/button>/', $card);
        $this->assertMatchesRegularExpression('/<button [^>]*type="button"[^>]*data-cancel-edit[^>]*@click="cancel\(\)"[^>]*>\s*Cancel\s*<\/button>/', $card);
        $this->assertStringContainsString('cancel()', $card);
        $this->assertStringContainsString('$refs.form.reset()', $card);
        // No logo yet: nothing to remove.
        $this->assertDoesNotMatchRegularExpression('/data-remove-logo/', $card);
    }

    public function test_S1a2_the_band_is_one_flat_brand_blue_and_no_purple_or_cyan_on_the_page(): void
    {
        $html = $this->settingsPage($this->person('likha', 'Owner'));
        $this->assertMatchesRegularExpression('/<style>\s*\.cs-wrap.*?<\/style>/s', $html);
        preg_match('/<style>\s*\.cs-wrap.*?<\/style>/s', $html, $m);
        $this->assertMatchesRegularExpression('/\.cs-band \{[^}]*background: var\(--lk-accent\);[^}]*\}/', $m[0]);
        $this->assertStringNotContainsString('gradient', $m[0]);
        $this->assertStringContainsString('--lk-accent: #2563eb;', $html, 'the brand blue (blue-600)');
        foreach (['indigo', 'violet', 'purple', 'cyan', 'fuchsia'] as $tone) $this->assertStringNotContainsString($tone, $html, $tone);
    }

    public function test_S1a2_an_empty_profile_says_so_and_no_chip_for_an_unset_industry(): void
    {
        $card = $this->card($this->settingsPage($this->person('likha', 'CEO')));
        $this->assertMatchesRegularExpression('/data-profile-text[^>]*data-empty[^>]*>\s*No short profile yet\s*</', $card);
        $this->assertStringNotContainsString('data-profile-chip="industry"', $card);
        $this->assertMatchesRegularExpression('/data-profile-chip="business_type"[^>]*>\s*Orders\s*</', $card);
    }

    public function test_S1a2_a_good_save_shows_the_view_with_saved(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->save($ceo, ['industry' => 'restaurant', 'profile' => 'Good food.'])->assertRedirect('/company/settings')->assertSessionHas('success', 'Saved.');
        $html = $this->get(self::INCEPXION . '/company/settings')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/role="status"[^>]*>.*?Saved\./s', $html);
        $this->assertMatchesRegularExpression('/x-data="\{\s*editing:\s*false\b/', $this->card($html));
        $this->assertMatchesRegularExpression('/data-profile-text[^>]*>\s*Good food\.\s*</', $html);
    }

    public function test_S1a2_a_failed_save_reopens_the_form_with_the_errors_and_the_typed_values(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->save($owner, ['name' => 'X', 'industry' => 'other', 'industry_other' => '', 'profile' => 'Typed text'])
            ->assertRedirect('/company/settings')->assertSessionHasErrors(['name', 'industry_other']);
        $card = $this->card($this->get(self::INCEPXION . '/company/settings')->assertOk()->getContent());
        $this->assertMatchesRegularExpression('/x-data="\{\s*editing:\s*true\b/', $card);
        $this->assertMatchesRegularExpression('/<input [^>]*name="name"[^>]*value="X"/', $card);
        $this->assertStringContainsString('Typed text', $card);
        $this->assertMatchesRegularExpression('/data-field-error="name"[^>]*>\s*Type the company name\.\s*</', $card);
        $this->assertMatchesRegularExpression('/data-field-error="industry_other"/', $card);
        // Nothing saved.
        $this->assertSame('Likha', Company::name('likha'));
        $this->assertNull(CompanyProfile::profile('likha'));
    }

    // ---- the company name ----

    public function test_S1a2_the_owner_renames_the_company_and_only_the_name_row_changes(): void
    {
        $owner = $this->person('likha', 'Owner', null, 'Active', 'Owner Likha');
        $other = $this->person('likha', 'Marketing');
        $hostKeys = \App\Models\AllowedIp::hostKeys('likha');
        $rows = fn () => DB::table('app_settings')->where('key', 'not like', 'company.likha.name')->whereNotIn('key', ['industry', 'industry_other', 'company_profile'])
            ->where('key', 'not like', 'company.likha.industry%')->where('key', 'not like', 'company.likha.company_profile')
            ->orderBy('key')->get(['key', 'value'])->map(fn ($r) => [$r->key, $r->value])->all();
        $before = $rows();
        $slugs = array_keys(Company::companies());

        $this->save($owner, ['name' => '  Likha   Home  '])->assertRedirect('/company/settings')->assertSessionHas('success', 'Saved.');

        $this->assertSame('Likha Home', DB::table('app_settings')->where('key', 'company.likha.name')->value('value'));
        $this->assertSame('Likha Home', Company::name('likha'));
        $this->assertSame($before, $rows(), 'every other row is as it was');
        $this->assertSame($slugs, array_keys(Company::companies()), 'the slugs are the same');
        $this->assertSame('likha', Company::ofUser($owner->fresh()));
        $this->assertSame('likha', Company::ofUser($other->fresh()));
        $this->assertSame($hostKeys, \App\Models\AllowedIp::hostKeys('likha'));
        // The page, the company label of the people list, and the bot's payload show the new name.
        $html = $this->get(self::INCEPXION . '/company/settings')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-profile-name[^>]*>\s*Likha Home\s*</', $html);
        $this->assertMatchesRegularExpression('/data-company-initials[^>]*>\s*LH\s*</', $html);
        $this->assertMatchesRegularExpression('/data-company="likha"[^>]*>\s*Likha Home\s*</', $this->get(self::INCEPXION . '/owner/users')->assertOk()->getContent());
        $j = json_decode($this->api('GET', 'company-settings', null, $owner)->getContent(), true);
        $this->assertSame(['name' => 'Likha Home', 'slug' => 'likha', 'logo_url' => null], $j['company']);
        // The other company is untouched.
        $this->assertSame('Incepxion', Company::name('incepxion'));
    }

    public function test_S1a2_the_name_must_be_2_to_80_characters(): void
    {
        $ceo = $this->person('likha', 'CEO');
        foreach (['' => 'Type the company name.', ' A ' => 'Type the company name.', str_repeat('n', 81) => 'Company name: up to 80 characters.'] as $name => $msg) {
            $this->save($ceo, ['name' => $name])->assertSessionHasErrors(['name' => $msg]);
            $this->assertSame('Likha', Company::name('likha'));
        }
        $this->save($ceo, ['name' => str_repeat('n', 80)])->assertSessionHas('success', 'Saved.');
        $this->assertSame(str_repeat('n', 80), Company::name('likha'));
    }

    // ---- the logo ----

    public function test_S1a2_upload_png_jpg_and_webp_each_replacing_the_last_and_deleting_its_file(): void
    {
        $owner = $this->person('likha', 'Owner');
        $last = null;
        foreach (['png' => 'logo.png', 'jpeg' => 'logo.jpg', 'webp' => 'logo.webp'] as $type => $file) {
            $this->save($owner, [], ['logo' => $this->upload($this->picture($type), $file)])->assertSessionHas('success', 'Saved.');
            $path = $this->logoPath();
            $this->assertIsString($path, $type);
            $this->assertTrue(Storage::disk('local')->exists($path), $type);
            if ($last !== null) {
                $this->assertNotSame($last, $path);
                $this->assertFalse(Storage::disk('local')->exists($last), "{$type}: the old file is deleted");
            }
            $last = $path;
        }
        $card = $this->card($this->get(self::INCEPXION . '/company/settings')->getContent());
        $this->assertMatchesRegularExpression('/<img [^>]*data-company-logo[^>]*src="[^"]*signature=/', $card);
        $this->assertStringNotContainsString('data-company-initials', $card);
        $this->assertMatchesRegularExpression('/data-remove-logo/', $card);
    }

    /** Amendment 462-3: the sign-up's limit (1 MB, under 2 MB) on the page too. */
    public function test_S1a2_the_logo_limit_is_the_sign_ups_1_mb(): void
    {
        $this->assertSame(\App\Services\CompanySignup\SignupLogo::MAX_BYTES, \App\Support\CompanyLogo::MAX_BYTES);
        $this->assertSame(1048576, \App\Support\CompanyLogo::MAX_BYTES);
        $ceo = $this->person('likha', 'CEO');
        $under = $this->picture('png', 540, 540, true);
        $this->assertGreaterThan(800000, strlen($under));
        $this->assertLessThan(1048576, strlen($under));
        $this->save($ceo, [], ['logo' => $this->upload($under)])->assertSessionHas('success', 'Saved.');
        $kept = $this->logoPath();
        $this->assertIsString($kept);

        $over = $this->picture('png', 700, 700, true);
        $this->assertGreaterThan(1048576, strlen($over));
        $this->save($ceo, [], ['logo' => $this->upload($over)])->assertSessionHasErrors(['logo' => 'The logo must be a PNG, JPG or WebP picture of at most 1 MB.']);
        $this->assertSame($kept, $this->logoPath());
        $this->assertMatchesRegularExpression('/PNG, JPG or WebP, up to 1 MB\./', $this->get(self::INCEPXION . '/company/settings')->getContent());
    }

    public function test_S1a2_remove_logo_deletes_the_file_and_shows_the_initials(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->save($owner, [], ['logo' => $this->upload($this->picture())]);
        $path = $this->logoPath();
        $this->assertTrue(Storage::disk('local')->exists($path));

        $this->save($owner, ['remove_logo' => '1'])->assertSessionHas('success', 'Saved.');
        $this->assertNull($this->logoPath());
        $this->assertFalse(Storage::disk('local')->exists($path));
        $card = $this->card($this->get(self::INCEPXION . '/company/settings')->getContent());
        $this->assertMatchesRegularExpression('/data-company-initials[^>]*>\s*LI\s*</', $card);
        $this->assertStringNotContainsString('data-company-logo', $card);
    }

    public function test_S1a2_another_type_or_a_file_over_1_mb_is_a_field_error_and_nothing_is_saved(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->save($owner, [], ['logo' => $this->upload($this->picture())]);
        $kept = $this->logoPath();
        $files = Storage::disk('local')->allFiles();
        $cases = [
            'gif' => $this->upload($this->picture('gif'), 'logo.gif'),
            'text named png' => $this->upload('not a picture', 'logo.png'),
            'over 1 MB' => $this->upload($this->picture('png') . str_repeat("\0", 1048576), 'big.png'),
        ];
        foreach ($cases as $case => $file) {
            $this->save($owner, ['name' => 'Renamed', 'profile' => 'Changed'], ['logo' => $file])
                ->assertRedirect('/company/settings')->assertSessionHasErrors(['logo' => 'The logo must be a PNG, JPG or WebP picture of at most 1 MB.']);
            $this->assertSame($kept, $this->logoPath(), $case);
            $this->assertSame('Likha', Company::name('likha'), $case);
            $this->assertNull(CompanyProfile::profile('likha'), $case);
            $this->assertSame($files, Storage::disk('local')->allFiles(), "{$case}: no file kept");
        }
    }

    // ---- who ----

    public function test_S1a2_any_other_role_gets_403_on_the_save_and_nothing_changes(): void
    {
        foreach (['Admin', 'Marketing - OIC', 'Data Encoder'] as $role) {
            $this->save($this->person('likha', $role, null, 'Active', $role . uniqid()), ['name' => 'Taken over', 'remove_logo' => '1'], ['logo' => $this->upload($this->picture())])
                ->assertForbidden();
            $this->signOut();
        }
        $this->assertSame('Likha', Company::name('likha'));
        $this->assertNull($this->logoPath());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    // ---- the bot's API ----

    public function test_S6_2_the_profile_post_takes_the_name_with_the_same_rules(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $r = $this->api('POST', 'company-settings/profile', ['name' => ' Likha  Store ', 'industry' => 'online_store', 'profile' => 'Shop.'], $ceo);
        $r->assertOk();
        $this->assertSame('Likha Store', json_decode($r->getContent(), true)['company']['name']);
        $this->assertSame('Likha Store', Company::name('likha'));

        $j = $this->assertError($this->api('POST', 'company-settings/profile', ['name' => 'Z', 'industry' => 'online_store'], $ceo), 422, 'invalid');
        $this->assertSame(['name' => ['Type the company name.']], $j['errors']);
        $this->assertSame('Likha Store', Company::name('likha'));
        // Without a name the name stays (the bot may send only the profile fields).
        $this->api('POST', 'company-settings/profile', ['industry' => 'restaurant'], $ceo)->assertOk();
        $this->assertSame('Likha Store', Company::name('likha'));
    }

    /** Amendment 462-3: the logo goes in the same signed JSON profile POST (logo_base64, remove_logo); no logo routes. */
    public function test_S6_3_the_profile_post_saves_the_name_and_the_logo_together(): void
    {
        $owner = $this->person('likha', 'Owner');
        $r = $this->api('POST', 'company-settings/profile', ['name' => 'Likha Shop', 'industry' => 'online_store', 'industry_other' => null, 'profile' => 'Shop.',
            'logo_base64' => base64_encode($this->picture('webp'))], $owner);
        $r->assertOk();
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['company', 'profile', 'options', 'can_change_type', 'people', 'platform'], array_keys($j));
        $this->assertSame('Likha Shop', $j['company']['name']);
        $this->assertStringContainsString('signature=', (string) $j['company']['logo_url']);
        $this->assertSame('Likha Shop', Company::name('likha'));
        $first = $this->logoPath();
        $this->assertIsString($first);

        // A new logo replaces the old file.
        $this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'profile' => 'Shop.', 'logo_base64' => base64_encode($this->picture('jpeg'))], $owner)->assertOk();
        $this->assertNotSame($first, $this->logoPath());
        $this->assertFalse(Storage::disk('local')->exists($first), 'the old file is deleted');
        $this->assertSame('Likha Shop', Company::name('likha'), 'no name sent: the name stays');
    }

    public function test_S6_3_remove_logo_drops_it(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'logo_base64' => base64_encode($this->picture())], $owner)->assertOk();
        $path = $this->logoPath();
        $r = $this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'remove_logo' => true], $owner);
        $r->assertOk();
        $this->assertNull(json_decode($r->getContent(), true)['company']['logo_url']);
        $this->assertNull($this->logoPath());
        $this->assertFalse(Storage::disk('local')->exists($path));
    }

    public function test_S6_3_a_bad_logo_is_422_and_nothing_is_saved(): void
    {
        $ceo = $this->person('likha', 'CEO');
        CompanyProfile::save('likha', ['industry' => 'restaurant', 'industry_other' => null, 'profile' => 'Before.']);
        // One byte over the logo limit (a PNG padded): within the route's body limit, so the logo check answers.
        $over = $this->picture() . str_repeat("\0", 1048577 - strlen($this->picture()));
        foreach ([base64_encode($this->picture('gif')), base64_encode('text'), 'not base64 !!', '', base64_encode($over)] as $b64) {
            $j = $this->assertError($this->api('POST', 'company-settings/profile', ['name' => 'Renamed', 'industry' => 'online_store', 'profile' => 'After.', 'logo_base64' => $b64], $ceo), 422, 'invalid');
            $this->assertSame(['logo' => ['The logo must be a PNG, JPG or WebP picture of at most 1 MB.']], $j['errors']);
        }
        // A good logo with a bad name: nothing either, and no file kept.
        $j = $this->assertError($this->api('POST', 'company-settings/profile', ['name' => 'Z', 'industry' => 'online_store', 'logo_base64' => base64_encode($this->picture())], $ceo), 422, 'invalid');
        $this->assertSame(['name'], array_keys($j['errors']));
        $this->assertSame('Likha', Company::name('likha'));
        $this->assertSame(['restaurant', 'Before.'], [CompanyProfile::industry('likha'), CompanyProfile::profile('likha')]);
        $this->assertNull($this->logoPath());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * The guard's body limit: the profile POST takes the logo limit as base64 plus 64 KB for the other fields
     * (ceil(1,048,576 x 4 / 3) + 65,536 = 1,463,638 bytes); every other identity route keeps 256 KB.
     */
    public function test_S6_3_the_guard_takes_a_logo_at_the_limit_on_the_profile_post_only(): void
    {
        $this->assertSame(1463638, \App\Http\Middleware\SiteIdentityGuard::companyProfileBody());
        $this->assertSame(262144, \App\Http\Middleware\SiteIdentityGuard::MAX_BODY);
        $owner = $this->person('likha', 'Owner');

        // A logo of exactly the limit (a PNG padded to 1,048,576 bytes) passes the guard and is saved.
        $png = $this->picture();
        $atLimit = $png . str_repeat("\0", 1048576 - strlen($png));
        $body = ['name' => 'Likha', 'industry' => 'online_store', 'profile' => str_repeat('p', 500), 'logo_base64' => base64_encode($atLimit)];
        $this->assertGreaterThan(1398000, strlen(json_encode($body)));
        $this->api('POST', 'company-settings/profile', $body, $owner)->assertOk();
        $this->assertIsString($this->logoPath());

        // Between 256 KB and the route's limit: past the guard, then the logo check (422, not 413).
        $this->assertError($this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'logo_base64' => str_repeat('A', 300000)], $owner), 422, 'invalid');
        // Over the route's limit: refused by the guard.
        $this->assertError($this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'logo_base64' => str_repeat('A', 1463638)], $owner), 413, 'too_large');
        // Another identity route still refuses a body over 256 KB.
        $this->assertError($this->api('POST', 'users/roles', ['pad' => str_repeat('A', 262144)], $owner), 413, 'too_large');
    }

    public function test_S6_3_there_are_no_separate_logo_routes(): void
    {
        $this->assertNull(\Illuminate\Support\Facades\Route::getRoutes()->getByName('site-identity.company-settings.logo'));
        $this->assertNull(\Illuminate\Support\Facades\Route::getRoutes()->getByName('site-identity.company-settings.logo.destroy'));
        $uris = array_map(fn ($r) => $r->uri(), iterator_to_array(\Illuminate\Support\Facades\Route::getRoutes()));
        $this->assertNotContains('api/gateway/site/identity/company-settings/logo', $uris);
    }

    public function test_S6_2_any_other_role_gets_403_on_name_and_logo(): void
    {
        $owner = $this->person('likha', 'Owner');
        $this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'logo_base64' => base64_encode($this->picture())], $owner)->assertOk();
        $kept = $this->logoPath();
        foreach (['Admin', 'Marketing', 'Data Encoder'] as $role) {
            $p = $this->person('likha', $role, null, 'Active', $role . uniqid());
            $this->assertError($this->api('POST', 'company-settings/profile', ['name' => 'Taken over'], $p), 403, 'forbidden');
            $this->assertError($this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'logo_base64' => base64_encode($this->picture())], $p), 403, 'forbidden');
            $this->assertError($this->api('POST', 'company-settings/profile', ['industry' => 'online_store', 'remove_logo' => true], $p), 403, 'forbidden');
        }
        $this->assertSame('Likha', Company::name('likha'));
        $this->assertSame($kept, $this->logoPath());
        $this->assertSame([$kept], Storage::disk('local')->allFiles());
    }
}