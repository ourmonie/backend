<?php

namespace App\Services\Gateways;

use App\Models\Setting;

/**
 * Reads gateway configuration out of the settings table.
 *
 * Every gateway carries two complete key sets - test and live - plus its own
 * switch. `mode` decides which pair is used; `enabled` decides whether the
 * gateway may be used at all. Both are edited from the Payments screen, so a
 * code or .env change is never needed to go from sandbox to production.
 *
 * Secrets never leave this class in a response body: AdminPaymentGateway
 * reports only whether a key is present and its last four characters.
 */
class GatewayConfig
{
    public const PAYSTACK = 'paystack';

    public const FLUTTERWAVE = 'flutterwave';

    public const MONNIFY = 'monnify';

    /** Collections rails, in the order one becomes the active rail. */
    public const GATEWAYS = [self::PAYSTACK, self::FLUTTERWAVE, self::MONNIFY];

    /**
     * Rails that can also push money out to a bank account. Monnify is a
     * collections-only integration here, so a withdrawal is never routed to
     * it - the payout side picks from this list instead of from GATEWAYS.
     */
    public const PAYOUT_GATEWAYS = [self::PAYSTACK, self::FLUTTERWAVE];

    public const MODES = ['test', 'live'];

    /** Setting that pins the funding rail instead of taking the first ready one. */
    public const RAIL_SETTING = 'payment.default_rail';

    /** `auto` means: first enabled rail with a saved key, in GATEWAYS order. */
    public const RAIL_AUTO = 'auto';

    public static function exists(string $gateway): bool
    {
        return in_array($gateway, self::GATEWAYS, true);
    }

    public static function label(string $gateway): string
    {
        return match ($gateway) {
            self::PAYSTACK => 'Paystack',
            self::FLUTTERWAVE => 'Flutterwave',
            self::MONNIFY => 'Monnify',
            default => ucfirst($gateway),
        };
    }

    /** True when the rail can carry an outbound payout. */
    public static function supportsPayout(string $gateway): bool
    {
        return in_array($gateway, self::PAYOUT_GATEWAYS, true);
    }

    public static function enabled(string $gateway): bool
    {
        return (bool) Setting::getValue($gateway.'.enabled', false);
    }

    /** 'test' | 'live' */
    public static function mode(string $gateway): string
    {
        $mode = (string) Setting::getValue($gateway.'.mode', 'test');

        return in_array($mode, self::MODES, true) ? $mode : 'test';
    }

    public static function secretKey(string $gateway, ?string $mode = null): ?string
    {
        return self::value($gateway, 'secret_key', $mode);
    }

    public static function publicKey(string $gateway, ?string $mode = null): ?string
    {
        return self::value($gateway, 'public_key', $mode);
    }

    /**
     * Monnify authenticates with an API key *and* a secret key rather than a
     * public/secret pair, so the second credential lives under its own name.
     */
    public static function apiKey(string $gateway, ?string $mode = null): ?string
    {
        return self::value($gateway, 'api_key', $mode);
    }

    /**
     * Any per-environment value, e.g. a contract code or a webhook secret.
     *
     * The key shape is `{gateway}.{mode}_{suffix}` - the same shape the
     * settings table declares - so a credential added later is readable here
     * without touching this class.
     */
    public static function value(string $gateway, string $suffix, ?string $mode = null): ?string
    {
        $value = trim((string) Setting::getValue(
            $gateway.'.'.($mode ?? self::mode($gateway)).'_'.$suffix,
            ''
        ));

        return $value === '' ? null : $value;
    }

    /**
     * The key webhooks are signed with. Providers allow a dedicated webhook
     * secret; when it is not set the signing key is the secret key itself,
     * which is what the dashboard documents. Monnify has no dedicated webhook
     * secret at all - its `monnify-signature` header is keyed with the secret
     * key, and no override setting exists for it.
     */
    public static function webhookSecret(string $gateway, ?string $mode = null): ?string
    {
        $mode = $mode ?? self::mode($gateway);
        $suffix = $gateway === self::FLUTTERWAVE ? 'webhook_hash' : 'webhook_secret';

        $value = self::value($gateway, $suffix, $mode);

        return $value ?? self::secretKey($gateway, $mode);
    }

