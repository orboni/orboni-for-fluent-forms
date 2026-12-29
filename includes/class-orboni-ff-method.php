<?php

defined('ABSPATH') || exit;

use FluentForm\App\Modules\Payments\PaymentMethods\BasePaymentMethod;

/**
 * "Crypto (Orboni)" among Fluent Forms' payment methods: its settings on
 * Fluent Forms' Payment Methods screen (drawn by Fluent Forms from
 * {@see getGlobalFields()}), its place in a form's Payment Method field,
 * and the checks a form sent with it passes before Fluent Forms saves the
 * entry.
 *
 * One-time payments only: a form whose chosen plan bills again is refused,
 * and the visitor picks another method.
 */
class Orboni_FF_Method extends BasePaymentMethod
{
    public function __construct()
    {
        parent::__construct(Orboni_FF_Settings::ID);

        add_filter('fluentform/payment_method_settings_validation_'.Orboni_FF_Settings::ID, [$this, 'validate'], 10, 2);
        add_filter('fluentform/payment_method_settings_save_'.Orboni_FF_Settings::ID, [$this, 'sanitize']);
        add_filter('fluentform/available_payment_methods', [$this, 'add_to_forms']);
        add_filter('fluentform/rendering_field_data_payment_method', [$this, 'offer'], 10, 2);
        add_filter('fluentform/validate_payment_items_'.Orboni_FF_Settings::ID, [$this, 'check_items'], 10, 4);
        add_filter('fluentform/payment_method_public_name_'.Orboni_FF_Settings::ID, [$this, 'public_name']);
    }

    /** What Fluent Forms' receipts and payment lists call the method. */
    public function public_name()
    {
        return __('Crypto', 'orboni-for-fluent-forms');
    }

    /**
     * The method's fields, which Fluent Forms draws under Payment Methods →
     * Crypto (Orboni). The lines that say what keeps crypto off the forms
     * are drawn there too: Fluent Forms shows no other plugin's notices on
     * its screens.
     *
     * @return array<string, mixed>
     */
    public function getGlobalFields()
    {
        return [
            'label' => __('Crypto (Orboni)', 'orboni-for-fluent-forms'),
            'fields' => [
                [
                    'settings_key' => 'is_active',
                    'type' => 'yes-no-checkbox',
                    'label' => __('Status', 'orboni-for-fluent-forms'),
                    'checkbox_label' => __('Take crypto payments through Orboni', 'orboni-for-fluent-forms'),
                ],
                [
                    'type' => 'html',
                    'html' => $this->status_html(),
                ],
                [
                    'settings_key' => 'secret_key',
                    'type' => 'input-text',
                    'data_type' => 'password',
                    'label' => __('Secret key', 'orboni-for-fluent-forms'),
                    'placeholder' => 'sk_live_… / sk_test_…',
                    'inline_help' => esc_html__('In the Orboni dashboard, Developers → API keys. A test key (sk_test_…) makes test payments only.', 'orboni-for-fluent-forms'),
                ],
                [
                    'settings_key' => 'webhook_secret',
                    'type' => 'input-text',
                    'data_type' => 'password',
                    'label' => __('Webhook signing secret', 'orboni-for-fluent-forms'),
                    'placeholder' => 'whsec_…',
                    'inline_help' => esc_html__('In the Orboni dashboard, Developers → Webhooks: add an endpoint at this address, then paste its signing secret here:', 'orboni-for-fluent-forms')
                        .' <code>'.esc_html(Orboni_FF_Webhook::url()).'</code><br>'
                        .esc_html__('Entries are marked paid without it too, when the payer comes back from the payment page or at the next scheduled check, which can be hours later; with it, at once.', 'orboni-for-fluent-forms'),
                ],
                [
                    'settings_key' => 'debug',
                    'type' => 'yes-no-checkbox',
                    'label' => __('Debug log', 'orboni-for-fluent-forms'),
                    'checkbox_label' => __('Write requests and webhooks to the site\'s PHP error log. Errors are written either way; keys never.', 'orboni-for-fluent-forms'),
                ],
                [
                    'type' => 'html',
                    'html' => '<p>'.esc_html__('Then add a Payment Method field to a form with a payment item, and tick Crypto (Orboni) in it.', 'orboni-for-fluent-forms').'</p>',
                ],
            ],
        ];
    }

