<?php

defined('ABSPATH') || exit;

use FluentForm\App\Modules\Payments\PaymentHelper;

/**
 * The payment method's settings, as Fluent Forms keeps a payment method's:
 * one option, `fluentform_payment_settings_orboni`, an array saved by
 * Fluent Forms' own screen (Fluent Forms → Global Settings → Payment
 * Settings → Payment Methods → Crypto (Orboni)) through its AJAX route and
 * nonce, after {@see Orboni_FF_Method::validate()} and
 * {@see Orboni_FF_Method::sanitize()}.
 */
class Orboni_FF_Settings
{
    /** The method's key in Fluent Forms: its settings, its entries' and transactions' `payment_method`. */
    public const ID = 'orboni';

    /** Fluent Forms' option for the method's settings. */
    public const OPTION = 'fluentform_payment_settings_orboni';

    /**
     * The currencies Orboni takes a price in, and the decimals of each one's
     * smallest unit (ISO 4217): Orboni turns a price into dollars at the
     * rate of the day, the ECB's or the market's.
     */
    public const CURRENCIES = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** Orboni's least payment is worth $1: checked here on a dollar form, by Orboni in any other. */
    public const MIN_CENTS = 100;

    public const SECRET_KEY = '/^sk_(live|test)_[A-Za-z0-9]+$/';

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    /** What the settings screen is given in place of a saved key or secret: they never go back to the browser. */
    public const MASK = 'ORBONI_SAVED_KEY';

    /** @return array<string, string> the saved settings, each a string */
    public static function all()
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $settings = [];
        foreach (['is_active' => 'no', 'secret_key' => '', 'webhook_secret' => '', 'debug' => 'no'] as $field => $default) {
            $value = $saved[$field] ?? $default;
            $settings[$field] = is_scalar($value) ? trim((string) $value, " \t\n\r\0\x0B") : $default;
        }

        return $settings;
    }

    private static function option($field)
    {
        return self::all()[$field] ?? '';
    }

    /** The saved secret key, or '' while it is missing or not one. */
    public static function secret_key()
    {
        $key = self::saved_secret_key();

        return preg_match(self::SECRET_KEY, $key) === 1 ? $key : '';
    }

    /** What was saved as the secret key, valid or not: the settings screen names a wrong one. */
    public static function saved_secret_key()
    {
        return self::option('secret_key');
    }

    public static function webhook_secret()
    {
        $secret = self::saved_webhook_secret();

        return preg_match(self::WEBHOOK_SECRET, $secret) === 1 ? $secret : '';
    }

    public static function saved_webhook_secret()
    {
        return self::option('webhook_secret');
    }

    /** The method's "Debug log" box. */
    public static function debug()
    {
        return self::option('debug') === 'yes';
    }

    /** Its "Status" box. */
    public static function is_active()
    {
        return self::option('is_active') === 'yes';
    }

    public static function is_test_key()
    {
        return strpos(self::secret_key(), 'sk_test_') === 0;
    }

    /** Switched on with a well-formed key: only then is crypto among a form's payment methods. */
    public static function is_ready()
    {
        return self::is_active() && self::secret_key() !== '';
    }

    public static function supports_currency($currency)
    {
        return isset(self::CURRENCIES[strtoupper((string) $currency)]);
    }

    public static function decimals($currency)
    {
        return self::CURRENCIES[strtoupper((string) $currency)] ?? 2;
    }

    /**
     * Fluent Forms' amount (always hundredths of the currency, even for yen)
     * in the currency's smallest unit, as Orboni takes it: 1250 for 12.50
     * EUR, 1500 for 1500 JPY.
     */
    public static function minor($hundredths, $currency)
    {
        return (int) round(((float) $hundredths) / 100 * (10 ** self::decimals($currency)));
    }

    /** "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen. */
    public static function format_minor($amount, $currency)
    {
        $decimals = self::decimals($currency);

        return number_format(((int) $amount) / (10 ** $decimals), $decimals, '.', '').' '.strtoupper((string) $currency);
    }

    /** The currency a form's prices are in: its own payment settings', or the site's. */
    public static function form_currency($form_id)
    {
        $settings = PaymentHelper::getFormSettings((int) $form_id, 'public');

        return strtoupper((string) ($settings['currency'] ?? ''));
    }

    /** The currency of Fluent Forms' own payment settings, which a form uses unless it sets its own. */
    public static function site_currency()
    {
        $settings = PaymentHelper::getPaymentSettings();

        return strtoupper((string) ($settings['currency'] ?? ''));
    }

    /**
     * This site among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two sites' entry 42 never meet. The
     * home address as saved, not `home_url()`, which a language plugin
     * (WPML's or Polylang's language folders) or a request over https
     * changes from one request to the next: a page made in the payer's
     * request would read as another site's in the webhook's.
     */
    public static function site_key()
    {
        return substr(hash('sha256', untrailingslashit((string) get_option('home'))), 0, 12);
    }

    /**
     * The marker 1.0.0 put on its pages: a hash of `home_url()` as this
     * request has it. Still taken as this site's, so a page open, or with
     * money on its way, when the plugin was updated is never left behind.
     */
    public static function legacy_site_key()
    {
        return substr(hash('sha256', (string) home_url()), 0, 12);
    }

    /** Whether a session's site marker is this site's: the one made now, or 1.0.0's. */
    public static function is_site($marker)
    {
        $marker = is_string($marker) ? $marker : '';

        return $marker !== '' && ($marker === self::site_key() || $marker === self::legacy_site_key());
    }

    /** The method's settings screen. */
    public static function settings_url()
    {
        return admin_url('admin.php?page=fluent_forms_settings#payments/payment_methods');
    }
}
