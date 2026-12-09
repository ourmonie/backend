<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Arr;

/**
 * The catalogue of page copy and artwork a non-technical administrator can
 * edit from the dashboard.
 *
 * It exists for one reason: seeding. Every field is written into the
 * `settings` table once, carrying its own section, control kind, label and
 * description, and from then on the database is the single source of truth.
 * The controllers read the table, never this class - so a field added by a
 * later migration appears in the dashboard without a code change, and a
 * field removed from here cannot reappear behind the admin's back.
 *
 * Nothing here is a business rule. Every default is the copy the product
 * ships with, and every one of them is meant to be overwritten.
 */
final class ContentFields
{
    /**
     * Dashboard sections, in the order they are presented.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const SECTIONS = [
        'brand' => ['Brand & images', 'Logos, artwork and the icon shown in the browser tab.'],
        'seo' => ['Page title & search listing', 'What the browser tab and search results display.'],
        'auth' => ['Sign-in message', 'The message shown beside the sign in and registration forms.'],
        'login' => ['Sign-in page', 'Heading, links and footer on the sign-in screen.'],
        'register' => ['Registration page', 'Heading, introduction and footer on the join screen.'],
        'dashboard' => ['Dashboard', 'Greeting and the promotion strip members see first.'],
        'public' => ['Public pages', 'Navigation tagline, install prompt and the not-found screen.'],
    ];

    /**
     * @var list<array{
     *     key: string,
     *     section: string,
     *     kind: string,
     *     type: string,
     *     label: string,
     *     description: string,
     *     default: string
     * }>
     */
    public const FIELDS = [
        /* ------------------------------ Brand ------------------------------- */
        [
            'key' => 'brand_logo',
            'section' => 'brand',
            'kind' => 'image',
            'type' => 'string',
            'label' => 'Application logo',
            'description' => 'Shown in the header, sidebar, sign-in screen and app. Square artwork works best.',
            'default' => '',
        ],
        [
            'key' => 'brand_favicon',
            'section' => 'brand',
            'kind' => 'image',
            'type' => 'string',
            'label' => 'Browser tab icon',
            'description' => 'The small icon in the browser tab. Square, at least 64 x 64 pixels.',
            'default' => '',
        ],
        [
            'key' => 'auth_image',
            'section' => 'brand',
            'kind' => 'image',
            'type' => 'string',
            'label' => 'Sign-in artwork',
            'description' => 'Photograph behind the message on the sign in and registration screens.',
            'default' => '',
        ],
        [
            'key' => 'promo_image',
            'section' => 'brand',
            'kind' => 'image',
            'type' => 'string',
            'label' => 'Dashboard promotion image',
            'description' => 'Artwork on the promotion strip at the top of the dashboard.',
            'default' => '',
        ],
        [
            'key' => 'og_image',
            'section' => 'brand',
            'kind' => 'image',
            'type' => 'string',
            'label' => 'Social share image',
            'description' => 'Image shown when the site is shared on WhatsApp, X or Facebook.',
            'default' => '',
        ],

        /* -------------------------------- SEO ------------------------------ */
        [
            'key' => 'site_title',
            'section' => 'seo',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Page title',
            'description' => 'Shown in the browser tab and search results. Keep it under 60 characters.',
            'default' => 'OurMonie · Save, Grow, Together',
        ],
        [
            'key' => 'meta_description',
            'section' => 'seo',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Search description',
            'description' => 'The summary search engines show under the title. Keep it under 160 characters.',
            'default' => 'OurMonie is a digital cooperative savings platform for structured saving, growth and shared prosperity.',
        ],

        /* --------------------------- Sign-in message ------------------------ */
        [
            'key' => 'auth_headline',
            'section' => 'auth',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Headline',
            'description' => 'The large line on the brand panel beside the form.',
            'default' => 'Every member. Every naira. Accounted for.',
        ],
        [
            'key' => 'auth_support',
            'section' => 'auth',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Supporting message',
            'description' => 'The paragraph under the headline.',
            'default' => 'A digital cooperative, not a bank. Members save together, share what the cooperative earns, and keep a live record of every naira from the first deposit.',
        ],
        [
            'key' => 'auth_points',
            'section' => 'auth',
            'kind' => 'list',
            'type' => 'json',
            'label' => 'Three key points',
            'description' => 'One short line per row, shown along the bottom of the brand panel.',
            'default' => '["Earn a share of the cooperative","Save together, grow together","See every naira, any time"]',
        ],
        [
            'key' => 'auth_copyright',
            'section' => 'auth',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Panel footer',
            'description' => 'Small line at the bottom of the brand panel. Use {year} for the current year.',
            'default' => '© {year} OurMonie',
        ],

        /* ----------------------------- Sign-in ------------------------------ */
        [
            'key' => 'login_title',
            'section' => 'login',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Page heading',
            'description' => 'The heading above the sign-in form.',
            'default' => 'Sign in',
        ],
        [
            'key' => 'login_join_label',
            'section' => 'login',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Join link',
            'description' => 'Link at the top right that takes a visitor to registration.',
            'default' => 'Join the Cooperative',
        ],
        [
            'key' => 'login_footer',
            'section' => 'login',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Footer',
            'description' => 'Shown under the form. Use {year} for the current year.',
            'default' => '© {year} OurMonie Cooperative. All rights reserved.',
        ],
        [
            'key' => 'login_notice',
            'section' => 'login',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Google sign-in notice',
            'description' => 'Shown under the Google button, explaining the referral requirement.',
            'default' => 'If you are joining OurMonie, a valid referral code from an existing member is required before your membership can be accepted. Existing members sign in as usual.',
        ],

        /* ---------------------------- Registration -------------------------- */
        [
            'key' => 'register_title',
            'section' => 'register',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Page heading',
            'description' => 'The heading above the registration form.',
            'default' => 'Join OurMonie Digital Cooperative',
        ],
        [
            'key' => 'register_signin_label',
            'section' => 'register',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Sign-in link',
            'description' => 'Link at the top right that takes an applicant to sign in.',
            'default' => 'Sign in',
        ],
        [
            'key' => 'register_intro',
            'section' => 'register',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Referral introduction',
            'description' => 'Shown above the referral code field before the form opens.',
            'default' => 'Membership opens with a referral. Enter the code from the member who invited you.',
        ],
        [
            'key' => 'register_footer',
            'section' => 'register',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Footer',
            'description' => 'Shown under the registration form.',
            'default' => "By applying to join you agree to OurMonie's Terms of Service and Privacy Policy.",
        ],
        [
            'key' => 'register_cta',
            'section' => 'register',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Submit button',
            'description' => 'The button that submits the membership application.',
            'default' => 'Become a Member',
        ],
        [
            'key' => 'register_continue_cta',
            'section' => 'register',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Referral continue button',
            'description' => 'The button that validates a referral code and opens the form.',
            'default' => 'Continue',
        ],

        /* ----------------------------- Dashboard ---------------------------- */
        [
            'key' => 'greeting_morning',
            'section' => 'dashboard',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Morning greeting',
            'description' => 'Shown before 12:00.',
            'default' => 'Good morning',
        ],
        [
            'key' => 'greeting_afternoon',
            'section' => 'dashboard',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Afternoon greeting',
            'description' => 'Shown between 12:00 and 17:00.',
            'default' => 'Good afternoon',
        ],
        [
            'key' => 'greeting_evening',
            'section' => 'dashboard',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Evening greeting',
            'description' => 'Shown from 17:00.',
            'default' => 'Good evening',
        ],
        [
            'key' => 'dashboard_welcome',
            'section' => 'dashboard',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Welcome heading',
            'description' => 'The main dashboard heading. Use {name} for the member’s first name.',
            'default' => 'Welcome back, {name}!',
        ],
        [
            'key' => 'promo_title',
            'section' => 'dashboard',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Promotion headline',
            'description' => 'Headline on the dashboard promotion strip.',
            'default' => 'Save today for a brighter tomorrow.',
        ],
        [
            'key' => 'promo_body',
            'section' => 'dashboard',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Promotion message',
            'description' => 'The line under the promotion headline.',
            'default' => 'Build your goals with OurMonie.',
        ],
        [
            'key' => 'promo_cta',
            'section' => 'dashboard',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Promotion link text',
            'description' => 'The call to action on the promotion strip.',
            'default' => 'Start saving',
        ],
        [
            'key' => 'promo_href',
            'section' => 'dashboard',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Promotion destination',
            'description' => 'Where the promotion links to. Use an in-app path such as /app/savings.',
            'default' => '/app/savings',
        ],

        /* --------------------------- Public pages --------------------------- */
        [
            'key' => 'sidebar_tagline',
            'section' => 'public',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Sidebar tagline',
            'description' => 'Small line under the wordmark in the side navigation.',
            'default' => 'Together we build a stronger financial future.',
        ],
        [
            'key' => 'sidebar_subtitle',
            'section' => 'public',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Sidebar supporting line',
            'description' => 'Second line of the card at the bottom of the side navigation.',
            'default' => 'A digital cooperative for everyone in Nigeria.',
        ],
        [
            'key' => 'install_label',
            'section' => 'public',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Install prompt',
            'description' => 'Label on the install-app prompt in the mobile menu.',
            'default' => 'Install OurMonie',
        ],
        [
            'key' => 'notfound_title',
            'section' => 'public',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Not-found heading',
            'description' => 'Heading on the page shown for an address that does not exist.',
            'default' => 'Page not found',
        ],
        [
            'key' => 'notfound_body',
            'section' => 'public',
            'kind' => 'textarea',
            'type' => 'string',
            'label' => 'Not-found message',
            'description' => 'The sentence under the not-found heading.',
            'default' => 'The page you are looking for does not exist or may have been moved.',
        ],
        [
            'key' => 'notfound_action',
            'section' => 'public',
            'kind' => 'text',
            'type' => 'string',
            'label' => 'Not-found button',
            'description' => 'Button label that returns the visitor to their dashboard.',
            'default' => 'Back to dashboard',
        ],
    ];