    /** What keeps crypto off the forms, and test mode: lines at the top of the method's settings. */
    private function status_html()
    {
        $lines = [];
        $key = Orboni_FF_Settings::saved_secret_key();
        if ($key === '') {
            $lines[] = ['warning', __('Crypto is offered on forms once its secret key is saved here.', 'orboni-for-fluent-forms')];
        } elseif (Orboni_FF_Settings::secret_key() === '') {
            $lines[] = ['error', __('The secret key is not one: it starts with sk_live_ or sk_test_ (a publishable key, pk_…, will not work). Crypto is not offered on forms until it is.', 'orboni-for-fluent-forms')];
        }
        $webhook = Orboni_FF_Settings::saved_webhook_secret();
        if ($webhook !== '' && Orboni_FF_Settings::webhook_secret() === '') {
            $lines[] = ['error', __('The webhook signing secret starts with whsec_: until it does, webhooks are refused, and entries are marked paid only when the payer comes back or at the next scheduled check, which can be hours later.', 'orboni-for-fluent-forms')];
        }
        $currency = Orboni_FF_Settings::site_currency();
        if ($currency !== '' && ! Orboni_FF_Settings::supports_currency($currency)) {
            $lines[] = ['warning', sprintf(
                /* translators: 1: the currency code of the payment settings, e.g. NGN, 2: the codes Orboni takes, comma-separated */
                __('Orboni does not take prices in %1$s, the currency of your payment settings: forms in it do not offer crypto. It takes %2$s.', 'orboni-for-fluent-forms'),
                $currency,
                implode(', ', array_keys(Orboni_FF_Settings::CURRENCIES))
            )];
        }
        if (Orboni_FF_Settings::is_test_key()) {
            $lines[] = ['info', __('Crypto is in test mode: a test key makes test payments only. Open the payment page while signed in to your Orboni dashboard to simulate one.', 'orboni-for-fluent-forms')];
        }
        if (version_compare(FLUENTFORM_VERSION, '7.0', '>=')) {
            $lines[] = ['info', __('The secret key decides between live and test payments, not the payment mode picked on this screen: sk_live_… takes real payments, sk_test_… test ones.', 'orboni-for-fluent-forms')];
        }

        $html = '<p>'.esc_html__('Payers choose USDT, USDC, BTC, ETH or another coin on Orboni\'s payment page and pay straight to the wallets set in your Orboni dashboard.', 'orboni-for-fluent-forms').'</p>';
        foreach ($lines as [$type, $text]) {
            $html .= '<div class="'.esc_attr($type === 'info' ? 'ff_tips' : ($type === 'error' ? 'ff_tips_error' : 'ff_tips_warning')).' orboni-ff-status-'.esc_attr($type).'"><p>'.esc_html($text).'</p></div>';
        }

        return $html;
    }

    /**
     * The settings for Fluent Forms' screen: the key and the secret never
     * go back to the browser, only that they are saved. Fluent Forms 7 puts
     * a Live and a Test tab over every method's settings, and a badge with
     * the mode in its list, from `payment_mode`, "test" where a method names
     * none: here the saved key says which, and {@see sanitize()} keeps no
     * mode of its own.
     *
     * @return array<string, string>
     */
    public function getGlobalSettings()
    {
        $settings = Orboni_FF_Settings::all();
        foreach (['secret_key', 'webhook_secret'] as $field) {
            if ($settings[$field] !== '') {
                $settings[$field] = Orboni_FF_Settings::MASK;
            }
        }
        if (Orboni_FF_Settings::secret_key() !== '') {
            $settings['payment_mode'] = Orboni_FF_Settings::is_test_key() ? 'test' : 'live';
        }

        return $settings;
    }

    /**
     * Fluent Forms' check before it saves: a key or a secret of the wrong
     * shape is named under its field, and nothing is saved.
     *
     * @param  array<string, string>  $errors
     * @param  array<string, mixed>  $settings  as posted
     * @return array<string, string>
     */
    public function validate($errors, $settings)
    {
        $errors = is_array($errors) ? $errors : [];
        $settings = $this->sanitize($settings);
        if ($settings['is_active'] !== 'yes') {
            return $errors;
        }

        if ($settings['secret_key'] === '') {
            $errors['secret_key'] = __('The secret key is needed: in the Orboni dashboard, Developers → API keys.', 'orboni-for-fluent-forms');
        } elseif (preg_match(Orboni_FF_Settings::SECRET_KEY, $settings['secret_key']) !== 1) {
            $errors['secret_key'] = __('The secret key starts with sk_live_ or sk_test_ (a publishable key, pk_…, will not work).', 'orboni-for-fluent-forms');
        }
        if ($settings['webhook_secret'] !== '' && preg_match(Orboni_FF_Settings::WEBHOOK_SECRET, $settings['webhook_secret']) !== 1) {
            $errors['webhook_secret'] = __('The webhook signing secret starts with whsec_.', 'orboni-for-fluent-forms');
        }

        return $errors;
    }

