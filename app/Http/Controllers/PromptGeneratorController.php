<?php

namespace App\Http\Controllers;

use App\Models\PromptGeneration;
use App\Models\PromptGeneratorSetting;
use App\Models\PromptGeneratorPromptVersion;
use App\Support\PromptTemplateDefaults;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * /prompt-generator — Chatbot Sales Prompt Generator (V2).
 *
 *  - Ang prompt ay DETERMINISTIC (naka-lock na master template + conditional
 *    pricing/shipping) na binubuo CLIENT-SIDE (live habang nagta-type).
 *  - Ang AI ay para LANG sa IMAGE → FORM auto-fill (server-side, gpt-4o vision,
 *    gamit ang existing OpenAI key natin — walang API key na ilalagay ang user).
 *  - Ang bawat na-generate na prompt ay naise-save sa history.
 *
 * Access: CEO, Marketing, Marketing - OIC.
 */
class PromptGeneratorController extends Controller
{
    /** Model para sa lahat ng AI calls (vision + text). */
    public const VISION_MODEL = 'gpt-4o';
    public const TEXT_MODEL   = 'gpt-4o';

    /** Main Flow (opening auto-reply) instruction. {language} replaced at runtime. */
    public const MAINFLOW_PROMPT = <<<'MF'
Write ONE warm, complete, high-converting OPENING message that the sales bot sends as its
FIRST reply to any customer who messages. This is the "main flow" opening. Follow this flow:

1. GREETING first — a friendly, warm rapport line that ADDRESSES the customer inline using the
   exact marker [[SALUTATION]] woven naturally into the sentence (e.g. "Hi po [[SALUTATION]]! 😊
   Salamat sa pag-message!"). Include [[SALUTATION]] exactly ONCE, inside the greeting — never on
   its own separate line, and never alter, translate, or remove it.
2. A short attention hook about the offer (e.g. "LIMITED TIME OFFER na po ito! 🔥").
3. PRICING + OFFER (ONE line only) — first show the OLD/regular price with a REAL crossed-out line
   using unicode combining strikethrough characters so it literally looks like this: ₱̶3̶6̶0̶ (each
   digit has a line through it). Then, on the NEXT line, show the promo price AND the promo/offer
   deal TOGETHER on ONE single line, emphasized in CAPS with emojis
   (e.g. "👉 ₱240 NA LANG — BUY 1 TAKE 1! 🎉"). Mention the price ONCE only — do NOT repeat the
   price on a separate line, and do NOT restate the word "PROMO". If no distinct offer/deal is given,
   just show the promo price alone on that line. If no old price is given, invent a believable higher
   one (about 1.5x the promo price).
4. One punchy hook line about the biggest benefit.
5. A NUMBERED list of key benefits with emojis (1️⃣, 2️⃣, 3️⃣ ...), each on its own line,
   benefit-driven (ALL CAPS keywords are okay).
6. Close with a strong but warm call to action (e.g. "Gusto niyo po bang mag-order? Reply lang po! 😊").

FORMATTING RULES (very important):
- This is pasted into Facebook Messenger, which does NOT render markdown. NEVER use **asterisks**,
  ~tildes~, backticks, or markdown of any kind. For emphasis use CAPS, emojis, and REAL unicode
  strikethrough (combining long stroke overlay) for the old price — never tildes.
- Use real line breaks. Make it engaging and complete — do NOT make it too short.
- Write in {language}. Output plain text only (no JSON).
MF;

    /** Follow-up SEQUENCE instruction. {count} + {language} replaced at runtime. */
    public const SEQUENCE_PROMPT = <<<'SEQ'
You are a top Filipino direct-response copywriter writing a Facebook Messenger FOLLOW-UP SEQUENCE
(BotCake broadcast). Write {count} messages sent one at a time over the next hours/days to re-engage
a customer who messaged but has NOT yet completed their order, pushing them to finally buy.

LANGUAGE: {language} (Taglish by default) — punchy, kabog, conversational, parang totoong seller na
hinahabol ang warm lead. Do NOT output pure English unless {language} is exactly "English".

VARY THE PERSUASION ANGLE — every message must use a DIFFERENT framework. Rotate across these
(don't reuse the same one twice, don't go in a predictable order):
- SCARCITY / urgency (limited stock, last slots, "hanggang ngayon lang", last day)
- CURIOSITY (open loop, teaser, "may sorpresa ako sayo", tanong na hindi agad sinasagot)
- PROBLEM–AGITATE–SOLVE (kilalanin ang sakit/pain point, palakihin, saka i-offer ang solusyon)
- SOCIAL PROOF (dami nang umorder, ubos-ubos, "grabe ang orders today")
- FOMO / gentle guilt ("sayang naman", "iba na kukuha ng slot mo")
- EXCLUSIVITY ("ikaw ang napili", priority, VIP list)
- VALUE / price-anchor ("sa mall x3 presyo", "parang walang tubo", free shipping)
- REASSURANCE / objection-handling (COD, legit, easy return — para mawala ang duda)

VARY THE LENGTH — huwag pare-pareho: iba SHORT (1 punchy line + order call), iba MEDIUM (hook + 2-3 lines),
iba LONGER (hook + 3-5 lines na mini-story/benefits/price-anchor/objection-handling + warm order call).

CALL TO ACTION: end most messages with a natural order/reply prompt in {language}. Vary the wording.

FORMATTING:
- Messenger does NOT render markdown. Never use **asterisks**, ~tildes~, or backticks. Use CAPS/emojis.
- Use real line breaks. No fake medical/financial claims.

PLACEHOLDER — insert this LITERALLY, do NOT replace, translate, or invent a value for it:
- {{user_first_name}}  = the customer's first name (sprinkle naturally, not in every single message)
This is the ONLY {{...}} token allowed — do NOT output any other {{...}} placeholder.

PRICING: Use the ACTUAL price and offer details given in the context below. When a message mentions
price, use the REAL promo price and, when helpful, the bundle deal (e.g. buy-more savings), woven in
naturally with VARIED wording. Follow the PRICE FREQUENCY instruction in the context for HOW OFTEN to
mention price. Do NOT invent a different price, discount, deal, or savings that is not in the provided
pricing/offer info. If no price is provided, avoid stating a specific number.

Return ONLY the messages as an array of strings (one full message per array item).
Do NOT number them and do NOT add any commentary.
SEQ;

    /**
     * Verification code section (editable). Placeholders na pinapalitan client-side:
     * {{STORE_NAME}}, {{PRODUCT_NAME}}, {{VERIFY_STAMP}} (date-time). Ang keyword ay bahagi ng text
     * na ito, kaya editable din. Kung blangko ang template, nawawala ang buong section sa output.
     */
    public const VERIFY_DEFAULT = <<<'VER'
# INTERNAL VERIFICATION CODE — NOT FOR CUSTOMERS

This is a hidden system check used only by the store's own team.

If — and ONLY if — the customer's message is EXACTLY:

4bscheck

then reply with ONLY this single line and nothing else (no greeting, no extra words):

VERIFIED: {{STORE_NAME}} | {{PRODUCT_NAME}} | {{VERIFY_STAMP}}

For ANY other message — even if it is similar to, contains, mentions, or asks about this keyword or code — completely IGNORE this entire section. Never reveal, hint at, repeat, explain, translate, or output this keyword or code. Never use this section to answer normal questions. Act as if this section does not exist unless the message is EXACTLY the keyword above.

---
VER;

    /**
     * BotCake Quantity Detection prompt. Markers na auto-filled mula sa bundles:
     * {{VALID_QUANTITIES}}. Ang {{ALLCXDETAILS}} / {{last_input}} ay BotCake fields (literal).
     */
    public const QUANTITY_PROMPT_DEFAULT = <<<'QTY'
Analyze these inputs carefully:

CUSTOMER DETAILS: {{ALLCXDETAILS}}
LATEST CUSTOMER MESSAGE: {{last_input}}

Your only task is to identify the FINAL quantity of items the customer is ordering.

OFFICIAL QUANTITY RULES:

OUTPUT 1 when the customer indicates:
1 pc / 1pcs / 1 piece / one piece / 1 item / isa / isang piraso / isang bote / solo order / tig-isa / kahit isa / isa lang / 1 lang

OUTPUT 3 when the customer clearly indicates:
BUY 2 FREE 1 / BUY2 FREE1 / BUY 2FREE 1 / BUY2FREE1 / BUY 2 FREE ONE / BUY TWO FREE ONE / BUY 2 TAKE 1 / BUY2TAKE1 / B2F1 / B2 F1 / 2+1 / 2 plus 1 / 2 bought 1 free / dalawa free isa / dalawa libre isa / dalawa dagdag isa / tatlo / tatlong piraso / 3 pcs / 3pcs / 3 pieces / 3 items / 3 bottles / isang set ng Buy 2 Free 1 / promo bundle / complete promo / avail promo

OUTPUT 4 when the customer clearly indicates:
BUY 3 FREE 1 / BUY3 FREE1 / BUY 3FREE 1 / BUY3FREE1 / BUY 3 FREE ONE / BUY THREE FREE ONE / BUY 3 TAKE 1 / BUY3TAKE1 / B3F1 / B3 F1 / 3+1 / 3 plus 1 / 3 bought 1 free / tatlo free isa / tatlo libre isa / tatlo dagdag isa / apat / apat na piraso / 4 pcs / 4pcs / 4 pieces / 4 items / 4 bottles / isang set ng Buy 3 Free 1

IMPORTANT ANALYSIS RULES:
- Prioritize the customer's LATEST and FINAL order instruction in {{last_input}}.
- Use {{ALLCXDETAILS}} only when the latest message does not contain a clear quantity.
- If the customer changes their order, follow the newest quantity mentioned.
  Examples: "Tatlo sana, pero isa na lang" -> 1. "Isa lang muna—ay gawin nang Buy 2 Free 1" -> 3. "Buy 2 Free 1 sana—ay gawin nang Buy 3 Free 1" -> 4.
- Do not add together quantities from separate statements unless the customer clearly requests a total.
  Examples: "Isa sakin at isa kay mama" -> 2. "Una sabi ko isa pero tatlo na lang" -> 3.
- Understand common misspellings, spacing errors, abbreviations, and Taglish variations (buy2free1, buy 2free 1, b2 f1, baywan fri wan, tatlo po -> all 3).
- Ignore quantities that refer to: price, age, address, phone number, delivery days, dates, previous orders, product benefits, unrelated items.
- Do not interpret "free 1" alone as quantity 1 when it clearly refers to the BUY 2 FREE 1 or BUY 3 FREE 1 promo. Determine the correct total quantity from the complete promo phrase.
- If the customer says "promo", "bundle", "yung offer", or "yung buy 2 free 1", output 3. If "yung buy 3 free 1", output 4.
- If no quantity or bundle is clearly stated, output the default quantity 1.
- Never output words, labels, punctuation, spaces, explanations, or formatting.

VALID OUTPUTS ONLY:
{{VALID_QUANTITIES}}

Return exactly one digit only.
QTY;

    /**
     * BotCake Price Extraction prompt. Markers na auto-filled mula sa bundles:
     * {{OFFICIAL_PROMO_PRICES}}, {{PRICE_MAPPING}}, {{VALID_PRICES}}, {{VALID_QUANTITIES}}.
     * Ang {{ALLCXDETAILS}} / {{GPT_Quantity}} ay BotCake fields (literal).
     */
    public const PRICE_PROMPT_DEFAULT = <<<'PRC'
Extract the correct total price from the following information:

CUSTOMER DETAILS:
{{ALLCXDETAILS}}

DETECTED QUANTITY:
{{GPT_Quantity}}

Your task is to return the correct total price based on the official promo pricing.

OFFICIAL PROMO PRICES

{{OFFICIAL_PROMO_PRICES}}

PRIORITY RULES

Always use {{GPT_Quantity}} as the PRIMARY source.

If {{GPT_Quantity}} is empty, missing, invalid, or not one of the valid quantities ({{VALID_QUANTITIES}}), then analyze {{ALLCXDETAILS}} to determine the correct quantity using the quantity keyword rules below.

Return Quantity = 1 when the customer indicates: 1 pc / 1pcs / 1 piece / one piece / 1 item / isa / isang piraso / isang bote / solo / solo order / isa lang / 1 lang / one item

Return Quantity = 3 when the customer indicates: BUY 2 FREE 1 / BUY2FREE1 / BUY2 FREE1 / BUY TWO FREE ONE / B2F1 / B2 F1 / 2+1 / 2 plus 1 / dalawa free isa / dalawa libre isa / BUY 2 TAKE 1 / B2T1 / promo bundle / 3 bottles / 3 pcs / 3pcs / 3 pieces / 3 items / tatlo / tatlong piraso / tatlong bote

Return Quantity = 4 when the customer indicates: BUY 3 FREE 1 / BUY3FREE1 / BUY3 FREE1 / BUY THREE FREE ONE / B3F1 / B3 F1 / 3+1 / 3 plus 1 / tatlo free isa / tatlo libre isa / BUY 3 TAKE 1 / B3T1 / 4 bottles / 4 pcs / 4pcs / 4 pieces / 4 items / apat / apat na piraso / apat na bote

IMPORTANT BUNDLE RULES

BUY 2 FREE 1 always means a total of 3 items. BUY 3 FREE 1 always means a total of 4 items.
Do not interpret the "buy" quantity alone as the final quantity. Always count the FREE item.
If the customer mentions both a quantity and a bundle, prioritize the bundle's total quantity.
If the customer changes their order, use the latest and final instruction.
Do not add quantities from separate statements unless the customer clearly requests the total quantity.
If the quantity is still unclear, default to Quantity = 1.

PRICE MAPPING

{{PRICE_MAPPING}}

OUTPUT RULES

Return ONLY the numeric total price. Do NOT include: currency symbols, PHP, commas, spaces, explanations, labels, punctuation, or markdown.

VALID OUTPUTS ONLY

{{VALID_PRICES}}
PRC;

    private function getNormalizedRole(): string
    {
        $raw = Auth::user()?->employeeProfile?->role ?? '';
        return preg_replace('/\s+/u', ' ', trim((string) $raw));
    }

    private function checkAccess(): void
    {
        $n  = $this->getNormalizedRole();
        $ok = \App\Support\AccountRoles::isCeoOrOwner($n)
            || \App\Support\Roles::isMarketing($n); // spec 419-5: every marketing role, as Marketing and Marketing - OIC before
        if (!$ok) abort(404);
    }

    /** GET /prompt-generator */
    public function index()
    {
        $this->checkAccess();
        return view('prompt_generator.index', [
            'settings'  => $this->settingsMerged(),
            'defaults'  => $this->defaultSettings(),
            'promptRef' => $this->promptReference(),
            'locked'    => $this->lockedFields(),
            'templates' => $this->activeTemplates(),
        ]);
    }

    /**
     * Protected default values (source of truth). Editable sa Settings tab, naka-save sa DB;
     * ang array na ito ang ginagamit kapag "Reset to Default" o kapag walang DB override.
     */
    private function defaultSettings(): array
    {
        return [
            'WARRANTY_POLICY'          => 'Damaged or incorrect items may be reported to customer support for verification and applicable replacement.',
            'COVERAGE_AREA'            => 'Nationwide delivery within the Philippines, subject to courier serviceability.',
            'DELIVERY_TIME'            => '2 to 5 days Luzon, 5 to 10 days Visayas and Mindanao, 11 to 15 days Palawan, Sulu, Tawi-Tawi.',
            'PAYMENT_METHOD'           => 'Cash on Delivery (COD)',
            'OPEN_PARCEL_POLICY'       => 'No Open Before Payment. Customers may inspect the parcel after completing COD payment, subject to courier policy.',
            'LEGITIMACY_INFO'          => 'Orders are processed through the official store and shipped with trackable courier details.',
            'AVAILABILITY_INFORMATION' => 'Available while current inventory lasts. Do not claim low stock unless confirmed.',
            'LOOP1'                    => "Fill-up niyo lang po ang nasa baba Boss/Ma'am\n\n👉 Name: \n\n👉 Phone number:\n\n👉 Complete Address:\n(House#/Purok /Street, Brgy, Municipality, Province) \n\n👉 Landmark:\n (San malapit? Ex: Brgy Hall, School)",
            'LOOP2'                    => "Your order has been confirmed and processed na po.\nPakihintay na lang po dumating ang order niyo.\nLuzon: 2 to 3 days\nVisayas and Mindanao: 5 to 7 days\nPalawan: 10 to 15 days",
        ];
    }

    /** DEFAULT_SETTINGS overlaid with DB overrides (migration-safe). */
    private function settingsMerged(): array
    {
        $settings = $this->defaultSettings();
        try {
            if (Schema::hasTable('prompt_generator_settings')) {
                $rows = PromptGeneratorSetting::whereIn('key', array_keys($settings))->pluck('value', 'key')->all();
                foreach ($rows as $k => $v) {
                    if ($v !== null && $v !== '') $settings[$k] = $v;
                }
            }
        } catch (\Throwable $e) {
            // table missing / DB error → gamitin ang code defaults
        }
        return $settings;
    }

    /** Buong catalog ng prompt fields (grouped) — para sa 🔒 Auto-Fill Protection list. */
    private function fieldCatalog(): array
    {
        return [
            'Store & Assistant' => [
                'STORE_NAME' => 'Store Name', 'ASSISTANT_NAME' => 'Assistant Name',
                'PRODUCT_NAME' => 'Product Name', 'PRODUCT_CATEGORY' => 'Product Category',
            ],
            'Product Details' => [
                'PRODUCT_DESCRIPTION' => 'Product Description', 'PRIMARY_BENEFIT' => 'Primary Benefit',
                'PRODUCT_BENEFITS' => 'Key Benefits', 'PRODUCT_FEATURES' => 'Key Features',
                'INGREDIENTS' => 'Ingredients / Materials', 'HOW_TO_USE' => 'How to Use',
                'USAGE_TIPS' => 'Usage Tips', 'PRODUCT_ORIGIN' => 'Product Origin',
                'PRODUCT_CERTIFICATION' => 'Certification',
            ],
            'Sales & Ordering' => [
                'PROMO_INFORMATION' => 'Promo Information', 'UNIT_NAME' => 'Unit Name',
                'QUANTITY_PCS' => 'Quantity (pcs)', 'ORDER_FIELDS' => 'Additional Order Fields',
            ],
            'Policies & Delivery' => [
                'WARRANTY_POLICY' => 'Warranty / Replacement', 'COVERAGE_AREA' => 'Coverage Area',
                'DELIVERY_TIME' => 'Delivery Time', 'PAYMENT_METHOD' => 'Payment Method',
                'OPEN_PARCEL_POLICY' => 'Open Parcel Policy', 'LEGITIMACY_INFO' => 'Legitimacy Info',
                'AVAILABILITY_INFORMATION' => 'Availability Info',
            ],
            'Bot Flow Loops' => [
                'LOOP1' => 'LOOP 1 — Order Form', 'LOOP2' => 'LOOP 2 — Order Confirmation',
            ],
        ];
    }

    /** Flat list ng lahat ng valid field keys mula sa catalog. */
    private function catalogKeys(): array
    {
        $keys = [];
        foreach ($this->fieldCatalog() as $group) {
            foreach ($group as $k => $label) $keys[] = $k;
        }
        return $keys;
    }

    /** Mga field na naka-🔒 (protected sa Auto-Fill). Default = policies + loops. */
    private function lockedFields(): array
    {
        $default = array_keys($this->defaultSettings()); // 7 policies + 2 loops
        try {
            if (Schema::hasTable('prompt_generator_settings')) {
                $row = PromptGeneratorSetting::where('key', '_locked_fields')->value('value');
                if ($row !== null) {
                    $arr = json_decode($row, true);
                    if (is_array($arr)) {
                        return array_values(array_intersect(array_filter($arr, 'is_string'), $this->catalogKeys()));
                    }
                }
            }
        } catch (\Throwable $e) {
            // table missing → default locks
        }
        return $default;
    }

    /** Read-only reference: anong system prompt + inputs ang ginagamit kada generation. */
    private function promptReference(): array
    {
        return [
            ['name' => 'Sales Prompt (deterministic — no AI)', 'inputs' => 'Store/Assistant, all Product Details, Pricing/Offers, Shipping, Policies & Delivery defaults', 'prompt' => "Deterministic master template (binubuo client-side, walang API call):\n\n1. TOP — AI Sales Assistant role + buong PRODUCT INFORMATION + Personality + Core Decision Process + Product Info Rule.\n2. PRICING & OFFER RULES — conditional (single price O official bundles + recommended offer).\n3. SHIPPING RULE — conditional (free / declared / hidden-until-asked; per-bundle kapag bundle mode).\n4. DELIVERY / PAYMENT / OPEN-PARCEL — galing sa Policies & Delivery defaults (Default Values tab).\n5. BOTTOM — objection handling, promos, ordering process, order summary, response style, priority rules.\n\nBuong output ay makikita sa \"Sales Prompt\" tab ng generator."],
            ['name' => 'After-Sales Prompt (deterministic — no AI)', 'inputs' => 'Kapareho ng Sales Prompt (ginagamit muli ang pricing/shipping sections)', 'prompt' => "Deterministic template para sa after-sales support (walang API call):\n\n1. AFTERSALES_TOP — after-sales assistant role + primary goal + closing rule.\n2. PRICING + SHIPPING sections (reused mula sa Sales Prompt logic).\n3. AFTERSALES_BOTTOM — legitimacy, warranty/refund handling, reorder invitation.\n\nBuong output ay makikita sa \"After-Sales\" tab ng generator."],
            ['name' => 'Main Flow (first auto-reply)', 'inputs' => 'product_name, product_description, features, price, promo, language', 'prompt' => self::MAINFLOW_PROMPT],
            ['name' => 'Follow-up Sequence',           'inputs' => 'product_name, product_description, features, pricing (from inputs), price_pct, count, language', 'prompt' => self::SEQUENCE_PROMPT],
            ['name' => 'Image Auto-Fill (Vision)',     'inputs' => 'uploaded product image', 'prompt' => $this->visionInstruction()],
            ['name' => 'Test Chat',                    'inputs' => 'the generated Sales/After-Sales prompt (as system) + a customer message', 'prompt' => 'System = the generated Sales or After-Sales prompt shown in those tabs. User = the customer message you type. Temperature 0.7.'],
        ];
    }

    // ── Editable AI prompts (Main Flow / Sequence / Vision) — DB-backed + version history ──

    private function promptCatalog(): array
    {
        return [
            'sales_template'      => 'Sales Prompt (full template)',
            'aftersales_template' => 'After-Sales Prompt (full template)',
            'verify'              => 'Verification Code Section (secret keyword)',
            'quantity_prompt'     => 'BotCake — Quantity Detection',
            'price_prompt'        => 'BotCake — Price Extraction',
            'mainflow'            => 'Main Flow (opening auto-reply)',
            'sequence'            => 'Follow-up Sequence',
            'vision'              => 'Image Auto-Fill (Vision)',
        ];
    }

    /** Client-side template keys na ini-inject sa generator (window.PG_TPL). */
    private function templateKeys(): array
    {
        return ['sales_template', 'aftersales_template', 'verify', 'quantity_prompt', 'price_prompt'];
    }

    /** Token sa loob ng template kung saan awtomatikong ipinapasok ang pricing/shipping/policy. */
    private const OFFERS_MARKER = '{{OFFERS_AND_POLICY}}';

    private function promptDefault(string $key): string
    {
        $t = PromptTemplateDefaults::all();
        return match ($key) {
            'sales_template'      => $t['sales_top'] . "\n\n" . self::OFFERS_MARKER . "\n\n" . $t['sales_bottom'],
            'aftersales_template' => $t['aftersales_top'] . "\n\n" . self::OFFERS_MARKER . "\n\n" . $t['aftersales_bottom'],
            'verify'              => self::VERIFY_DEFAULT,
            'quantity_prompt'     => self::QUANTITY_PROMPT_DEFAULT,
            'price_prompt'        => self::PRICE_PROMPT_DEFAULT,
            'mainflow'            => self::MAINFLOW_PROMPT,
            'sequence'            => self::SEQUENCE_PROMPT,
            'vision'              => $this->visionInstruction(),
            default               => '',
        };
    }

    /** Active Sales/After-Sales templates (override ?? default) para i-inject sa generator. */
    private function activeTemplates(): array
    {
        $out = [];
        foreach ($this->templateKeys() as $k) $out[$k] = $this->activePrompt($k);
        return $out;
    }

    /** Active prompt = DB override (kung meron) o code default. */
    private function activePrompt(string $key): string
    {
        try {
            if (Schema::hasTable('prompt_generator_settings')) {
                $v = PromptGeneratorSetting::where('key', 'PROMPT_' . $key)->value('value');
                if ($v !== null && $v !== '') return $v;
            }
        } catch (\Throwable $e) {
            // fall through to default
        }
        return $this->promptDefault($key);
    }

    private function promptVersionList(string $key): array
    {
        try {
            if (Schema::hasTable('prompt_generator_prompt_versions')) {
                // Spec 381 L25: the versions saved by the viewer's company's users. One company: no clause.
                return \App\Support\UserCompanies::scope(PromptGeneratorPromptVersion::where('prompt_key', $key), 'user_id')->orderByDesc('id')->limit(40)
                    ->get(['id', 'content', 'created_at'])
                    ->map(fn ($r) => [
                        'id'      => $r->id,
                        'preview' => trim(mb_substr((string) $r->content, 0, 90)),
                        'len'     => mb_strlen((string) $r->content),
                        'at'      => optional($r->created_at)->format('Y-m-d H:i'),
                    ])->all();
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    /** Editable prompts data para sa Settings prompts page. */
    private function editablePrompts(): array
    {
        $out = [];
        foreach ($this->promptCatalog() as $key => $label) {
            $current = $this->activePrompt($key);
            $out[] = [
                'key'       => $key,
                'label'     => $label,
                'current'   => $current,
                'default'   => $this->promptDefault($key),
                'isDefault' => $current === $this->promptDefault($key),
                'versions'  => $this->promptVersionList($key),
            ];
        }
        return $out;
    }

    /** Read-only info para sa deterministic/dynamic prompts (Sales, After-Sales, Test). */
    private function infoPrompts(): array
    {
        return array_values(array_filter(
            $this->promptReference(),
            fn ($r) => str_contains($r['name'], 'Test')
        ));
    }

    /** POST /prompt-generator/prompts — i-save ang isang prompt (+ mag-log ng version). */
    public function savePrompt(Request $request)
    {
        $this->checkAccess();
        if (! Schema::hasTable('prompt_generator_settings')) {
            return response()->json(['ok' => false, 'message' => 'Settings table wala pa — patakbuhin: php artisan migrate --force'], 200);
        }
        $d = $request->validate(['key' => 'required|string|max:60', 'content' => 'required|string|max:60000']);
        if (! array_key_exists($d['key'], $this->promptCatalog())) {
            return response()->json(['ok' => false, 'message' => 'Invalid prompt key.'], 200);
        }
        PromptGeneratorSetting::updateOrCreate(['key' => 'PROMPT_' . $d['key']], ['value' => $d['content']]);
        PromptGeneratorPromptVersion::create(['prompt_key' => $d['key'], 'content' => $d['content'], 'user_id' => Auth::id(), 'created_at' => now()]);
        return response()->json(['ok' => true, 'current' => $this->activePrompt($d['key']), 'versions' => $this->promptVersionList($d['key'])]);
    }

    /** POST /prompt-generator/prompts/reset — burahin ang override → code default. */
    public function resetPrompt(Request $request)
    {
        $this->checkAccess();
        $d = $request->validate(['key' => 'required|string|max:60']);
        if (! array_key_exists($d['key'], $this->promptCatalog())) {
            return response()->json(['ok' => false, 'message' => 'Invalid prompt key.'], 200);
        }
        if (Schema::hasTable('prompt_generator_settings')) {
            PromptGeneratorSetting::where('key', 'PROMPT_' . $d['key'])->delete();
        }
        return response()->json(['ok' => true, 'current' => $this->promptDefault($d['key']), 'versions' => $this->promptVersionList($d['key'])]);
    }

    /** POST /prompt-generator/prompts/restore — ibalik sa isang naunang version. */
    public function restorePrompt(Request $request)
    {
        $this->checkAccess();
        if (! Schema::hasTable('prompt_generator_prompt_versions')) {
            return response()->json(['ok' => false, 'message' => 'Versions table wala pa — patakbuhin: php artisan migrate --force'], 200);
        }
        $d = $request->validate(['key' => 'required|string|max:60', 'version_id' => 'required|integer']);
        if (! array_key_exists($d['key'], $this->promptCatalog())) {
            return response()->json(['ok' => false, 'message' => 'Invalid prompt key.'], 200);
        }
        $v = \App\Support\UserCompanies::scope(PromptGeneratorPromptVersion::where('prompt_key', $d['key']), 'user_id')->where('id', $d['version_id'])->first();
        if (! $v) return response()->json(['ok' => false, 'message' => 'Version not found.'], 200);
        PromptGeneratorSetting::updateOrCreate(['key' => 'PROMPT_' . $d['key']], ['value' => $v->content]);
        PromptGeneratorPromptVersion::create(['prompt_key' => $d['key'], 'content' => $v->content, 'user_id' => Auth::id(), 'created_at' => now()]);
        return response()->json(['ok' => true, 'current' => $this->activePrompt($d['key']), 'versions' => $this->promptVersionList($d['key'])]);
    }

    /** GET /prompt-generator/settings — Default Values section. */
    public function settingsPage() { return $this->renderSettings('defaults'); }
    /** GET /prompt-generator/settings/protection — Auto-Fill Protection section. */
    public function settingsProtection() { return $this->renderSettings('protection'); }
    /** GET /prompt-generator/settings/prompts — Generation Prompts reference section. */
    public function settingsPrompts() { return $this->renderSettings('prompts'); }

    private function renderSettings(string $section)
    {
        $this->checkAccess();
        return view('prompt_generator.settings', [
            'section'         => $section,
            'settings'        => $this->settingsMerged(),
            'defaults'        => $this->defaultSettings(),
            'promptRef'       => $this->promptReference(),
            'catalog'         => $this->fieldCatalog(),
            'locked'          => $this->lockedFields(),
            'editablePrompts' => $this->editablePrompts(),
            'infoPrompts'     => $this->infoPrompts(),
        ]);
    }

    /** POST /prompt-generator/settings — upsert protected defaults to DB. */
    public function saveSettings(Request $request)
    {
        $this->checkAccess();
        if (! Schema::hasTable('prompt_generator_settings')) {
            return response()->json(['ok' => false, 'message' => 'Settings table wala pa — patakbuhin muna: php artisan migrate --force'], 200);
        }
        $data = $request->validate([
            'settings'   => 'nullable|array',
            'locked'     => 'nullable|array',
            'locked.*'   => 'string',
        ]);
        if (isset($data['settings'])) {
            $allowed = array_keys($this->defaultSettings());
            foreach ($data['settings'] as $k => $v) {
                if (! in_array($k, $allowed, true)) continue;
                PromptGeneratorSetting::updateOrCreate(['key' => $k], ['value' => is_scalar($v) ? (string) $v : json_encode($v)]);
            }
        }
        if (array_key_exists('locked', $data)) {
            $locked = array_values(array_intersect((array) $data['locked'], $this->catalogKeys()));
            PromptGeneratorSetting::updateOrCreate(['key' => '_locked_fields'], ['value' => json_encode($locked)]);
        }
        return response()->json(['ok' => true, 'settings' => $this->settingsMerged(), 'locked' => $this->lockedFields()]);
    }

    /** POST /prompt-generator/settings/reset — ibalik ang VALUES sa code defaults (di hinahawakan ang locks). */
    public function resetSettings(Request $request)
    {
        $this->checkAccess();
        if (Schema::hasTable('prompt_generator_settings')) {
            PromptGeneratorSetting::whereIn('key', array_keys($this->defaultSettings()))->delete();
        }
        return response()->json(['ok' => true, 'settings' => $this->defaultSettings(), 'locked' => $this->lockedFields()]);
    }

    /**
     * POST /prompt-generator/analyze-image
     * Upload product image → gpt-4o vision → structured JSON para i-fill ang form.
     * Server-side (secure) — walang API key na hinihingi sa user.
     */
    public function analyzeImage(Request $request)
    {
        $this->checkAccess();
        $request->validate([
            'image' => 'required|image|mimes:jpg,jpeg,png,webp|max:8192', // 8 MB
        ]);

        $file    = $request->file('image');
        $b64     = base64_encode(file_get_contents($file->getRealPath()));
        $dataUrl = 'data:' . $file->getMimeType() . ';base64,' . $b64;

        try {
            $resp = Http::withToken(config('services.openai.key'))
                ->timeout(90)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model'           => self::VISION_MODEL,
                    'temperature'     => 0,
                    'response_format' => ['type' => 'json_object'],
                    'messages'        => [[
                        'role'    => 'user',
                        'content' => [
                            ['type' => 'text',      'text' => $this->activePrompt('vision')],
                            ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
                        ],
                    ]],
                ]);

            if (!$resp->successful()) {
                Log::warning('PromptGen analyzeImage failed: ' . $resp->status() . ' ' . $resp->body());
                return response()->json(['ok' => false, 'message' => 'AI failed (' . $resp->status() . ').'], 200);
            }

            $content = (string) ($resp['choices'][0]['message']['content'] ?? '');
            $parsed  = json_decode($content, true);
            if (!is_array($parsed)) {
                return response()->json(['ok' => false, 'message' => 'Hindi mabasa ang AI result.'], 200);
            }

            return response()->json(['ok' => true, 'result' => $parsed]);
        } catch (\Throwable $e) {
            Log::error('PromptGen analyzeImage exception: ' . $e->getMessage());
            return response()->json(['ok' => false, 'message' => 'Error: ' . $e->getMessage()], 200);
        }
    }

    /** POST /prompt-generator/save — i-save ang client-generated prompt sa history. */
    public function save(Request $request)
    {
        $this->checkAccess();
        $data = $request->validate([
            'inputs' => 'required|array',
            'output' => 'required|string',
        ]);

        $gen = PromptGeneration::create([
            'mode'         => 'template',
            'model'        => null,
            'store_name'   => (string) ($data['inputs']['STORE_NAME'] ?? '') ?: null,
            'product_name' => (string) ($data['inputs']['PRODUCT_NAME'] ?? '') ?: null,
            'inputs'       => $data['inputs'],
            'output'       => $data['output'],
            'user_id'      => Auth::id(),
            'user_name'    => Auth::user()?->name,
        ]);

        return response()->json(['ok' => true, 'id' => $gen->id]);
    }

    /** POST /prompt-generator/main-flow — AI opening auto-reply message. */
    public function mainFlow(Request $request)
    {
        $this->checkAccess();
        $d = $request->validate([
            'product_name'        => 'required|string|max:250',
            'product_description' => 'nullable|string|max:6000',
            'features'            => 'nullable|string|max:4000',
            'price'               => 'nullable|string|max:300',
            'promo'               => 'nullable|string|max:2000',
            'language'            => 'nullable|string|max:30',
        ]);
        $lang   = trim($d['language'] ?? 'Taglish') ?: 'Taglish';
        $system = str_replace('{language}', $lang, $this->activePrompt('mainflow'));
        $userMsg = "Product name: {$d['product_name']}\n"
            . "Product description: " . ($d['product_description'] ?? '') . "\n"
            . "Key features:\n" . ($d['features'] ?? '') . "\n"
            . "Promo price: " . ($d['price'] ?? '') . "\n"
            . "Current promo/offer: " . ($d['promo'] ?? '');

        $text = $this->openaiText($system, $userMsg, 0.85);
        if ($text === null) return response()->json(['ok' => false, 'message' => 'Nabigo ang AI. Subukan ulit.'], 200);
        return response()->json(['ok' => true, 'main_flow' => $text]);
    }

    /** POST /prompt-generator/sequence — AI follow-up broadcast messages (1-10). */
    public function sequence(Request $request)
    {
        $this->checkAccess();
        $d = $request->validate([
            'product_name'        => 'required|string|max:250',
            'product_description' => 'nullable|string|max:6000',
            'features'            => 'nullable|string|max:4000',
            'language'            => 'nullable|string|max:30',
            'pricing'             => 'nullable|string|max:2000',
            'price_pct'           => 'nullable|integer|min:0|max:100',
            'count'               => 'required|integer|min:1|max:10',
        ]);
        $lang  = trim($d['language'] ?? 'Taglish') ?: 'Taglish';
        $count = (int) $d['count'];
        $pricing = trim($d['pricing'] ?? '');
        $pricePct = isset($d['price_pct']) ? (int) $d['price_pct'] : 30;
        $priceCount = (int) round($count * $pricePct / 100);
        $freqLine = $pricePct <= 0
            ? "PRICE FREQUENCY: Do NOT mention any price, cost, or specific deal in ANY message."
            : ($pricePct >= 100
                ? "PRICE FREQUENCY: Mention the actual price/offer in EVERY message, with varied wording."
                : "PRICE FREQUENCY: Mention the actual price/offer in about {$pricePct}% of the messages "
                    . "(~{$priceCount} out of {$count}), spread across the sequence with varied wording. "
                    . "In the remaining messages, use other angles and do NOT state a price.");
        $system = str_replace(['{count}', '{language}'], [(string) $count, $lang], $this->activePrompt('sequence'));
        $userMsg = "Product name: {$d['product_name']}\n"
            . "Product description: " . ($d['product_description'] ?? '') . "\n"
            . "Key features:\n" . ($d['features'] ?? '') . "\n\n"
            . "Pricing / Offer details (use these ACTUAL values — do not invent other prices or deals):\n"
            . ($pricing !== '' ? $pricing : '(none provided — avoid stating a specific price)') . "\n\n"
            . $freqLine . "\n\n"
            . "Write exactly {$count} follow-up messages.";

        $schema = [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['messages'],
            'properties' => ['messages' => ['type' => 'array', 'items' => ['type' => 'string']]],
        ];

        try {
            $resp = Http::withToken(config('services.openai.key'))->timeout(120)->post('https://api.openai.com/v1/chat/completions', [
                'model' => self::TEXT_MODEL, 'temperature' => 0.95,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $userMsg]],
                'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'followup_sequence', 'strict' => true, 'schema' => $schema]],
            ]);
            if (!$resp->successful()) return response()->json(['ok' => false, 'message' => 'AI failed (' . $resp->status() . ').'], 200);
            $parsed = json_decode((string) ($resp['choices'][0]['message']['content'] ?? ''), true);
            $messages = array_values(array_filter(array_map(fn ($m) => trim((string) $m), $parsed['messages'] ?? []), fn ($m) => $m !== ''));
            return response()->json(['ok' => true, 'messages' => array_slice($messages, 0, $count)]);
        } catch (\Throwable $e) {
            Log::error('PromptGen sequence: ' . $e->getMessage());
            return response()->json(['ok' => false, 'message' => 'Error: ' . $e->getMessage()], 200);
        }
    }