    /**
     * Image fields, by their URL segment. These are stored as a path on the
     * private disk rather than as copy, and are the only content keys that
     * need a byte-streaming endpoint instead of a value.
     *
     * @return list<string>
     */
    public static function imageKeys(): array
    {
        return array_values(array_map(
            fn (array $field) => $field['key'],
            array_filter(self::FIELDS, fn (array $field) => $field['kind'] === 'image')
        ));
    }

    /** Every full settings key, for a migration down() or a test assertion. */
    public static function keys(): array
    {
        return array_map(
            fn (array $field) => self::fullKey($field['key']),
            self::FIELDS
        );
    }

    /**
     * Settings keys are namespaced by group across the whole table
     * (`general.app_name`, `paystack.mode`), so content follows the same
     * rule and can never collide with a setting added later.
     */
    public static function fullKey(string $shortKey): string
    {
        return 'content.'.$shortKey;
    }

    /**
     * The live catalogue, read from the table the dashboard edits rather
     * than from the seeding spec above.
     *
     * That distinction matters: a field added by a later migration appears
     * in the editor with no code change, a field renamed in the database
     * does not silently revert to its seeded label, and a value an
     * administrator has saved is always the value that is shown. The spec
     * exists to seed; this exists to serve.
     *
     * @return list<array{
     *     key: string,
     *     full_key: string,
     *     section: string,
     *     kind: string,
     *     label: string|null,
     *     description: string|null,
     *     value: mixed
     * }>
     */
    public static function catalog(): array
    {
        $sectionOrder = array_flip(array_keys(self::SECTIONS));

        $fields = Setting::where('group', 'content')
            ->get()
            ->map(function (Setting $setting) {
                $options = is_array($setting->options) ? $setting->options : [];
                $prefix = 'content.';

                return [
                    'key' => str_starts_with($setting->key, $prefix)
                        ? substr($setting->key, strlen($prefix))
                        : $setting->key,
                    'full_key' => $setting->key,
                    'section' => (string) ($options['section'] ?? 'brand'),
                    'kind' => (string) ($options['kind'] ?? 'text'),
                    'label' => $setting->label,
                    'description' => $setting->description,
                    'value' => Setting::typecast($setting),
                    '_order' => (int) ($options['order'] ?? PHP_INT_MAX),
                ];
            })
            ->sortBy([
                fn (array $a, array $b) => ($sectionOrder[$a['section']] ?? PHP_INT_MAX)
                    <=> ($sectionOrder[$b['section']] ?? PHP_INT_MAX),
                fn (array $a, array $b) => $a['_order'] <=> $b['_order'],
            ])
            ->map(fn (array $field) => Arr::except($field, '_order'))
            ->values()
            ->all();

        return $fields;
    }

    /** Just the artwork keys, by their URL segment. */
    public static function imageKeysFromCatalog(): array
    {
        return array_values(array_map(
            fn (array $field) => $field['key'],
            array_filter(self::catalog(), fn (array $field) => $field['kind'] === 'image')
        ));
    }

    /**
     * The rows the seeding migration writes, in the shape the settings table
     * expects. Section and control kind travel in `options` so the dashboard
     * can group and render them without hardcoding a single field name.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(): array
    {
        $rows = [];

        foreach (self::FIELDS as $index => $field) {
            $rows[] = [
                'group' => 'content',
                'key' => self::fullKey($field['key']),
                'value' => $field['default'],
                'type' => $field['type'],
                'label' => $field['label'],
                'description' => $field['description'],
                'options' => [
                    'section' => $field['section'],
                    'kind' => $field['kind'],
                    'order' => $index,
                ],
                'is_public' => true,
            ];
        }

        return $rows;
    }
}