    /**
     * What Fluent Forms saves: these four fields, each on one line; a masked
     * key or secret posted back keeps the one saved.
     *
     * @param  mixed  $settings  as posted
     * @return array<string, string>
     */
    public function sanitize($settings)
    {
        $settings = is_array($settings) ? $settings : [];
        $saved = Orboni_FF_Settings::all();
        $clean = [
            'is_active' => ($settings['is_active'] ?? '') === 'yes' ? 'yes' : 'no',
            'debug' => ($settings['debug'] ?? '') === 'yes' ? 'yes' : 'no',
        ];
        foreach (['secret_key', 'webhook_secret'] as $field) {
            $value = is_scalar($settings[$field] ?? null) ? trim(sanitize_text_field((string) $settings[$field]), " \t\n\r\0\x0B") : '';
            $clean[$field] = $value === Orboni_FF_Settings::MASK ? $saved[$field] : $value;
        }

        return $clean;
    }

    /**
     * Among the methods a form's Payment Method field offers, once it is
     * switched on with a well-formed key. The form editor shows its option
     * label; the form shows that label to the payer.
     *
     * @param  mixed  $methods
     * @return array<string, mixed>
     */
    public function add_to_forms($methods)
    {
        $methods = is_array($methods) ? $methods : [];
        if (! Orboni_FF_Settings::is_ready()) {
            return $methods;
        }

        $methods[Orboni_FF_Settings::ID] = [
            'title' => __('Crypto (Orboni)', 'orboni-for-fluent-forms'),
            'enabled' => 'yes',
            'method_value' => Orboni_FF_Settings::ID,
            'settings' => [
                'option_label' => [
                    'type' => 'text',
                    'template' => 'inputText',
                    'value' => __('Pay with crypto', 'orboni-for-fluent-forms'),
                    'label' => __('Method Label', 'orboni-for-fluent-forms'),
                ],
            ],
        ];

        return $methods;
    }

    /**
     * A form priced in a currency Orboni does not take does not show crypto.
     *
     * @param  array<string, mixed>  $data  the Payment Method field
     * @param  object  $form
     * @return array<string, mixed>
     */
    public function offer($data, $form)
    {
        if (is_array($data) && isset($data['settings']['payment_methods'][Orboni_FF_Settings::ID]) && is_object($form)
            && ! Orboni_FF_Settings::supports_currency(Orboni_FF_Settings::form_currency($form->id))) {
            unset($data['settings']['payment_methods'][Orboni_FF_Settings::ID]);
        }

        return $data;
    }

    /**
     * Before Fluent Forms saves the entry: crypto refuses a plan that bills
     * again, a currency Orboni does not take and, on a dollar form, an
     * amount under $1. What it says shows with the form's errors, as a list
     * like Fluent Forms' own payment errors: keyed by the Payment Method
     * field, it would go inside that field, which is a hidden input when
     * crypto is the form's only method.
     *
     * @param  mixed  $errors
     * @param  array<int, array<string, mixed>>  $items  the order's lines, in hundredths
     * @param  array<int, array<string, mixed>>  $subscriptions  the plans that bill again
     * @param  object  $form
     * @return mixed
     */
    public function check_items($errors, $items, $subscriptions, $form)
    {
        if (! empty($errors)) {
            return $errors;
        }

        $code = '';
        $currency = is_object($form) ? Orboni_FF_Settings::form_currency($form->id) : '';
        if (! Orboni_FF_Settings::is_ready()) {
            $code = 'unavailable';
        } elseif (! empty($subscriptions)) {
            $code = 'subscription';
        } elseif (! Orboni_FF_Settings::supports_currency($currency)) {
            $code = 'currency';
        } elseif ($currency === 'USD' && self::total($items) < Orboni_FF_Settings::MIN_CENTS) {
            $code = 'minimum_usd';
        }
        if ($code === '') {
            return $errors;
        }

        Orboni_FF_Log::info(sprintf('Form %d: crypto refused before the entry was saved (%s).', is_object($form) ? (int) $form->id : 0, $code));

        return [Orboni_FF_Checkout::refusal($code, $currency)];
    }

    /**
     * The order's total, in hundredths: its lines less its discounts.
     *
     * @param  mixed  $items
     */
    public static function total($items)
    {
        $total = 0;
        foreach (is_array($items) ? $items : [] as $item) {
            $line = (int) round((float) ($item['line_total'] ?? 0));
            $total += ($item['type'] ?? '') === 'discount' ? -$line : $line;
        }

        return $total;
    }
}