    /** True when the active environment has every credential it needs. */
    public static function ready(string $gateway): bool
    {
        foreach (self::requiredSuffixes($gateway) as $suffix) {
            if (self::value($gateway, $suffix) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Credentials a rail cannot sign a request without. Paystack and
     * Flutterwave need only the secret key of the selected environment;
     * Monnify additionally needs the API key it pairs with and the contract
     * code reserved accounts are issued under.
     *
     * @return array<int, string>
     */
    private static function requiredSuffixes(string $gateway): array
    {
        return match ($gateway) {
            self::MONNIFY => ['api_key', 'secret_key', 'contract_code'],
            default => ['secret_key'],
        };
    }

    /* ---------------------------------------------------------------------- */
    /* Status surface for the admin Payments screen */
    /* ---------------------------------------------------------------------- */

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function status(): array
    {
        $active = self::activeGateway();

        return array_map(function (string $gateway) use ($active) {
            $enabled = self::enabled($gateway);
            $mode = self::mode($gateway);

            return [
                'gateway' => $gateway,
                'label' => self::label($gateway),
                'enabled' => $enabled,
                'mode' => $mode,
                'ready' => self::ready($gateway),
                // Which rail is issuing accounts right now, not merely which
                // ones are switched on - the switch alone does not move money.
                'active' => $active === $gateway,
                'supports_payout' => self::supportsPayout($gateway),
                'keys' => [
                    'test' => [
                        'public_key' => self::mask(self::publicKey($gateway, 'test')),
                        'api_key' => self::mask(self::apiKey($gateway, 'test')),
                        'secret_key' => self::mask(self::secretKey($gateway, 'test')),
                        'webhook_secret' => self::mask(self::dedicatedWebhookSecret($gateway, 'test')),
                        'configured' => self::configuredFor($gateway, 'test'),
                    ],
                    'live' => [
                        'public_key' => self::mask(self::publicKey($gateway, 'live')),
                        'api_key' => self::mask(self::apiKey($gateway, 'live')),
                        'secret_key' => self::mask(self::secretKey($gateway, 'live')),
                        'webhook_secret' => self::mask(self::dedicatedWebhookSecret($gateway, 'live')),
                        'configured' => self::configuredFor($gateway, 'live'),
                    ],
                ],
            ];
        }, self::GATEWAYS);
    }

    /**
     * The rail a member's virtual account is issued on, or null when none is
     * ready.
     *
     * `payment.default_rail` pins one explicitly so a rail that has just been
     * configured can be exercised without first switching the incumbent off;
     * `auto` keeps the historical behaviour of taking the first rail that is
     * both enabled and fully keyed, in GATEWAYS order.
     */
    public static function activeGateway(): ?string
    {
        $preferred = (string) Setting::getValue(self::RAIL_SETTING, self::RAIL_AUTO);

        if (in_array($preferred, self::GATEWAYS, true)) {
            return self::enabled($preferred) && self::ready($preferred) ? $preferred : null;
        }

        foreach (self::GATEWAYS as $gateway) {
            if (self::enabled($gateway) && self::ready($gateway)) {
                return $gateway;
            }
        }

        return null;
    }

    /**
     * The rail that carries money back out to a member's bank.
     *
     * Deliberately independent of the funding rail: Monnify can collect but
     * cannot pay out, so an operator may collect on Monnify while withdrawals
     * continue on Paystack or Flutterwave. Null means no payout-capable rail
     * is ready, which is what the withdrawal screen reports.
     */
    public static function payoutGateway(): ?string
    {
        foreach (self::PAYOUT_GATEWAYS as $gateway) {
            if (self::enabled($gateway) && self::ready($gateway)) {
                return $gateway;
            }
        }

        return null;
    }

    /* ---------------------------------------------------------------------- */

    /** True when the given environment holds every credential it declares. */
    private static function configuredFor(string $gateway, string $mode): bool
    {
        foreach (self::requiredSuffixes($gateway) as $suffix) {
            if (self::value($gateway, $suffix, $mode) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The dedicated webhook credential only - unlike webhookSecret() this
     * never falls back to the signing key, so the dashboard can show whether
     * a provider-specific secret has actually been saved.
     */
    private static function dedicatedWebhookSecret(string $gateway, string $mode): ?string
    {
        return self::value($gateway, $gateway === self::FLUTTERWAVE ? 'webhook_hash' : 'webhook_secret', $mode);
    }

    /**
     * sk_live_1234…9876 -> sk_live_…9876. Enough for an admin to recognise
     * which key is saved without the value ever reaching the browser.
     */
    private static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (strlen($value) <= 8) {
            return str_repeat('•', strlen($value));
        }

        return substr($value, 0, 7).'…'.substr($value, -4);
    }
}