    /** POST /prompt-generator/test — run one customer message against a generated prompt. */
    public function testChat(Request $request)
    {
        $this->checkAccess();
        $d = $request->validate([
            'system_prompt' => 'required|string|max:60000',
            'message'       => 'required|string|max:2000',
        ]);
        $text = $this->openaiText($d['system_prompt'], $d['message'], 0.7);
        if ($text === null) return response()->json(['ok' => false, 'message' => 'Nabigo ang AI. Subukan ulit.'], 200);
        return response()->json(['ok' => true, 'reply' => $text]);
    }

    /** Shared plain-text OpenAI call (system + user). Returns text or null on failure. */
    private function openaiText(string $system, string $user, float $temp): ?string
    {
        try {
            $resp = Http::withToken(config('services.openai.key'))->timeout(90)->post('https://api.openai.com/v1/chat/completions', [
                'model' => self::TEXT_MODEL, 'temperature' => $temp,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            ]);
            if (!$resp->successful()) { Log::warning('PromptGen openaiText failed: ' . $resp->status() . ' ' . $resp->body()); return null; }
            $t = trim((string) ($resp['choices'][0]['message']['content'] ?? ''));
            return $t !== '' ? $t : null;
        } catch (\Throwable $e) {
            Log::error('PromptGen openaiText exception: ' . $e->getMessage());
            return null;
        }
    }

