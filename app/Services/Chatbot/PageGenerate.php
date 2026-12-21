<?php

namespace App\Services\Chatbot;

use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\PageType;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 421 Generate: from the product (name, price options, quantity, item name in J&T, photos, selling points, who
 * buys, promo, language) the AI writes every text field of the page (messages, follow-ups, after order, comments, AI
 * prompts) in one question, and the pictures (main picture, each follow-up's and after-order's) are made on the server
 * from templates and the product photos (PageImages) and uploaded to the Image Host (folder = the page's Meta page ID).
 * Nothing is saved: the result is Was / New per field for the editor's draft (Use N selected, then Save).
 *
 * start() answers at once with a token; the work runs after the response (a web request, or the bot's signed call, never
 * waits on the AI), and status() is read until it is done. The result is kept 2 hours for the person who asked, in their
 * company. Regenerate is start() with only some fields.
 */
class PageGenerate
{
    public const TTL = 7200;
    public const LANGUAGES = ['Taglish', 'English', 'Filipino'];
    public const MAX_OPTIONS = 10;
    public const DEFAULT_STEPS = 8;
    /** Spec 450: page_settings.source of a value saved from a Generate result (the person is still created_by). */
    public const SOURCE = 'generate';
    /** The text fields the AI writes, by group, besides the follow-ups and after-order texts. */
    public const TEXTS = ['main_flow', 'main_flow_2', 'fill_up_form', 'loop_3_form', 'comment_reply_1', 'comment_reply_2', 'comment_reply_3', 'comment_pm', 'prompt_1', 'prompt_2', 'prompt_3'];
    private const ABOUT = [
        'main_flow' => 'the first reply to a new customer: greeting, the offer with every price option, and a question that asks how many they want',
        'main_flow_2' => 'the second message: asks for the order details (name, mobile number, complete address)',
        'fill_up_form' => 'the order form, one line per detail to fill in: Name, Mobile number, Complete address (house no., street, barangay, city, province), Landmark, Quantity; it is sent after the first messages and after every AI reply until the customer sends a mobile number',
        'comment_reply_1' => 'a public reply to someone who comments on a post or ad (short, tells them to check their inbox)',
        'comment_reply_2' => 'another public comment reply, worded differently',
        'comment_reply_3' => 'a third public comment reply, worded differently',
        'comment_pm' => 'the private message sent to someone who comments: the offer and how to order',
        // Spec 450: prompt_1..3 and loop_3_form of an Orders page are built for the main flow's roles (GenerateRoles).
    ];
    /** Spec 424: what each text is on an Appointments page (where it differs). */
    private const ABOUT_APPOINTMENTS = [
        'main_flow' => 'the first reply to a new customer: greeting, the services with their prices, and a question that asks which service they want',
        'main_flow_2' => 'the second message: asks for the booking details (name, mobile number, the service, the preferred date and time)',
        'fill_up_form' => 'the booking form, one line per detail to fill in: Name, Mobile number, Service, Preferred date and time, Notes',
        'loop_3_form' => 'the booking form sent again when a detail is missing: short, polite, the same lines',
        'comment_pm' => 'the private message sent to someone who comments: the services and how to book',
        'prompt_1' => 'instructions for the AI that answers customers of this business: who it is, every service with its minutes and price, the location and hours, how to take a booking; plain sentences',
        'prompt_2' => 'instructions for the AI on answering questions (the services, location, hours, what to bring, payment) truthfully from the facts only',
        'prompt_3' => 'instructions for the AI on objections (price, trust, schedule) and on never inventing facts or open times',
    ];
    /** Spec 424: the After booking texts (the after_order keys of an Appointments page). */
    private const AFTER_BOOKING = ['', 'confirms the booking and what happens next', 'a reminder the day before the appointment',
        'a reminder on the day of the appointment: the location and what to bring', 'after the visit: thanks and an invitation to leave a review'];

    public function __construct(private PageSettingsScreen $screen, private PageSettings $settings, private ImageHost $host, private PageImages $images)
    {
    }

    /** The form's errors (empty when it can run); spec 424: an Appointments page's form is the business. @return array<string, string> */
    public static function formErrors(array $form, string $type = BusinessType::ORDERS): array
    {
        $e = [];
        if ($type === BusinessType::APPOINTMENTS) {
            if (self::str($form, 'business_name', 120) === '') $e['business_name'] = 'Type the business name.';
            if (self::str($form, 'services', 3000) === '') $e['services'] = 'Add at least one service.';
            if (!in_array(self::str($form, 'language', 20) ?: 'Taglish', self::LANGUAGES, true)) $e['language'] = 'Pick a language.';

            return $e;
        }
        if (self::str($form, 'product_name', 120) === '') $e['product_name'] = 'Type the product name.';
        // Spec 456: the price mode and its amounts (GenerateOffer), and where the shipping fee first shows, as the company allows.
        $e += GenerateOffer::errors($form, Company::current());
        if (!in_array(self::str($form, 'language', 20) ?: 'Taglish', self::LANGUAGES, true)) $e['language'] = 'Pick a language.';
        foreach (self::photos($form) as $p) if (!preg_match('#^https?://#i', $p)) { $e['product_photos'] = 'Use photo links that start with https://.'; break; }
        // Spec 456: the photo picked for the Main Flow picture and each follow-up: none, or one of the product photos.
        $count = count(self::photos($form));
        foreach (is_array($form['images'] ?? null) ? $form['images'] : [] as $k => $v) {
            if (!is_string($k) || !preg_match('/^(picture|seq_\d{1,2})$/', $k)) { $e['images'] = 'Pick the photos of the Main Flow and the follow-ups only.'; break; }
            $v = is_scalar($v) ? trim((string) $v) : '';
            if ($v !== '' && (!ctype_digit($v) || (int) $v >= $count)) { $e['images'] = 'Pick a photo from the product photos, or none.'; break; }
        }

        return $e;
    }

    /**
     * Spec 456: the fields written from the house templates (GenerateTemplates) on an Orders page; the AI fills only the
     * slots of those that have any (GenerateSlots).
     */
    public const TEMPLATED = ['main_flow', 'main_flow_2', 'fill_up_form', 'loop_3_form', 'prompt_1', 'prompt_2', 'prompt_3'];
    /** Spec 456: the form of the last Generate, saved with the page (an editor-only field). */
    public const INPUTS_KEY = 'gen_inputs';

    public static function templated(string $key): bool
    {
        return in_array($key, self::TEMPLATED, true) || (bool) preg_match('/^seq_\d+$/', $key);
    }

    /** Spec 456: the pictures that are a product photo the person picked (none by default), never made by the AI. */
    public static function picked(string $key): bool
    {
        return $key === 'picture' || (bool) preg_match('/^seq_img_\d+$/', $key);
    }

    /** The cost before it runs: the question's size and an answer of about 260 tokens per text field. */
    public function estimate(string $page, array $form): array
    {
        [$provider, $model] = app(PageGenerateAi::class)->choice($page);
        $plan = $this->plan($page, null);
        // Amendment 421b-2: every call's question (the built-in call and the own-field calls).
        $in = 0;
        $out = 0;
        $vars = self::offerVars($form);
        foreach (self::calls($plan, $form) as $call) {
            [$system, $user] = $this->question($page, $form, $call, $vars);
            $in += (int) ceil((mb_strlen($system) + mb_strlen($user)) / 3.5);
            // Spec 456: the slots are short; the details call writes a description and a few fields.
            $out += match ($call['kind']) {
                'details' => 1500,
                'slots' => 150 * count($call['texts']),
                default => 260 * count($call['texts']) + 40 * count($call['images']),
            };
        }
        $texts = count($plan['texts']) + count($plan['own_texts']);
        $images = count($plan['images']) + count($plan['own_images']);
        [$micros] = ChatbotAiCost::of($model, $in, $out);

        return ['provider' => $provider, 'model' => $model, 'usd' => $micros === null ? null : round($micros / 1e6, 4),
            'php' => $micros === null ? null : round($micros / 1e6 * (float) config('services.chatbot.usd_php', 58), 2),
            'texts' => $texts, 'images' => $images, 'image_host' => $this->host->hasKey()];
    }

    /** Amendment 421-4: past this, a run still "running" has died (its time limit is 600 s): it is said as failed. */
    public const RUN_SECONDS = 620;

    /** Starts the work after the response; the token for status(). */
    public function start(string $page, array $form, ?array $only): string
    {
        $token = Str::random(32);
        $co = Company::current();
        $userId = (int) Auth::id();
        Cache::put(self::key($co, $token), ['state' => 'running', 'page' => $page, 'user' => $userId, 'at' => now()->toIso8601String()], self::TTL);
        // Once: a long-lived app (tests, a worker) runs its terminating callbacks again at every later request.
        $done = false;
        app()->terminating(function () use (&$done, $co, $token, $page, $form, $only, $userId) {
            if ($done) return;
            $done = true;
            // After the answer was sent (fastcgi_finish_request): the AI and the uploads may take a few minutes.
            @set_time_limit(600);
            // Amendment 421-4: a run that dies (out of memory, the time limit) is failed at once, not left running.
            $finished = false;
            register_shutdown_function(function () use (&$finished, $co, $token, $page, $userId) {
                if ($finished) {
                    return;
                }
                try {
                    Cache::put(self::key($co, $token), ['state' => 'failed', 'error' => 'Generate stopped on an error. Try again.', 'page' => $page, 'user' => $userId], self::TTL);
                } catch (Throwable) {
                    // the cache is gone too: status() says failed once the run's time is past
                }
            });
            Company::as($co, function () use ($co, $token, $page, $form, $only, $userId, &$finished) {
                try {
                    $result = $this->run($page, $form, $only);
                } catch (Throwable $e) {
                    report($e);
                    $result = ['state' => 'failed', 'error' => 'Generate stopped on an error. Try again.'];
                }
                Cache::put(self::key($co, $token), $result + ['page' => $page, 'user' => $userId], self::TTL);
                $finished = true;
            });
        });

        return $token;
    }

    /** The work of a token, for the person who started it only; null when unknown, expired or someone else's. */
    public function status(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{32}$/', $token)) return null;
        $r = Cache::get(self::key(Company::current(), $token));
        if (!is_array($r) || (int) ($r['user'] ?? 0) !== (int) Auth::id()) return null;
        unset($r['user']);
        // Amendment 421-4: the page's ID too, so a result opened by its link is put in that page only.
        $r['page_id'] = is_string($r['page'] ?? null) ? ($this->screen->pageId($r['page']) ?: null) : null;
        // Amendment 421-4: still running past the run's time limit: it died without an answer.
        if (($r['state'] ?? null) === 'running' && is_string($r['at'] ?? null) && \Illuminate\Support\Carbon::parse($r['at'])->addSeconds(self::RUN_SECONDS)->isPast()) {
            return ['state' => 'failed', 'error' => 'Generate stopped on an error. Try again.', 'page' => $r['page'] ?? null, 'page_id' => $r['page_id']];
        }

        return $r;
    }

    /**
     * Spec 450: whether $value is what the Generate result $token wrote for $key of $page: the result is the signed-in
     * person's, in their company (status()), done, for this page, and its field is this exact value (as the editor
     * compares values: CRLF as LF, trimmed). Save marks such a value as written by Generate.
     */
    public function wrote(string $token, string $page, string $key, string $value): bool
    {
        $r = $this->status($token);
        if (($r['state'] ?? null) !== 'done' || !is_string($r['page'] ?? null) || $this->settings->pageKey($r['page']) !== $this->settings->pageKey($page)) return false;
        $norm = fn (string $v) => trim(str_replace(["\r\n", "\r"], "\n", $v));
        foreach ((array) ($r['fields'] ?? []) as $f) {
            if (is_array($f) && ($f['key'] ?? null) === $key && empty($f['error']) && is_string($f['new'] ?? null) && $f['new'] !== '') return $norm($f['new']) === $norm($value);
        }

        return false;
    }

    /** @return array<string, mixed> state done with the fields and the cost, or failed with the error */
    public function run(string $page, array $form, ?array $only): array
    {
        $plan = $this->plan($page, $only);
        $was = $this->screen->values($page)['values'];
        $fields = [];
        $labels = array_column($this->screen->typedFields($plan['type']), 'label', 'key');
        // Spec 456 with amendment 456-4: a value Generate wrote is hand only when a person saved it after that key's last
        // Generate; a value Generate never wrote is the team's own (421b-2) when it differs from the new one ("keep":
        // Select all leaves it too).
        $info = $this->screen->handInfo($page);
        $row = function (string $key, string $kind, string $new, ?string $error = null) use (&$fields, $was, $labels, $info) {
            $old = (string) ($was[$key] ?? '');
            $norm = fn (string $s) => trim(str_replace("\r\n", "\n", $s));
            $keep = !isset($info['generated'][$key]) && $norm($old) !== '' && $norm($old) !== $norm($new);
            // Spec 450 (amendment 421b-2 for every field): a value written by hand comes unticked, so replacing it takes
            // the person's own tick before Use and Save; every other value comes ticked. The product fields too.
            $hand = $keep || (trim($old) !== '' && isset($info['hand'][$key]));
            $fields[] = ['key' => $key, 'label' => $labels[$key] ?? $key, 'group' => PageSettingsScreen::group($key), 'kind' => $kind,
                'was' => $old, 'new' => $new, 'error' => $error, 'ticked' => !$hand, 'hand' => $hand, 'keep' => $keep];
        };

        $orders = $plan['type'] !== BusinessType::APPOINTMENTS;
        // Spec 456: the offer of the form (its price mode, where the fee shows) gives every price of every text.
        $offer = $orders ? GenerateOffer::of($form, Company::current()) : null;
        $vars = $offer['vars'] ?? [];
        $want = fn (string $key) => isset($labels[$key]) && ($only === null || in_array($key, $only, true));

        // The product itself: the form's values, as typed.
        foreach ($this->inputs($form, $plan['type'], $offer) as $key => $value) {
            if ($want($key)) $row($key, 'text', $value);
        }

        $cost = ['provider' => null, 'model' => null, 'tokens_in' => null, 'tokens_out' => null, 'usd' => null, 'php' => null];
        $micros = null;
        $texts = [];
        $imageText = [];
        $failed = [];
        $slots = [];
        $filled = [];
        $notes = [];
        // Amendment 421b-2: call 1 writes the built-in fields; the company's own fields follow in calls of at most
        // OWN_PER_CALL, each with the same time and token caps. The cost is the sum of every call. Spec 456: on an Orders
        // page the product details first (when asked), then the AI's texts, then the slots of the house messages.
        foreach (self::calls($plan, $form) as $n => $call) {
            [$system, $user] = $this->question($page, $form, $call, $vars);
            // Spec 450: the prompts call writes a long guide, with its own max output; every other call the usual one.
            $ai = app(PageGenerateAi::class)->ask($page, $system, $user);
            [$m] = ChatbotAiCost::of($ai['model'], $ai['tokens_in'], $ai['tokens_out']);
            if ($m !== null) $micros = ($micros ?? 0) + $m;
            $cost = ['provider' => $ai['provider'], 'model' => $ai['model'],
                'tokens_in' => $ai['tokens_in'] === null ? $cost['tokens_in'] : (int) ($cost['tokens_in'] ?? 0) + (int) $ai['tokens_in'],
                'tokens_out' => $ai['tokens_out'] === null ? $cost['tokens_out'] : (int) ($cost['tokens_out'] ?? 0) + (int) $ai['tokens_out'],
                'usd' => $micros === null ? null : round($micros / 1e6, 4), 'php' => $micros === null ? null : round($micros / 1e6 * (float) config('services.chatbot.usd_php', 58), 2)];
            if (!$ai['ok']) {
                // The built-in call failing fails the run, as before; an own-field call marks only its own fields.
                if ($call['kind'] === 'main') return ['state' => 'failed', 'error' => $ai['error'] ?? 'The AI did not answer.', 'cost' => $cost, 'fields' => $fields];
                // Spec 456: without the details the texts still come, from what the form has.
                if ($call['kind'] === 'details') { $notes[] = 'The product details were not filled: ' . ($ai['error'] ?? 'the AI did not answer.'); continue; }
                foreach ([...$call['texts'], ...$call['images']] as $k) $failed[$k] = $ai['error'] ?? 'The AI did not answer.';
                continue;
            }
            if ($call['kind'] === 'details') {
                $filled = GenerateSlots::details($ai['answer'] ?? null, $call['detail_keys']);
                $vars = array_replace($vars, $filled);
                if ($offer) $offer['vars'] = array_replace($offer['vars'], $filled);
                continue;
            }
            if ($call['kind'] === 'slots') {
                $answer = is_array($ai['answer']['slots'] ?? null) ? $ai['answer']['slots'] : [];
                foreach ($call['texts'] as $k) $slots[$k] = GenerateSlots::clean($k, $answer[$k] ?? null);
                continue;
            }
            $texts += is_array($ai['answer']['texts'] ?? null) ? $ai['answer']['texts'] : [];
            $imageText += is_array($ai['answer']['images'] ?? null) ? $ai['answer']['images'] : [];
        }
        // Spec 456 (was 450's role frames): an Orders page's messages, forms, follow-ups and Loop prompts are the house
        // templates filled with the form's variables; the AI's words go only into the slots, and the Loop prompts are the
        // staff's own text with only their variables replaced.
        if ($offer) {
            $mv = GenerateOffer::messageVars($offer, $form);
            foreach ($plan['texts'] as $key) {
                if (isset($failed[$key]) || !self::templated($key)) continue;
                $texts[$key] = self::fill($key, $offer, $mv, $slots[$key] ?? []);
            }
        }
        foreach ([...$plan['texts'], ...$plan['own_texts']] as $key) {
            if (isset($failed[$key])) { $row($key, 'text', '', $failed[$key]); continue; }
            $v = trim(str_replace("\r\n", "\n", is_scalar($texts[$key] ?? null) ? (string) $texts[$key] : ''));
            // Amendment 456-7 (3): a fee held back past the Main Flow is in no text the AI wrote before that step (the
            // comment replies, the private message, the company's own fields; the after-order texts come after it).
            if ($offer && !self::templated($key) && !str_starts_with($key, 'after_order_') && GenerateOffer::leaksFee($v, $offer)) {
                $row($key, 'text', '', 'The AI stated the shipping fee before ' . GenerateOffer::SHOW[$offer['show']] . ': Regenerate it.');
                continue;
            }
            $row($key, 'text', mb_substr($v, 0, ChatbotFields::MAX_VALUE), $v === '' ? 'The AI wrote nothing for this field.' : null);
        }

        // The pictures: a template each, with the product photos in turn, uploaded to the Image Host.
        $photos = self::photos($form) ?: self::photos(['product_photos' => (string) ($was['product_photos'] ?? '')]);
        $folder = ImageHost::folder($this->screen->pageId($page) ?: $page);
        $missing = !$this->host->hasKey();
        $picks = is_array($form['images'] ?? null) ? $form['images'] : [];
        foreach ([...$plan['images'], ...$plan['own_images']] as $i => $key) {
            if (isset($failed[$key])) { $row($key, 'image', '', $failed[$key]); continue; }
            // Spec 456: the Main Flow picture and each follow-up's are the photo picked on the form, as it is; none: no row.
            if ($orders && self::picked($key)) {
                $pick = $picks[$key === 'picture' ? 'picture' : 'seq_' . substr($key, 8)] ?? '';
                $pick = is_scalar($pick) ? trim((string) $pick) : '';
                if ($pick !== '' && ctype_digit($pick) && isset($photos[(int) $pick])) $row($key, 'image', $photos[(int) $pick]);
                continue;
            }
            $t = is_array($imageText[$key] ?? null) ? $imageText[$key] : [];
            $name = $plan['type'] === BusinessType::APPOINTMENTS ? self::str($form, 'business_name', 120) : self::str($form, 'product_name', 120);
            $title = self::clip((string) ($t['title'] ?? ''), 60) ?: $name;
            $sub = self::clip((string) ($t['sub'] ?? ''), 90);
            // Amendment 456-7 (3): a picture's words never state a held-back fee (the product name instead).
            if ($offer && !str_starts_with($key, 'after_order_img_') && (GenerateOffer::leaksFee($title, $offer) || GenerateOffer::leaksFee($sub, $offer))) [$title, $sub] = [$name, ''];
            if ($missing) { $row($key, 'image', '', 'Not uploaded: ' . ImageHost::MISSING); continue; }
            if (!PageImages::available()) { $row($key, 'image', '', 'Not made: the server has no image library (GD).'); continue; }
            $badge = preg_match('/^seq_img_(\d+)$/', $key, $m) ? 'Step ' . $m[1] : (preg_match('/^after_order_img_(\d+)$/', $key, $m) ? 'Update ' . $m[1] : '');
            $photo = $photos ? $photos[$i % count($photos)] : null;
            $png = $this->images->make($photo, $title, $sub, $badge, $name);
            $up = $this->host->upload($png, Str::slug($key) . '.png', $folder);
            $row($key, 'image', $up['ok'] ? $up['url'] : '', $up['ok'] ? null : 'Not uploaded: ' . $up['error']);
        }

        // Spec 456: the form itself (with the details the AI filled), saved with the page so the next Generate starts from it.
        if ($offer && $want(self::INPUTS_KEY)) {
            $row(self::INPUTS_KEY, 'text', json_encode(self::savedForm($form, $filled), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return ['state' => 'done', 'fields' => $fields, 'cost' => $cost, 'photos_read' => $photos ? count(array_filter($photos, [PageImages::class, 'readable'])) : 0]
            + ($offer ? ['details' => $filled, 'notes' => $notes, 'shipping_show' => $offer['show']] : []);
    }

    /** Spec 456: a templated field of an Orders page, filled (public: the 456 samples render with it). */
    public static function fill(string $key, array $offer, array $mv, array $slots): string
    {
        if (preg_match('/^prompt_(\d)$/', $key, $m)) {
            return GenerateOffer::prompt($offer, (int) $m[1]);
        }
        $v = $mv;
        foreach ($slots as $slot => $x) $v['slot.' . $slot] = $x;
        if (preg_match('/^seq_(\d+)$/', $key, $m)) $v['default_cta'] = GenerateTemplates::defaultCta((int) $m[1]);
        $tpl = GenerateTemplates::get($key);
        // Past the twenty house follow-ups (a page with more steps), the house ones in turn.
        if ($tpl === '' && isset($m[1])) $tpl = GenerateTemplates::get('seq_' . ((((int) $m[1]) - 1) % 20 + 1));

        return GenerateTemplate::render($tpl, $v, GenerateTemplates::partials());
    }

    /** Spec 456: the variables of a form for the questions (before it is valid: its own inputs only). @return array<string, string> */
    private static function offerVars(array $form): array
    {
        return GenerateOffer::errors($form, Company::current()) ? GenerateOffer::inputs($form, Company::current()) : GenerateOffer::of($form, Company::current())['vars'];
    }

    /** Spec 456: the form as it is saved in gen_inputs: known keys only, cut to size. @return array<string, mixed> */
    public static function savedForm(array $form, array $filled = []): array
    {
        $out = [];
        foreach (['product_name' => 120, 'item_name' => 120, 'selling_points' => 2000, 'who_buys' => 1000, 'language' => 20, 'price_mode' => 20, 'regular_price' => 40, 'shipping_show' => 20] as $k => $max) {
            $out[$k] = self::str($form, $k, $max);
        }
        $out['product_photos'] = self::photos($form);
        $sub = ['current' => ['per_piece', 'min_qty', 'shipping_fee', 'offer'], 'flexible' => ['item_price', 'shipping_fee', 'quantity', 'offer'],
            'pure' => ['promo_price', 'quantity', 'offer', 'bundle', 'per_piece', 'qty_rule', 'selling_line']];
        foreach ($sub as $mode => $keys) {
            $o = is_array($form[$mode] ?? null) ? $form[$mode] : [];
            foreach ($keys as $k) $out[$mode][$k] = self::str($o, $k, 500);
        }
        $given = is_array($form['vars'] ?? null) ? $form['vars'] : [];
        $out['vars'] = [];
        foreach ([...array_keys(GenerateOffer::DETAILS), ...array_keys(GenerateOffer::BUSINESS)] as $k) {
            $v = $filled[$k] ?? self::str($given, $k, GenerateOffer::MAX_VAR);
            if ($v !== '') $out['vars'][$k] = $v;
        }
        $out['ai_details'] = !empty($form['ai_details']);
        $out['images'] = [];
        foreach (is_array($form['images'] ?? null) ? $form['images'] : [] as $k => $v) {
            if (is_string($k) && preg_match('/^(picture|seq_\d{1,2})$/', $k)) $out['images'][$k] = is_scalar($v) ? trim((string) $v) : '';
        }

        return $out;
    }

    /**
     * The fields this Generate writes: every AI text field and picture of the page (the follow-ups: as many steps as the
     * page uses, else DEFAULT_STEPS), or only those asked (Regenerate).
     * @return array{texts: array<int, string>, images: array<int, string>, steps: int}
     */
    public function plan(string $page, ?array $only): array
    {
        $keys = array_column($this->screen->fields(), 'key');
        $values = $this->screen->values($page)['values'];
        // Spec 424: the page's type decides its own fields (used for that type or both) and the words of every text.
        $type = PageType::of($page);
        $steps = 0;
        for ($i = 1; $i <= 20; $i++) if (trim(($values['seq_' . $i] ?? '') . ($values['seq_img_' . $i] ?? '')) !== '') $steps = $i;
        $steps = $steps ?: self::DEFAULT_STEPS;
        $texts = self::TEXTS;
        $images = ['picture'];
        for ($i = 1; $i <= $steps; $i++) { $texts[] = 'seq_' . $i; $images[] = 'seq_img_' . $i; }
        for ($i = 1; $i <= 4; $i++) { $texts[] = 'after_order_' . $i; $images[] = 'after_order_img_' . $i; }
        // Spec 421b (amendment 1 C): the company's own fields too; amendment 421b-2: in calls of their own (calls()).
        $own = $this->ownFields($values, $type);
        $in = fn (array $list) => array_values(array_filter($list, fn ($k) => in_array($k, $keys, true) && ($only === null || in_array($k, $only, true))));

        return ['texts' => $in($texts), 'images' => $in($images), 'own_texts' => $in($own['texts']), 'own_images' => $in($own['images']),
            'steps' => $steps, 'own' => $own['labels'], 'type' => $type];
    }

    /** Amendment 421b-2: the most own fields in one AI call. */
    public const OWN_PER_CALL = 15;

    /**
     * Amendment 421b-2: the AI calls of a plan: the built-in fields first (when any), then the company's own fields,
     * OWN_PER_CALL at most each. Each is a plan of its own for question().
     * @return array<int, array{texts: array<int, string>, images: array<int, string>, steps: int, own: array<string, string>, own_call: bool}>
     */
    private static function calls(array $plan, array $form = []): array
    {
        $calls = [];
        $type = $plan['type'] ?? BusinessType::ORDERS;
        // Spec 456 (was 450's prompts call): on an Orders page the house templates are not the main call's. The AI fills
        // the slots of the messages and follow-ups in a call of its own; the forms and the Loop prompts take no AI. The
        // picked pictures take none either. Asked on the form: the empty product details first.
        $orders = $type !== BusinessType::APPOINTMENTS;
        $mainTexts = $orders ? array_values(array_filter($plan['texts'], fn ($k) => !self::templated($k))) : $plan['texts'];
        $mainImages = $orders ? array_values(array_filter($plan['images'], fn ($k) => !self::picked($k))) : $plan['images'];
        $slotted = $orders ? array_values(array_filter($plan['texts'], fn ($k) => GenerateSlots::specs($k) !== [])) : [];
        $base = ['images' => [], 'steps' => $plan['steps'], 'own' => [], 'own_call' => false, 'type' => $type];
        if ($orders && !empty($form['ai_details']) && ($slotted || array_intersect($plan['texts'], GenerateRoles::PROMPTS))) {
            $given = GenerateOffer::inputs($form, Company::current());
            $empty = array_values(array_filter(array_keys(GenerateOffer::DETAILS), fn ($k) => trim((string) (is_array($form['vars'] ?? null) ? ($form['vars'][$k] ?? '') : '')) === ''));
            if ($empty && $given['Item_Name'] !== '') $calls[] = ['kind' => 'details', 'texts' => [], 'detail_keys' => $empty] + $base;
        }
        if ($mainTexts || $mainImages) $calls[] = ['kind' => 'main', 'texts' => $mainTexts, 'images' => $mainImages, 'steps' => $plan['steps'], 'own' => $plan['own'], 'own_call' => false, 'type' => $type];
        if ($slotted) $calls[] = ['kind' => 'slots', 'texts' => $slotted] + $base;
        $own = [...array_map(fn ($k) => [$k, 'texts'], $plan['own_texts']), ...array_map(fn ($k) => [$k, 'images'], $plan['own_images'])];
        foreach (array_chunk($own, self::OWN_PER_CALL) as $chunk) {
            $call = ['kind' => 'own', 'texts' => [], 'images' => [], 'steps' => $plan['steps'], 'own' => $plan['own'], 'own_call' => true, 'type' => $type];
            foreach ($chunk as [$k, $kind]) $call[$kind][] = $k;
            $calls[] = $call;
        }

        return $calls;
    }

    /**
     * Spec 421b: the company's own fields Generate writes: every editable column that is not a built-in one (defaults,
     * SHOP DETAILS), not a Generate input and not a key the system writes. A field is a picture when its kind is image,
     * its name says so (img, image, photo, picture, pic) or its value is a picture link.
     * @return array{texts: array<int, string>, images: array<int, string>, labels: array<string, string>}
     */
    private function ownFields(array $values, string $type = BusinessType::ORDERS): array
    {
        $builtIn = ChatbotFields::defaults();
        $out = ['texts' => [], 'images' => [], 'labels' => []];
        foreach ($this->screen->fields() as $f) {
            $k = (string) $f['key'];
            // Spec 424: only the fields used for the page's type, or both.
            if (!in_array($f['used_for'] ?? 'both', ['both', $type], true)) continue;
            if (isset($builtIn[$k]) || $k === ShopDetails::KEY || in_array($k, ChatbotFields::INPUT_KEYS, true) || in_array($k, ChatbotFields::RESERVED, true)
                || !ChatbotFields::isCopyable($k) || PageSettings::isSystemKey(ChatbotFields::PROVIDER . '.' . $k) || !($f['editable'] ?? false)) continue;
            $label = (string) ($f['label'] ?? $k);
            $words = preg_split('/[^a-z0-9]+/', strtolower($k . ' ' . $label)) ?: [];
            $image = ChatbotFields::kind($k) === 'image' || array_intersect($words, ['img', 'imgs', 'image', 'images', 'photo', 'photos', 'picture', 'pictures', 'pic', 'pics'])
                || self::pictureLink(trim((string) ($values[$k] ?? '')));
            $out[$image ? 'images' : 'texts'][] = $k;
            $out['labels'][$k] = $label;
        }

        return $out;
    }

    private static function pictureLink(string $v): bool
    {
        return $v !== '' && filter_var($v, FILTER_VALIDATE_URL) && (bool) preg_match('/\.(png|jpe?g|gif|webp)$/i', (string) parse_url($v, PHP_URL_PATH));
    }

    /** @return array{0: string, 1: string} the system and user parts of the question */
    private function question(string $page, array $form, array $plan, array $vars = []): array
    {
        $lang = self::str($form, 'language', 20) ?: 'Taglish';
        if (($plan['type'] ?? BusinessType::ORDERS) === BusinessType::APPOINTMENTS) return $this->bookingQuestion($form, $plan, $lang);
        $vars = $vars ?: self::offerVars($form);
        // Spec 456: the product details (the tool's autofill) and the slots of the house messages.
        if (($plan['kind'] ?? 'main') === 'details') return GenerateSlots::detailsQuestion($form, $vars, $plan['detail_keys']);
        if (($plan['kind'] ?? 'main') === 'slots') {
            $t = fn (string $v, int $max = 3000) => GenerateSlots::text($v, $max) ?: '-';
            $mode = self::str($form, 'price_mode', 20);

            return GenerateSlots::question($plan['texts'], [
                'item' => $t($vars['Item_Name'] ?? '', 120), 'selling_mode' => GenerateOffer::MODES[$mode] ?? '-', 'qty' => $t($vars['Quantity'] ?? '', 20),
                'promo' => $t($vars['CF_BUNDLE'] ?? '', 120), 'PRODUCT_DESCRIPTION' => $t($vars['PRODUCT_DESCRIPTION'] ?? ''), 'benefits' => $t($vars['PRODUCT_BENEFITS'] ?? ''),
                'PRODUCT_USES' => $t($vars['PRODUCT_USES'] ?? ''), 'features' => $t($vars['PRODUCT_FEATURE'] ?? ''), 'who_buys' => $t(self::str($form, 'who_buys', 1000)),
                'language' => $lang,
            ], $lang);
        }
        $offer = GenerateOffer::errors($form, Company::current()) ? null : GenerateOffer::of($form, Company::current());
        $about = [];
        foreach ($plan['texts'] as $k) {
            if (isset($plan['own'][$k])) { $about[$k] = 'the page\'s own field "' . $plan['own'][$k] . '": write what its name asks for, from the product facts; one short text'; continue; }
            $about[$k] = self::ABOUT[$k] ?? (preg_match('/^seq_(\d+)$/', $k, $m)
                ? 'follow-up ' . $m[1] . ' of ' . $plan['steps'] . ', sent when the customer stopped replying (earlier ones gentle, later ones with urgency: promo, limited stocks); one short message'
                : (preg_match('/^after_order_(\d+)$/', $k, $m) ? ['', 'thanks for the order and what happens next', 'the order is being prepared and packed', 'the order was shipped; how to track it', 'asks if the order arrived and invites a review'][(int) $m[1]] ?? 'a message after the order' : $k));
        }
        $imgs = [];
        foreach ($plan['images'] as $k) {
            if (isset($plan['own'][$k])) { $imgs[$k] = 'the picture of the page\'s own field "' . $plan['own'][$k] . '"'; continue; }
            $imgs[$k] = $k === 'picture' ? 'the main product picture' : (str_starts_with($k, 'seq_img_') ? 'the picture sent with follow-up ' . substr($k, 8) : 'the picture sent with after-order message ' . substr($k, 16));
        }
        $system = "You write the Messenger bot texts of an online shop in the Philippines that sells by cash on delivery.\n"
            . "Language: {$lang}" . ($lang === 'Taglish' ? ' (casual Filipino mixed with English, polite with po/opo)' : '') . ".\n"
            . "Write only from the product facts given; never invent claims, prices, stocks or deadlines that are not in them. Use {name} where the customer's first name fits. Keep each message under 900 characters; no markdown, no hashtags.\n"
            . "Answer with one JSON object: {\"texts\": {<field key>: <text>}, \"images\": {<field key>: {\"title\": <2 to 6 words for the picture>, \"sub\": <one short line or empty>}}} with exactly the keys asked.";
        // Spec 456: the price as the offer has it (what the customer pays in all, by cash on delivery). Amendment 456-7
        // (3): when the fee is held back past the Main Flow, the price without it, and the AI is told not to state it.
        $b = $offer['basics'] ?? null;
        $hidden = $b && $b['paid'] && $b['shipping_fee'] !== '' && $offer['show'] !== 'main_flow';
        $price = !$b ? '-' : ($hidden
            ? $b['promo_subtotal'] . ' for ' . $b['qty_label'] . ' (COD; the shipping fee is added later: never state a shipping fee amount or a total with it)'
            : $b['final_pay'] . ' for ' . $b['qty_label'] . ' (COD' . ($b['free'] ? ', free shipping' : ', shipping included') . ')');
        $user = "Product: " . self::str($form, 'product_name', 120) . "\n"
            . "Price: " . $price . "\n"
            . "Quantity per order: " . ($b ? $b['qty'] : '-') . "\n"
            . "Selling points: " . (self::str($form, 'selling_points', 2000) ?: '-') . "\n"
            . "Who buys: " . (self::str($form, 'who_buys', 1000) ?: '-') . "\n"
            . "Promo: " . (($b['promo'] ?? '') ?: 'none') . "\n\n"
            . "Texts to write:\n" . implode("\n", array_map(fn ($k, $a) => "- {$k}: {$a}", array_keys($about), $about)) . "\n\n"
            . "Pictures to word:\n" . implode("\n", array_map(fn ($k, $a) => "- {$k}: {$a}", array_keys($imgs), $imgs));

        return [$system, $user];
    }

    /**
     * Spec 424: the question of an Appointments page: the business, its services, location and hours; the texts take
     * bookings instead of orders, and the after_order texts are the After booking ones.
     * @return array{0: string, 1: string}
     */
    private function bookingQuestion(array $form, array $plan, string $lang): array
    {
        $about = [];
        foreach ($plan['texts'] as $k) {
            if (isset($plan['own'][$k])) { $about[$k] = 'the page\'s own field "' . $plan['own'][$k] . '": write what its name asks for, from the business facts; one short text'; continue; }
            $about[$k] = self::ABOUT_APPOINTMENTS[$k] ?? self::ABOUT[$k] ?? (preg_match('/^seq_(\d+)$/', $k, $m)
                ? 'follow-up ' . $m[1] . ' of ' . $plan['steps'] . ', sent when the customer stopped replying (earlier ones gentle, later ones invite them to pick a date and time); one short message'
                : (preg_match('/^after_order_(\d+)$/', $k, $m) ? self::AFTER_BOOKING[(int) $m[1]] ?? 'a message after the booking' : $k));
        }
        $imgs = [];
        foreach ($plan['images'] as $k) {
            if (isset($plan['own'][$k])) { $imgs[$k] = 'the picture of the page\'s own field "' . $plan['own'][$k] . '"'; continue; }
            $imgs[$k] = $k === 'picture' ? 'the main picture of the business' : (str_starts_with($k, 'seq_img_') ? 'the picture sent with follow-up ' . substr($k, 8) : 'the picture sent with after-booking message ' . substr($k, 16));
        }
        $system = "You write the Messenger bot texts of a business in the Philippines that takes appointments (bookings) for its services.\n"
            . "Language: {$lang}" . ($lang === 'Taglish' ? ' (casual Filipino mixed with English, polite with po/opo)' : '') . ".\n"
            . "Write only from the business facts given; never invent claims, prices, open times, slots or deadlines that are not in them. Use {name} where the customer's first name fits. Keep each message under 900 characters; no markdown, no hashtags.\n"
            . "Answer with one JSON object: {\"texts\": {<field key>: <text>}, \"images\": {<field key>: {\"title\": <2 to 6 words for the picture>, \"sub\": <one short line or empty>}}} with exactly the keys asked.";
        $user = "Business: " . self::str($form, 'business_name', 120) . "\n"
            . "Services (name - minutes - price):\n" . (self::str($form, 'services', 3000) ?: '-') . "\n"
            . "Location: " . (self::str($form, 'location', 300) ?: '-') . "\n"
            . "Hours: " . (self::str($form, 'hours', 300) ?: '-') . "\n"
            . "Selling points: " . (self::str($form, 'selling_points', 2000) ?: '-') . "\n\n"
            . "Texts to write:\n" . implode("\n", array_map(fn ($k, $a) => "- {$k}: {$a}", array_keys($about), $about)) . "\n\n"
            . "Pictures to word:\n" . implode("\n", array_map(fn ($k, $a) => "- {$k}: {$a}", array_keys($imgs), $imgs));

        return [$system, $user];
    }

    /** The product fields straight from the form (stored as the page's values); spec 424: the business of an Appointments page. @return array<string, string> */
    private function inputs(array $form, string $type = BusinessType::ORDERS, ?array $offer = null): array
    {
        if ($type === BusinessType::APPOINTMENTS) {
            return array_filter([
                'gen_business_name' => self::str($form, 'business_name', 120),
                'gen_business_services' => self::str($form, 'services', 3000),
                'gen_business_location' => self::str($form, 'location', 300),
                'gen_business_hours' => self::str($form, 'hours', 300),
                'product_photos' => implode("\n", self::photos($form)),
                'selling_points' => self::str($form, 'selling_points', 2000),
            ], fn ($v) => $v !== '');
        }
        $offer ??= GenerateOffer::of($form, Company::current());

        return array_filter([
            'product_name' => self::str($form, 'product_name', 120),
            // Spec 450's shape, amount first, read by ShopDetails::price (SHOP DETAILS, the order's COD). Spec 456: one
            // amount, what the customer pays in all ("₱198 - 2 PCS PROMO"), the same as the Loop 3 total.
            'price' => $offer['price'],
            'quantity' => $offer['quantity'],
            'item_name_in_jnt_dashboard' => self::str($form, 'item_name', 120),
            'product_photos' => implode("\n", self::photos($form)),
            'selling_points' => self::str($form, 'selling_points', 2000),
            'who_buys' => self::str($form, 'who_buys', 1000),
            'promo' => $offer['vars']['CF_BUNDLE'],
        ], fn ($v) => $v !== '');
    }

    /** @return array<int, array{0: string, 1: string}> [label, price] of each filled option */
    public static function prices(array $form): array
    {
        $out = [];
        foreach (array_slice(is_array($form['prices'] ?? null) ? $form['prices'] : [], 0, self::MAX_OPTIONS) as $o) {
            $label = is_array($o) ? self::clip((string) ($o['label'] ?? ''), 60) : '';
            $price = is_array($o) ? trim((string) preg_replace('/[^0-9.,]/', '', (string) ($o['price'] ?? '')), '.,') : '';
            // Spec 450: an amount starts with a digit (ShopDetails::price reads nothing else); the label has no " / ".
            $label = trim(str_replace('/', '-', $label));
            if ($label !== '' && preg_match('/^\d/', $price)) $out[] = [$label, $price];
        }

        return $out;
    }

    /** @return array<int, string> */
    private static function photos(array $form): array
    {
        $raw = $form['product_photos'] ?? '';
        $list = is_array($raw) ? $raw : explode("\n", is_string($raw) ? $raw : '');

        return array_slice(array_values(array_filter(array_map(fn ($p) => is_string($p) ? trim($p) : '', $list), fn ($p) => $p !== '')), 0, PageSettingsScreen::MAX_PHOTOS);
    }

    private static function str(array $form, string $key, int $max): string
    {
        $v = $form[$key] ?? '';

        return is_scalar($v) ? self::clip(str_replace("\r\n", "\n", (string) $v), $max) : '';
    }

    private static function clip(string $v, int $max): string
    {
        return mb_substr(trim($v), 0, $max);
    }

    private static function key(string $co, string $token): string
    {
        return 'page-generate:' . $co . ':' . $token;
    }
}
