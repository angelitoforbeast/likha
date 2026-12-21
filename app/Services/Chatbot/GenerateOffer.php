<?php

namespace App\Services\Chatbot;

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 456: the offer of a Generate form (its price mode) as the staff tool's variables, so every text, the Loop 3 Form
 * total and the order's COD amount (the Price field, SHOP DETAILS) agree.
 *
 * Price modes (the tool's Selling Mode): Current Setup (price per piece + minimum quantity + shipping fee), Flexible Offer
 * (item price for the whole offer + quantity + shipping fee, total = item price + shipping fee), Pure Selling (the final
 * promo price, FREE SHIPPING, a selling line). The tool's values() and deriveExcelBasics(), written here.
 *
 * Amendments 456-1..3: where the shipping fee amount first shows is picked per Generate (SHOW): Main Flow, Loop 1, Loop 2
 * or Loop 3; from that point on every part states it, and the Loop 3 Form TOTAL always does. A company may pick any of
 * the four only when its setting `company.<slug>.generate.shipping_display` is "later" (Likha and Incepxion, written by a
 * data-only migration; the platform admin can change it); every other company is fixed to Main Flow.
 */
final class GenerateOffer
{
    public const MODES = ['current' => 'Current Setup', 'flexible' => 'Flexible Offer', 'pure' => 'Pure Selling'];
    public const SHOW = ['main_flow' => 'Main Flow', 'loop_1' => 'Loop 1', 'loop_2' => 'Loop 2', 'loop_3' => 'Loop 3'];
    /** The step of each choice: a prompt N states the fee when its step is at least the choice's; a message only at 0. */
    private const STEP = ['main_flow' => 0, 'loop_1' => 1, 'loop_2' => 2, 'loop_3' => 3];

    public const SETTING = 'generate.shipping_display';
    public const LATER = 'later';
    public const UPFRONT = 'upfront';
    public const DISPLAYS = [self::UPFRONT => 'Main Flow only (the fee shows at once)', self::LATER => 'Any step (Main Flow, Loop 1, Loop 2 or Loop 3)'];

    /**
     * The tool's master inputs that are the business's own rules and persona: key => [label, group, default]. The defaults
     * are the tool's (its manual defaults and its review defaults); the person checks them on the form.
     */
    public const BUSINESS = [
        'DELIVERY_ADDRESS_TYPE' => ['Delivery address label', 'Order & customer', 'complete delivery address'],
        'ORDER_CHANNEL' => ['Order channel', 'Order & customer', 'Messenger'],
        'REQUIRED_CONTACT_FIELD' => ['Required contact field', 'Order & customer', 'active cellphone number'],
        'PAYMENT_METHOD' => ['Payment method', 'Payment & delivery', 'Cash on Delivery (COD)'],
        'PAYMENT_METHOD_MESSAGE' => ['Payment method message', 'Payment & delivery', 'Cash on Delivery (COD) po tayo.'],
        'PAYMENT_METHOD_SHORT' => ['Payment method short', 'Payment & delivery', 'COD'],
        'DELIVERY_FEE_MESSAGE' => ['Delivery fee message (when the fee amount is not shown yet)', 'Payment & delivery', 'Plus Express Delivery fee lang po.'],
        'DELIVERY_TIMEFRAME' => ['Delivery timeframe', 'Payment & delivery', '3–7 days'],
        'DELIVERY_COVERAGE' => ['Delivery coverage', 'Payment & delivery', 'nationwide'],
        'DELIVERY_AREA_RESPONSE' => ['Delivery area reply', 'Payment & delivery', 'Yes po, nationwide ang delivery natin. 😊'],
        'COURIER_NAME' => ['Courier name', 'Payment & delivery', 'J&T Express'],
        'WARRANTY_OFFER' => ['Warranty offer', 'Warranty & policies', 'FREE Lifetime Warranty'],
        'WARRANTY_CLAIM' => ['Warranty claim', 'Warranty & policies', 'kahit masira, papalitan agad'],
        'WARRANTY_RESPONSE' => ['Warranty reply', 'Warranty & policies', 'Kahit masira, papalitan agad—no worries!'],
        'REFUND_RETURN_POLICY' => ['Refund / return policy', 'Warranty & policies', 'Strictly no refunds and returns.'],
        'OPEN_POLICY_NAME' => ['Open parcel policy name', 'Warranty & policies', 'No Open Policy'],
        'OPEN_BEFORE_PAYMENT_RULE' => ['Open before payment rule', 'Warranty & policies', 'Hindi po available ang open-before-payment.'],
        'OPEN_BEFORE_PAYMENT_POLICY' => ['Open before payment policy', 'Warranty & policies', 'Courier policy po na kailangang ma-settle muna ang parcel bago ito buksan.'],
        'PREORDER_OPTION' => ['Pre-order rule', 'Warranty & policies', 'Pre-order is available for the next restock.'],
        'LEGITIMACY_RESPONSE' => ['Legitimacy / scam reply', 'Warranty & policies', 'Legit po ang order at may tracking support para ma-monitor ninyo ang parcel. 😊'],
        'LOYALTY_REWARD_RESPONSE' => ['Loyalty reward reply', 'Rewards & offers', 'For every purchase, may chance kayo sa monthly raffle! Keep niyo lang po waybills niyo.'],
        'SPECIAL_OFFER_RESPONSE' => ['Special offer reply', 'Rewards & offers', 'Naka-promo po ngayon! Para sa inyo, may freebie din po kami.'],
        'PROMO_LIMITATION' => ['Promo quantity limitation', 'Rewards & offers', 'I-offer lang ang active promo/bundle na naka-set para sa product. Huwag gumawa ng custom quantity pricing.'],
        'STOCK_URGENCY' => ['Stock / promo urgency', 'Rewards & offers', 'limited lang ang promo stocks habang available'],
        'ASSISTANT_NAME' => ['Assistant name', 'Bot persona & language', 'Mae'],
        'ASSISTANT_ROLE' => ['Assistant role', 'Bot persona & language', 'sales assistant'],
        'LANGUAGE_STYLE' => ['Language style', 'Bot persona & language', 'Natural Taglish, mostly Tagalog'],
        'PRIMARY_LANGUAGE' => ['Primary language', 'Bot persona & language', 'Tagalog'],
        'MAX_REPLY_WORDS' => ['Max reply words', 'Bot persona & language', '30'],
        'SHORT_REPLY_WORDS' => ['Short reply words', 'Bot persona & language', '20'],
    ];

    /**
     * Amendment 456-4 (2): the rules whose staff-tool default is a policy, a claim or the persona of Likha and Incepxion
     * (warranty, refunds, open parcel, pre-order, raffle, freebies, urgency, courier and delivery promises, the
     * assistant's name). Only a company that may hold the shipping fee back (the house companies) gets these defaults;
     * every other company types its own (Generate asks for each one), so no invented policy reaches its customers.
     */
    public const HOUSE_ONLY = ['DELIVERY_TIMEFRAME', 'DELIVERY_COVERAGE', 'DELIVERY_AREA_RESPONSE', 'COURIER_NAME', 'WARRANTY_OFFER', 'WARRANTY_CLAIM',
        'WARRANTY_RESPONSE', 'REFUND_RETURN_POLICY', 'OPEN_POLICY_NAME', 'OPEN_BEFORE_PAYMENT_RULE', 'OPEN_BEFORE_PAYMENT_POLICY', 'PREORDER_OPTION',
        'LEGITIMACY_RESPONSE', 'LOYALTY_REWARD_RESPONSE', 'SPECIAL_OFFER_RESPONSE', 'STOCK_URGENCY', 'ASSISTANT_NAME'];

    /** The product details (the tool's AI-autofill fields): typed, or filled by the AI from the product when empty. */
    public const DETAILS = [
        'PRODUCT_DESCRIPTION' => 'Product description',
        'PRODUCT_USES' => 'Product uses',
        'PRODUCT_BENEFITS' => 'Product benefits',
        'PRODUCT_BENEFITS_RESPONSE' => 'Why choose the product (reply)',
        'PRODUCT_FEATURE' => 'Product feature',
        'PRODUCT_FEATURE_RESPONSE' => 'Product feature reply',
        'PRODUCT_SPECS' => 'Product specs',
        'PRODUCT_VALUE_RESPONSE' => 'Product value reply',
        'EFFECTIVENESS_RESPONSE' => 'Effectiveness reply',
        'EFFECTIVENESS_DURABILITY_RESPONSE' => 'Effectiveness / durability reply',
        'PERSONAL_RECOMMENDATION_RESPONSE' => 'Personal recommendation reply',
        'FEEDBACK_RESPONSE' => 'Customer feedback reply',
        'VARIANT_TYPE' => 'Variant type',
        'QUALITY_AUTHENTICITY_ASSURANCE' => 'Quality assurance (English)',
        'QUALITY_AUTHENTICITY_ASSURANCE_TAGALOG' => 'Quality assurance (Tagalog)',
    ];

    public const MAX_VAR = 3000;

    // ---- The company's choices (amendments 456-1..3) ----

    public static function settingKey(string $co): string
    {
        return 'company.' . $co . '.' . self::SETTING;
    }

    /**
     * Amendment 456-7 (9): each company's setting, read once per request (the request it was read in; a new request, or
     * forget(), reads again). @var array<string, string>
     */
    private static array $displays = [];
    private static ?\WeakReference $displaysFor = null;

    /** later or upfront (no row: upfront). */
    public static function display(?string $co = null): string
    {
        $co ??= Company::current();
        self::fresh();
        if (!isset(self::$displays[$co])) self::displays([$co]);

        return self::$displays[$co];
    }

    /** Amendment 456-7 (9): the settings of many companies in one read: slug => later or upfront. @return array<string, string> */
    public static function displays(array $cos): array
    {
        self::fresh();
        $want = array_values(array_unique(array_filter(array_map('strval', $cos), fn ($c) => $c !== '' && !isset(self::$displays[$c]))));
        if ($want) {
            try {
                $rows = DB::table('app_settings')->whereIn('key', array_map(fn ($c) => self::settingKey($c), $want))->pluck('value', 'key')->all();
            } catch (Throwable) {
                $rows = [];
            }
            foreach ($want as $c) self::$displays[$c] = mb_strtolower(trim((string) ($rows[self::settingKey($c)] ?? ''))) === self::LATER ? self::LATER : self::UPFRONT;
        }
        $out = [];
        foreach ($cos as $c) if (isset(self::$displays[(string) $c])) $out[(string) $c] = self::$displays[(string) $c];

        return $out;
    }

    /** Read the settings again (after a write that is not setDisplay(), e.g. a migration or a test). */
    public static function forget(): void
    {
        self::$displays = [];
        self::$displaysFor = null;
    }

    private static function fresh(): void
    {
        $req = app()->bound('request') ? app('request') : null;
        if ($req === null || self::$displaysFor?->get() !== $req) {
            self::$displays = [];
            self::$displaysFor = $req ? \WeakReference::create($req) : null;
        }
    }

    /** Amendment 456-4: the rules with a house-only default. @return list<string> */
    public static function houseOnly(): array
    {
        return self::HOUSE_ONLY;
    }

    /** The house companies' defaults of those rules (the staff tool's own): key => text. @return array<string, string> */
    public static function houseDefaults(): array
    {
        $r = [];
        foreach (self::HOUSE_ONLY as $k) $r[$k] = self::BUSINESS[$k][2];

        return $r;
    }

    /** The rules this company must type itself (no house defaults): key => true. @return array<string, true> */
    public static function needed(?string $co = null): array
    {
        return self::display($co) === self::LATER ? [] : array_fill_keys(self::HOUSE_ONLY, true);
    }

    /** @return array<string, string> the choices the company may pick */
    public static function choices(?string $co = null): array
    {
        return self::display($co) === self::LATER ? self::SHOW : ['main_flow' => self::SHOW['main_flow']];
    }

    public static function defaultShow(?string $co = null): string
    {
        return self::display($co) === self::LATER ? 'loop_3' : 'main_flow';
    }

    /** The platform admin's change. @return ?string the refusal, or null when saved */
    public static function setDisplay(string $co, mixed $value): ?string
    {
        $value = is_string($value) ? mb_strtolower(trim($value)) : '';
        if (!isset(self::DISPLAYS[$value])) return 'Shipping fee: pick ' . implode(' or ', self::DISPLAYS) . '.';
        $key = self::settingKey($co);
        DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now()]
            + (DB::table('app_settings')->where('key', $key)->exists() ? [] : ['created_at' => now()]));
        self::fresh();
        self::$displays[$co] = $value;

        return null;
    }

    /** The Generate form's settings for the screen: the modes, the steps this company may pick, the variables. */
    public static function client(?string $co = null): array
    {
        $business = [];
        $needed = self::needed($co);
        // Amendment 456-4: a company without the house defaults starts those empty and must type them.
        foreach (self::BUSINESS as $k => [$label, $group, $default]) $business[] = ['key' => $k, 'label' => $label, 'group' => $group,
            'default' => isset($needed[$k]) ? '' : $default, 'required' => isset($needed[$k])];
        $details = [];
        foreach (self::DETAILS as $k => $label) $details[] = ['key' => $k, 'label' => $label];

        return ['modes' => self::MODES, 'steps' => self::SHOW, 'choices' => array_keys(self::choices($co)), 'default_show' => self::defaultShow($co),
            'business' => $business, 'details' => $details];
    }

    // ---- The form ----

    /** The errors of the offer part of a form (empty when fine). @return array<string, string> */
    public static function errors(array $form, ?string $co = null): array
    {
        $e = [];
        $mode = self::str($form, 'price_mode');
        if (!isset(self::MODES[$mode])) return ['price_mode' => 'Pick a price mode: Current Setup, Flexible Offer or Pure Selling.'];
        $o = is_array($form[$mode] ?? null) ? $form[$mode] : [];
        if ($mode === 'current') {
            if (self::amount($o['per_piece'] ?? null) === null) $e['per_piece'] = 'Type the price per piece (0 or more).';
            if (self::whole($o['min_qty'] ?? null) === null) $e['min_qty'] = 'Type the minimum quantity: a whole number of at least 1.';
            if (self::amount($o['shipping_fee'] ?? null) === null) $e['shipping_fee'] = 'Type the shipping fee (0 or more).';
        } elseif ($mode === 'flexible') {
            // The tool's own message (flexibleReady).
            if (self::amount($o['item_price'] ?? null) === null || self::amount($o['shipping_fee'] ?? null) === null || self::whole($o['quantity'] ?? null) === null) {
                $e['flexible'] = 'Enter item price and shipping fee (0 or higher), and a whole quantity of at least 1.';
            }
        } else {
            // Amendment 456-7 (1, 2): the promo price is an amount (the offer and the selling line have their own fields),
            // and the quantity per order its own field (none typed: 1).
            if ((self::pureAmount($o['promo_price'] ?? null) ?? 0) <= 0) $e['promo_price'] = 'Type the promo price as an amount, e.g. 299 or ₱1,299 (what the customer pays; the offer goes in its own field).';
            if (self::str($o, 'quantity') !== '' && self::whole($o['quantity'] ?? null) === null) $e['quantity'] = 'Type the quantity per order: a whole number of at least 1.';
        }
        // Amendment 456-4: the rules this company has no default for (every template uses them).
        $given = is_array($form['vars'] ?? null) ? $form['vars'] : [];
        foreach (self::needed($co) as $k => $_) {
            if (!is_scalar($given[$k] ?? null) || trim((string) $given[$k]) === '') $e['vars.' . $k] = 'Fill in ' . self::BUSINESS[$k][0] . ': this company has no default for it.';
        }
        $show = self::str($form, 'shipping_show');
        if ($show !== '' && !isset(self::SHOW[$show])) $e['shipping_show'] = 'Pick where the shipping fee first shows.';
        elseif ($show !== '' && !isset(self::choices($co)[$show])) $e['shipping_show'] = 'This company shows the shipping fee in the Main Flow: the fee cannot be held back to a later step.';

        return $e;
    }

    /**
     * The offer of a valid form: its mode, where the fee shows, the tool's variables (values()), its basics
     * (deriveExcelBasics()) and the Price and Quantity fields.
     * @return array{mode: string, show: string, vars: array<string, string>, basics: array<string, mixed>, price: string, quantity: string}
     */
    public static function of(array $form, ?string $co = null): array
    {
        $mode = self::str($form, 'price_mode');
        $show = self::str($form, 'shipping_show') ?: self::defaultShow($co);
        $o = is_array($form[$mode] ?? null) ? $form[$mode] : [];
        $v = self::inputs($form, $co);
        if ($mode === 'current') {
            $pp = (float) self::amount($o['per_piece'] ?? null);
            $q = (int) self::whole($o['min_qty'] ?? null);
            $ship = (float) self::amount($o['shipping_fee'] ?? null);
            $bundle = $q . ' ' . ($q === 1 ? 'pc' : 'pcs');
            $v['CF_BUNDLE'] = self::clip(self::str($o, 'offer'), 120) ?: mb_strtoupper($bundle) . ' PROMO';
            $v['BUNDLE_QTY'] = $bundle;
            $v['Quantity'] = (string) $q;
            $v['LowerPrice'] = self::peso($pp);
            $v['PRICE_PER_PIECE'] = self::peso($pp);
            $v['F_PRICING'] = self::peso($pp * $q);
            $v['PRICING'] = self::peso($pp * $q) . ' for ' . $bundle;
            $v['Upload_Price'] = self::peso($pp * $q + $ship);
            $v['Shipping_Fee'] = 'Shipping Fee: ' . self::peso($ship);
            if ($ship == 0) self::free($v);
        } elseif ($mode === 'flexible') {
            // values() in Flexible Offer.
            $item = (float) self::amount($o['item_price'] ?? null);
            $ship = (float) self::amount($o['shipping_fee'] ?? null);
            $q = (int) self::whole($o['quantity'] ?? null);
            $bundle = $q . ' ' . ($q === 1 ? 'pc' : 'pcs');
            $v['CF_BUNDLE'] = self::clip(self::str($o, 'offer'), 120) ?: mb_strtoupper($bundle) . ' PROMO';
            $v['BUNDLE_QTY'] = $bundle;
            $v['Quantity'] = (string) $q;
            $v['PRICING'] = self::peso($item);
            $v['F_PRICING'] = self::peso($item);
            $v['Upload_Price'] = self::peso($item + $ship);
            $v['Shipping_Fee'] = 'Shipping Fee: ' . self::peso($ship);
            $v['LowerPrice'] = '';
            $v['PRICE_PER_PIECE'] = '';
            if ($ship == 0) self::free($v);
        } else {
            // values() in Pure Selling (pureConfig()).
            $offer = self::clip(self::str($o, 'offer'), 120);
            $price = self::peso((float) self::pureAmount($o['promo_price'] ?? null));
            $bundle = self::clip(self::str($o, 'bundle'), 120);
            $perPiece = self::clip(self::str($o, 'per_piece'), 40);
            $qtyRule = self::clip(self::str($o, 'qty_rule'), 500);
            $line = self::clip(self::str($o, 'selling_line'), 500)
                ?: trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_filter([$offer, $price !== '' ? 'for ' . $price : '', 'FREE SHIPPING po.']))));
            $v['CF_BUNDLE'] = $offer;
            $v['PRICING'] = $v['F_PRICING'] = $v['Upload_Price'] = $v['LowerPrice'] = $price;
            $v['BUNDLE_QTY'] = $bundle;
            $v['Quantity'] = (string) (self::whole($o['quantity'] ?? null) ?? 1);
            $v['PRICE_PER_PIECE'] = $perPiece;
            if ($qtyRule !== '') $v['PROMO_LIMITATION'] = $qtyRule;
            $v['Shipping_Fee'] = 'FREE SHIPPING';
            $v['DELIVERY_FEE_MESSAGE'] = 'FREE SHIPPING po.';
            $v['PURE_SELLING_LINE'] = $line;
            $v['PURE_QTY_RULE'] = $qtyRule !== '' ? $qtyRule : 'Available only under the ' . ($offer !== '' ? $offer : 'selected') . ' promo.';
        }
        $v += ['PURE_SELLING_LINE' => '', 'PURE_QTY_RULE' => ''];
        $b = self::basics($v, $mode, $mode === 'pure' ? ['offer' => $v['CF_BUNDLE'], 'price' => $v['PRICING'], 'per_piece' => $v['PRICE_PER_PIECE']] : []);

        return ['mode' => $mode, 'show' => $show, 'vars' => $v, 'basics' => $b,
            // The order's COD amount: what the customer pays in all; the list reads "₱198 - 2 PCS PROMO".
            'price' => $b['final_pay'] . ($v['CF_BUNDLE'] !== '' ? ' - ' . str_replace('/', '-', $v['CF_BUNDLE']) : ''),
            'quantity' => (string) $b['qty']];
    }

    /** deriveExcelBasics() of the tool. @return array<string, mixed> */
    private static function basics(array $v, string $mode, array $p): array
    {
        $pure = $mode === 'pure';
        $item = $v['Item_Name'] !== '' ? $v['Item_Name'] : 'PRODUCT';
        // Amendment 456-7 (2): Pure Selling's quantity is its own field, never a digit of the bundle's text.
        $raw = $pure ? $v['Quantity'] : ($v['BUNDLE_QTY'] ?: $v['Quantity']);
        $qty = preg_match('/\d+(?:\.\d+)?/', $raw, $m) ? $m[0] : $raw;
        $qty = $qty !== '' ? $qty : '1';
        $sub = $pure ? ($p['price'] ?: $v['F_PRICING'] ?: $v['PRICING']) : ($v['F_PRICING'] ?: $v['PRICING'] ?: $v['LowerPrice']);
        $final = $pure ? ($p['price'] ?: $sub) : ($v['Upload_Price'] ?: $sub);
        $shippingRaw = $pure ? 'FREE' : ($v['Shipping_Fee'] ?: $v['DELIVERY_FEE_MESSAGE']);
        $free = $pure || preg_match('/\bfree\b|libre/i', $shippingRaw);
        $ship = self::money($shippingRaw);
        $subN = self::money($sub);
        $finalN = self::money($final);
        if (!$free && ($ship === null || $ship == 0) && $subN !== null && $finalN !== null && $finalN > $subN) $ship = $finalN - $subN;
        $display = $free ? 'FREE' : ($ship !== null ? self::peso($ship) . ' Shipping Fee' : ($shippingRaw ?: 'Plus Express Delivery'));

        return ['item' => $item, 'qty' => $qty, 'qty_label' => $qty === '1' ? '1 PC' : $qty . ' PCS', 'promo' => $pure ? ($p['offer'] ?: $v['CF_BUNDLE']) : $v['CF_BUNDLE'],
            'promo_subtotal' => $sub, 'final_pay' => $final, 'per_piece' => $mode === 'flexible' ? '' : ($v['LowerPrice'] ?: $v['PRICE_PER_PIECE'] ?: ($p['per_piece'] ?? '')),
            'shipping' => $display, 'shipping_fee' => $free || $ship === null ? '' : self::peso($ship), 'free' => (bool) $free, 'paid' => !$free];
    }

    /** The variables of the messages (Main Flow, Main Flow 2, the forms, the follow-ups). @return array<string, mixed> */
    public static function messageVars(array $offer, array $form): array
    {
        $b = $offer['basics'];

        return $b + [
            // Amendment 456-4 (3): the Loop 3 Form's name and order details are the flow's own placeholders, filled when
            // the message is sent (as before 456); they stay as written.
            'first_name' => '{{first_name}}', 'CXD' => '{{CXD}}',
            'regular_price' => self::clip(self::str($form, 'regular_price'), 40),
            // Amendment 456-4 (5): the Main Flow's "% OFF" and crossed-out price only for a real discount, its percent from
            // the regular price and the offer's own (was the tool's fixed "70% OFF", shown even without a regular price).
            'discount' => self::discount(self::str($form, 'regular_price'), (string) $b['promo_subtotal']),
            // Amendments 456-1..3: the amount next to the price at once, only when the fee shows from the Main Flow.
            'fee_shown' => $b['paid'] && $b['shipping_fee'] !== '' && $offer['show'] === 'main_flow'];
    }

    /**
     * The variables of prompt N (1..3): the tool's values, with the fee stated from the chosen step on. Before it, the
     * Delivery fee message stands for the fee (Loop 1's price answers) and for Shipping_Fee (Loop 2's).
     * @return array<string, string>
     */
    public static function promptVars(array $offer, int $n): array
    {
        $v = $offer['vars'];
        $b = $offer['basics'];
        if ($b['paid'] && $b['shipping_fee'] !== '') {
            $states = $n >= self::STEP[$offer['show']];
            if ($states) $v['DELIVERY_FEE_MESSAGE'] = 'Plus ' . $b['shipping_fee'] . ' shipping fee po.';
            elseif ($n < 3) $v['Shipping_Fee'] = $v['DELIVERY_FEE_MESSAGE'];
        }
        $out = [];
        foreach (GenerateTemplates::loopKeys('prompt_' . $n) as $k) {
            $x = GenerateRoles::clean((string) ($v[$k] ?? ''));
            // Only the product details may run over lines: a name, price or rule cannot add a line of its own to the prompt.
            $out[$k] = isset(self::DETAILS[$k]) ? $x : trim((string) preg_replace('/\s+/u', ' ', $x));
        }
        // Amendment 456-4 (2): Loop 1's discount answer promises the raffle entry only when the company's own reward reply
        // has a raffle (the house text, as written, for Likha and Incepxion).
        if (array_key_exists('RAFFLE_ENTRY_POINT', $out)) $out['RAFFLE_ENTRY_POINT'] = preg_match('/raffle/i', (string) ($v['LOYALTY_REWARD_RESPONSE'] ?? '')) ? ' and raffle entry' : '';

        return $out;
    }

    /**
     * Amendment 456-5: the percent off of a regular price, the real one rounded to the nearest 10 (an exact 5 rounds
     * up: 39 and 41 → 40, 25 → 30), or '' when the regular price is not above the offer's or the rounded value is under 10.
     * The real percent is rounded as it is, not first to a whole number (24.6 → 20).
     */
    public static function discount(string $regular, string $price): string
    {
        $r = self::money($regular);
        $p = self::money($price);
        if ($r === null || $p === null || $p <= 0 || $r <= $p) return '';
        $off = (int) round(round((1 - $p / $r) * 100, 6) / 10, 0, PHP_ROUND_HALF_UP) * 10;

        return $off >= 10 ? (string) $off : '';
    }

    /**
     * Prompt N (1..3) of an offer: the house text with only its variables replaced. Amendment 456-4 (4): the tool's
     * Shipping_Fee carries its own label ("Shipping Fee: ₱80"); where the text already has the label before it, the label
     * shows once.
     */
    public static function prompt(array $offer, int $n): string
    {
        $vars = self::promptVars($offer, $n);
        $map = [];
        foreach ($vars as $k => $v) $map['{{' . $k . '}}'] = (string) $v;
        if (isset($vars['Shipping_Fee'])) $map['Shipping Fee: {{Shipping_Fee}}'] = 'Shipping Fee: ' . preg_replace('/^\s*shipping fee\s*:\s*/iu', '', (string) $vars['Shipping_Fee']);

        // strtr takes the longest key first: the labelled one before the bare variable.
        return strtr(GenerateTemplates::prompt('prompt_' . $n, $offer['mode']), $map);
    }

    /** The form's own variables: the product, the details and the business rules (defaults where empty). @return array<string, string> */
    public static function inputs(array $form, ?string $co = null): array
    {
        $needed = self::needed($co);
        $given = is_array($form['vars'] ?? null) ? $form['vars'] : [];
        $v = ['Item_Name' => self::clip(self::str($form, 'product_name'), 120)];
        foreach (self::DETAILS as $k => $_) $v[$k] = self::clip(is_scalar($given[$k] ?? null) ? (string) $given[$k] : '', self::MAX_VAR);
        // The page's selling points stand for the benefits when none are typed.
        if ($v['PRODUCT_BENEFITS'] === '') $v['PRODUCT_BENEFITS'] = self::clip(self::str($form, 'selling_points'), self::MAX_VAR);
        foreach (self::BUSINESS as $k => [, , $default]) {
            $x = is_scalar($given[$k] ?? null) ? trim((string) $given[$k]) : '';
            $v[$k] = self::clip($x !== '' || isset($needed[$k]) ? $x : $default, self::MAX_VAR);
        }

        return $v;
    }

    // ---- Helpers (the tool's peso() and moneyNumber()) ----

    /** ₱ with thousands commas and at most two decimals, no trailing zeros ("₱1,999.5"). */
    public static function peso(float $n): string
    {
        $s = number_format(round($n, 2), 2, '.', ',');

        return '₱' . (str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s);
    }

    public static function money(string $x): ?float
    {
        return preg_match('/-?\d+(?:\.\d+)?/', str_replace(',', '', $x), $m) ? (float) $m[0] : null;
    }

    private static function amount(mixed $v): ?float
    {
        $s = is_scalar($v) ? trim(str_replace([',', '₱'], '', (string) $v)) : '';
        if ($s === '' || !is_numeric($s) || (float) $s < 0) return null;

        return (float) $s;
    }

    /**
     * Amendment 456-7 (5): a shipping fee of 0 is free shipping: the free layouts and wording, never "+ ₱0". The
     * basics read "FREE" as free (as Pure Selling's).
     */
    private static function free(array &$v): void
    {
        $v['Shipping_Fee'] = 'FREE SHIPPING';
        $v['DELIVERY_FEE_MESSAGE'] = 'FREE SHIPPING po.';
    }

    /** Amendment 456-7 (1): Pure Selling's promo price: digits with an optional ₱ and thousands commas (and cents), else null. */
    private static function pureAmount(mixed $v): ?float
    {
        $s = is_scalar($v) ? (string) preg_replace('/\s+/u', '', (string) $v) : '';
        if (!preg_match('/^₱?(\d{1,3}(?:,\d{3})+|\d+)(\.\d{1,2})?$/u', $s, $m)) return null;

        return (float) (str_replace(',', '', $m[1]) . ($m[2] ?? ''));
    }

    /**
     * Amendment 456-7 (3): whether a text written before the fee's step (the AI's comment replies, private message and
     * own fields) states the fee or a total with it, when the fee is held back past the Main Flow. Read: every amount
     * after ₱, P or PHP; the total with the fee as a bare number; the fee as a bare number next to a shipping word.
     */
    public static function leaksFee(string $text, array $offer): bool
    {
        $b = $offer['basics'];
        if (!$b['paid'] || $b['shipping_fee'] === '' || $offer['show'] === 'main_flow') return false;
        $fee = self::money((string) $b['shipping_fee']);
        $total = self::money((string) $b['final_pay']);
        $num = fn (string $x) => (float) str_replace(',', '', $x);
        $is = fn (float $x) => ($fee !== null && abs($x - $fee) < 0.005) || ($total !== null && abs($x - $total) < 0.005);
        $amount = '(\d[\d,]*(?:\.\d+)?)';
        preg_match_all('/(?:₱|\bphp\.?|\bp\.?(?=\s?\d))\s*' . $amount . '/iu', $text, $m);
        foreach ($m[1] as $x) if ($is($num($x))) return true;
        // The total with the fee, bare.
        preg_match_all('/(?<![\d.,])' . $amount . '(?![\d,%])/u', $text, $m);
        foreach ($m[1] as $x) if ($total !== null && abs($num($x) - $total) < 0.005) return true;
        // The fee, bare, next to a shipping word.
        $ship = '(?:shipping|\bsf\b|delivery|padala|delivery\s+fee)';
        if (preg_match_all('/' . $ship . '[^\d\n]{0,25}' . $amount . '|' . $amount . '\s*(?:pesos?\s*)?' . $ship . '/iu', $text, $m)) {
            foreach ([...$m[1], ...$m[2]] as $x) if ($x !== '' && $fee !== null && abs($num($x) - $fee) < 0.005) return true;
        }

        return false;
    }

    private static function whole(mixed $v): ?int
    {
        $s = is_scalar($v) ? trim((string) $v) : '';

        return ctype_digit($s) && (int) $s >= 1 && (int) $s <= 100000 ? (int) $s : null;
    }

    private static function str(array $a, string $k): string
    {
        return is_scalar($a[$k] ?? null) ? trim(str_replace("\r\n", "\n", (string) $a[$k])) : '';
    }

    private static function clip(string $v, int $max): string
    {
        return mb_substr(trim($v), 0, $max);
    }
}