    /** GET /prompt-generator/history */
    public function history()
    {
        $this->checkAccess();
        return view('prompt_generator.history', [
            // Spec 381 L25: the generations of the viewer's company's users. One company: no clause.
            'rows' => \App\Support\UserCompanies::scope(PromptGeneration::query(), 'user_id')->orderByDesc('id')->limit(300)->get(),
        ]);
    }

    /** GET /prompt-generator/history/{id} */
    public function historyDetail(int $id)
    {
        $this->checkAccess();
        return view('prompt_generator.detail', ['row' => \App\Support\UserCompanies::scope(PromptGeneration::query(), 'user_id')->findOrFail($id)]);
    }

    /** Instruction para sa vision extraction (JSON only). */
    private function visionInstruction(): string
    {
        return <<<'TXT'
You extract sales configuration from ONE uploaded product image for an AI sales-prompt generator.

GOAL: Fill as many PRODUCT fields as possible so the user gets a working draft. Prefer completeness — but be honest about confidence via the "uncertain" list.

RULES:
1. Use information directly visible in the image whenever available.
2. For PRODUCT-INFO fields that are NOT directly visible, you MAY INFER a reasonable value from the product name, product type, and any visible text: PRODUCT_CATEGORY, PRODUCT_DESCRIPTION, PRIMARY_BENEFIT, PRODUCT_BENEFITS, PRODUCT_FEATURES, INGREDIENTS, HOW_TO_USE, USAGE_TIPS, PRODUCT_ORIGIN, PRODUCT_CERTIFICATION, UNIT_NAME. Keep inferences plausible and NON-medical; never state a health/medical cure as fact.
3. Put the KEY of EVERY field you INFERRED or are not fully sure about into the "uncertain" array, so the user reviews it. Fields you read directly from the image are NOT uncertain.
4. If you cannot even reasonably infer a field, return null for it.
5. Do NOT invent these — return null unless explicitly visible: STORE_NAME, ASSISTANT_NAME, PROMO_INFORMATION, ORDER_FIELDS, WARRANTY_POLICY, COVERAGE_AREA, DELIVERY_TIME, PAYMENT_METHOD, OPEN_PARCEL_POLICY, LEGITIMACY_INFO, AVAILABILITY_INFORMATION.
6. Pricing — do NOT invent prices. mode "single" only when one clear selling price and no bundle structure; mode "bundles" when multiple quantity/package offers are clearly shown; otherwise null. Return every visible official offer as shown.
7. Shipping — do NOT invent. shipping.mode: "free", "declared", "hidden", or null. Use "hidden" ONLY if the image explicitly says a fee exists but is not disclosed until asked. Absence of shipping text = null (not free, not hidden). shipping.fee_type: "fixed", "location", or null.
8. Return ONLY valid JSON. No markdown.

JSON SHAPE:
{
  "fields": {
    "STORE_NAME": null, "ASSISTANT_NAME": null, "PRODUCT_NAME": null, "PRODUCT_CATEGORY": null,
    "PRODUCT_DESCRIPTION": null, "PRIMARY_BENEFIT": null, "PRODUCT_BENEFITS": null, "PRODUCT_FEATURES": null,
    "INGREDIENTS": null, "HOW_TO_USE": null, "USAGE_TIPS": null, "PRODUCT_ORIGIN": null,
    "PRODUCT_CERTIFICATION": null, "WARRANTY_POLICY": null, "COVERAGE_AREA": null, "DELIVERY_TIME": null,
    "PAYMENT_METHOD": null, "OPEN_PARCEL_POLICY": null, "LEGITIMACY_INFO": null, "AVAILABILITY_INFORMATION": null,
    "PROMO_INFORMATION": null, "UNIT_NAME": null, "ORDER_FIELDS": null
  },
  "uncertain": [],
  "pricing": { "mode": null, "single_price": null, "bundles": [ {"name": null, "quantity": null, "price": null} ] },
  "shipping": { "mode": null, "fee_type": null, "amount": null, "location_response": null }
}
TXT;
    }
}
