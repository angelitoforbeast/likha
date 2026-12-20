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
        if (!self::prices($form)) $e['prices'] = 'Add at least one price option with its price.';
        if (!in_array(self::str($form, 'language', 20) ?: 'Taglish', self::LANGUAGES, true)) $e['language'] = 'Pick a language.';
        foreach (self::photos($form) as $p) if (!preg_match('#^https?://#i', $p)) { $e['product_photos'] = 'Use photo links that start with https://.'; break; }

        return $e;
    }

    /** The cost before it runs: the question's size and an answer of about 260 tokens per text field. */
    public function estimate(string $page, array $form): array
    {
        [$provider, $model] = app(PageGenerateAi::class)->choice($page);
        $plan = $this->plan($page, null);
        // Amendment 421b-2: every call's question (the built-in call and the own-field calls).
        $in = 0;
        $out = 0;
        foreach (self::calls($plan) as $call) {
            [$system, $user] = $this->question($page, $form, $call);
            $in += (int) ceil((mb_strlen($system) + mb_strlen($user)) / 3.5);
            // Spec 450: the prompts call writes one long product guide.
            $out += $call['kind'] === 'prompts' ? GenerateRoles::PROMPT_TOKENS_TYPICAL : 260 * count($call['texts']) + 40 * count($call['images']);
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
        // Spec 450: the values Generate wrote before (page_settings.source); every other value there is the person's own.
        $generated = $this->screen->generatedKeys($page);
        $row = function (string $key, string $kind, string $new, ?string $error = null) use (&$fields, $was, $labels, $generated) {
            $old = (string) ($was[$key] ?? '');
            // Spec 450 (amendment 421b-2 for every field): a value written by hand comes unticked, so replacing it takes
            // the person's own tick before Use and Save; an empty value or one Generate wrote comes ticked. The product
            // fields too: the form starts from the saved values (and bulk Generate fills it unseen).
            $hand = trim($old) !== '' && !isset($generated[$key]);
            $fields[] = ['key' => $key, 'label' => $labels[$key] ?? $key, 'group' => PageSettingsScreen::group($key), 'kind' => $kind,
                'was' => $old, 'new' => $new, 'error' => $error, 'ticked' => !$hand, 'hand' => $hand];
        };

        // The product itself: the form's values, as typed.
        foreach ($this->inputs($form, $plan['type']) as $key => $value) {
            if (isset($labels[$key]) && ($only === null || in_array($key, $only, true))) $row($key, 'text', $value);
        }

        $cost = ['provider' => null, 'model' => null, 'tokens_in' => null, 'tokens_out' => null, 'usd' => null, 'php' => null];
        $micros = null;
        $texts = [];
        $imageText = [];
        $failed = [];
        // Amendment 421b-2: call 1 writes the built-in fields; the company's own fields follow in calls of at most
        // OWN_PER_CALL, each with the same time and token caps. The cost is the sum of every call.
        $knowledge = null;
        foreach (self::calls($plan) as $n => $call) {
            [$system, $user] = $this->question($page, $form, $call);
            // Spec 450: the prompts call writes a long guide, with its own max output; every other call the usual one.
            $ai = app(PageGenerateAi::class)->limit($call['kind'] === 'prompts' ? GenerateRoles::PROMPT_TOKENS : null)->ask($page, $system, $user);
            [$m] = ChatbotAiCost::of($ai['model'], $ai['tokens_in'], $ai['tokens_out']);
            if ($m !== null) $micros = ($micros ?? 0) + $m;
            $cost = ['provider' => $ai['provider'], 'model' => $ai['model'],
                'tokens_in' => $ai['tokens_in'] === null ? $cost['tokens_in'] : (int) ($cost['tokens_in'] ?? 0) + (int) $ai['tokens_in'],
                'tokens_out' => $ai['tokens_out'] === null ? $cost['tokens_out'] : (int) ($cost['tokens_out'] ?? 0) + (int) $ai['tokens_out'],
                'usd' => $micros === null ? null : round($micros / 1e6, 4), 'php' => $micros === null ? null : round($micros / 1e6 * (float) config('services.chatbot.usd_php', 58), 2)];
            if (!$ai['ok']) {
                // The built-in call failing fails the run, as before; an own-field call marks only its own fields.
                if ($n === 0 && $call['kind'] === 'main') return ['state' => 'failed', 'error' => $ai['error'] ?? 'The AI did not answer.', 'cost' => $cost, 'fields' => $fields];
                foreach ([...$call['texts'], ...$call['images']] as $k) $failed[$k] = $ai['error'] ?? 'The AI did not answer.';
                continue;
            }
            if ($call['kind'] === 'prompts') {
                $knowledge = is_scalar($ai['answer']['knowledge'] ?? null) ? trim((string) $ai['answer']['knowledge']) : '';
                // An answer without a guide is said, not built into prompts that only look complete.
                if ($knowledge === '') foreach ($call['texts'] as $k) $failed[$k] = 'The AI wrote no product guide for the prompts. Regenerate them.';
                continue;
            }
            $texts += is_array($ai['answer']['texts'] ?? null) ? $ai['answer']['texts'] : [];
            $imageText += is_array($ai['answer']['images'] ?? null) ? $ai['answer']['images'] : [];
        }
        // Spec 450: an Orders page's prompts and Loop 3 Form are built for the main flow's roles (never the AI's words for
        // the role); a prompt carries the product guide the prompts call wrote.
        if ($plan['type'] !== BusinessType::APPOINTMENTS) {
            $product = self::str($form, 'product_name', 120);
            $lang = self::str($form, 'language', 20) ?: 'Taglish';
            $facts = GenerateRoles::facts($form, self::prices($form));
            foreach (array_intersect($plan['texts'], GenerateRoles::BUILT) as $key) {
                if (isset($failed[$key])) continue;
                $texts[$key] = $key === 'loop_3_form' ? GenerateRoles::loop3Form($product) : GenerateRoles::prompt($key, $product, $lang, $facts, (string) $knowledge);
            }
        }
        foreach ([...$plan['texts'], ...$plan['own_texts']] as $key) {
            if (isset($failed[$key])) { $row($key, 'text', '', $failed[$key]); continue; }
            $v = trim(str_replace("\r\n", "\n", is_scalar($texts[$key] ?? null) ? (string) $texts[$key] : ''));
            $row($key, 'text', mb_substr($v, 0, ChatbotFields::MAX_VALUE), $v === '' ? 'The AI wrote nothing for this field.' : null);
        }

        // The pictures: a template each, with the product photos in turn, uploaded to the Image Host.
        $photos = self::photos($form) ?: self::photos(['product_photos' => (string) ($was['product_photos'] ?? '')]);
        $folder = ImageHost::folder($this->screen->pageId($page) ?: $page);
        $missing = !$this->host->hasKey();
        foreach ([...$plan['images'], ...$plan['own_images']] as $i => $key) {
            if (isset($failed[$key])) { $row($key, 'image', '', $failed[$key]); continue; }
            $t = is_array($imageText[$key] ?? null) ? $imageText[$key] : [];
            $name = $plan['type'] === BusinessType::APPOINTMENTS ? self::str($form, 'business_name', 120) : self::str($form, 'product_name', 120);
            $title = self::clip((string) ($t['title'] ?? ''), 60) ?: $name;
            $sub = self::clip((string) ($t['sub'] ?? ''), 90);
            if ($missing) { $row($key, 'image', '', 'Not uploaded: ' . ImageHost::MISSING); continue; }
            if (!PageImages::available()) { $row($key, 'image', '', 'Not made: the server has no image library (GD).'); continue; }
            $badge = preg_match('/^seq_img_(\d+)$/', $key, $m) ? 'Step ' . $m[1] : (preg_match('/^after_order_img_(\d+)$/', $key, $m) ? 'Update ' . $m[1] : '');
            $photo = $photos ? $photos[$i % count($photos)] : null;
            $png = $this->images->make($photo, $title, $sub, $badge, $name);
            $up = $this->host->upload($png, Str::slug($key) . '.png', $folder);
            $row($key, 'image', $up['ok'] ? $up['url'] : '', $up['ok'] ? null : 'Not uploaded: ' . $up['error']);
        }

        return ['state' => 'done', 'fields' => $fields, 'cost' => $cost, 'photos_read' => $photos ? count(array_filter($photos, [PageImages::class, 'readable'])) : 0];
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
    private static function calls(array $plan): array
    {
        $calls = [];
        $type = $plan['type'] ?? BusinessType::ORDERS;
        // Spec 450: on an Orders page the prompts and the Loop 3 Form are not the main call's: the prompts get a call of
        // their own (the product guide, after the others), the Loop 3 Form none.
        $orders = $type !== BusinessType::APPOINTMENTS;
        $mainTexts = $orders ? array_values(array_diff($plan['texts'], GenerateRoles::BUILT)) : $plan['texts'];
        if ($mainTexts || $plan['images']) $calls[] = ['kind' => 'main', 'texts' => $mainTexts, 'images' => $plan['images'], 'steps' => $plan['steps'], 'own' => $plan['own'], 'own_call' => false, 'type' => $type];
        $own = [...array_map(fn ($k) => [$k, 'texts'], $plan['own_texts']), ...array_map(fn ($k) => [$k, 'images'], $plan['own_images'])];
        foreach (array_chunk($own, self::OWN_PER_CALL) as $chunk) {
            $call = ['kind' => 'own', 'texts' => [], 'images' => [], 'steps' => $plan['steps'], 'own' => $plan['own'], 'own_call' => true, 'type' => $type];
            foreach ($chunk as [$k, $kind]) $call[$kind][] = $k;
            $calls[] = $call;
        }
        $prompts = $orders ? array_values(array_intersect($plan['texts'], GenerateRoles::PROMPTS)) : [];
        if ($prompts) $calls[] = ['kind' => 'prompts', 'texts' => $prompts, 'images' => [], 'steps' => $plan['steps'], 'own' => [], 'own_call' => false, 'type' => $type];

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
    private function question(string $page, array $form, array $plan): array
    {
        $lang = self::str($form, 'language', 20) ?: 'Taglish';
        if (($plan['type'] ?? BusinessType::ORDERS) === BusinessType::APPOINTMENTS) return $this->bookingQuestion($form, $plan, $lang);
        // Spec 450: the prompts call asks only for the product guide, from the page's facts.
        if (($plan['kind'] ?? 'main') === 'prompts') return GenerateRoles::question(GenerateRoles::facts($form, self::prices($form)), $lang);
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
        $user = "Product: " . self::str($form, 'product_name', 120) . "\n"
            . "Price options: " . implode('; ', array_map(fn ($o) => $o[0] . ' = PHP ' . $o[1], self::prices($form))) . "\n"
            . "Quantity per order: " . (self::str($form, 'quantity', 120) ?: '-') . "\n"
            . "Selling points: " . (self::str($form, 'selling_points', 2000) ?: '-') . "\n"
            . "Who buys: " . (self::str($form, 'who_buys', 1000) ?: '-') . "\n"
            . "Promo: " . (self::str($form, 'promo', 1000) ?: 'none') . "\n\n"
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
    private function inputs(array $form, string $type = BusinessType::ORDERS): array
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
        $prices = self::prices($form);

        return array_filter([
            'product_name' => self::str($form, 'product_name', 120),
            // Spec 450: the amount first ("₱499 - 1 box / ₱899 - 2 boxes"), the shape ShopDetails::price and the content
            // check read: the whole field is the first option's amount (SHOP DETAILS, the order's COD), each part its own.
            'price' => implode(' / ', array_map(fn ($o) => '₱' . $o[1] . ' - ' . $o[0], $prices)),
            'quantity' => self::str($form, 'quantity', 120),
            'item_name_in_jnt_dashboard' => self::str($form, 'item_name', 120),
            'product_photos' => implode("\n", self::photos($form)),
            'selling_points' => self::str($form, 'selling_points', 2000),
            'who_buys' => self::str($form, 'who_buys', 1000),
            'promo' => self::str($form, 'promo', 1000),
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
