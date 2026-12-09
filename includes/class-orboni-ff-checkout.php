<?php

defined('ABSPATH') || exit;

/**
 * An entry's payment page at Orboni: the open one for its amount, or a new
 * checkout session. The form sent with Crypto chosen and the entry's "Pay
 * with crypto" link both come here; the entry then follows the payment
 * ({@see Orboni_FF_Entries}).
 */
class Orboni_FF_Checkout
{
    /**
     * Time a payment page must still have to be reused when the payer
     * opens it again: less, and they get a new one. A page Orboni still
     * calls open may be past its time (held open while a network cannot be
     * read).
     */
    public const REUSE_MIN_SECONDS = 300;

    /**
     * The entry's payment page: the open one for its amount, or a new one.
     *
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}: `paid` when the entry is paid already
     */
    public static function payment_page($entry_id)
    {
        $entry_id = (int) $entry_id;
        $entry = Orboni_FF_Entries::entry($entry_id);
        if (! $entry) {
            return self::refused('unavailable');
        }

        // Only an entry waiting for its payment is paid: not one paid, refunded,
        // cancelled or failed in the meantime.
        if (! Orboni_FF_Entries::waiting_status((string) $entry->payment_status)) {
            return self::refused((string) $entry->payment_status === 'paid' ? 'paid' : 'closed');
        }

        $currency = strtoupper((string) $entry->currency);
        if (! Orboni_FF_Settings::supports_currency($currency)) {
            return self::refused('currency', $currency);
        }
        if (Orboni_FF_Settings::secret_key() === '') {
            return self::refused('unavailable');
        }

        $amount = Orboni_FF_Settings::minor((int) $entry->payment_total, $currency);
        if ($amount <= 0) {
            return self::refused('closed');
        }
        if ($currency === 'USD' && $amount < Orboni_FF_Settings::MIN_CENTS) {
            return self::refused('minimum_usd');
        }

        $api = new Orboni_FF_Api(Orboni_FF_Settings::secret_key());

        // Opened again while a payment for the entry is on its way, or paid meanwhile
        // on the page open before: the entry follows that, never a second page.
        // A page that cannot be read now may be one of those: none is made then.
        $existing = (string) Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_SESSION);
        $session = $existing !== '' ? $api->get_session($existing) : null;
        if (is_wp_error($session) && ! self::not_found($session)) {
            Orboni_FF_Log::error(sprintf('Entry %d: could not read session %s, so no new one is made: %s', $entry_id, $existing, $session->get_error_message()));

            return self::refused('unavailable');
        }
        if (is_array($session) && self::part_paid_closed($session)) {
            // Part of it arrived before the page closed: the site settles that first.
            return self::refused('part_paid');
        }
        if (is_array($session) && self::money_moving($session)) {
            Orboni_FF_Entries::sync($entry_id, $existing);
            if (Orboni_FF_Entries::status($entry_id) === 'paid') {
                return self::refused('paid');
            }

            return self::refused(self::arrived($entry_id, $session));
        }

        return self::session_url($entry, $api, $amount, $currency, $session);
    }

    /**
     * What to tell the payer of money on the entry's page that has not paid
     * it (yet), as read just now: `settle` for a page paid in full that does
     * not cover what the entry costs now, `moving` for anything else on its
     * way (a page that covers it and is still being recorded, by another
     * request that holds the entry or after a step that failed, included).
     * The same whether this request applied the page or found the entry
     * busy. A page paid in full and recorded without paying the entry (it
     * was set back to Pending while paid, or its total changed after a page
     * paid short) is `settle` too, whatever this page covers now: nothing
     * records it by itself any more.
     *
     * @param  array<string, mixed>  $session
     */
    private static function arrived($entry_id, array $session)
    {
        if (Orboni_FF_Entries::paid_short($entry_id)) {
            return 'settle';
        }

        return self::paid_short($session) && ! Orboni_FF_Entries::covered($entry_id, $session) ? 'settle' : 'moving';
    }

    /**
     * Paid in full on its page, and the entry still waits: the payment did
     * not cover what the entry costs now, and the site settles it. Not on
     * its way any more.
     *
     * @param  array<string, mixed>  $session
     */
    public static function paid_short(array $session)
    {
        return ($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') === 'paid';
    }

    /**
     * The form sent again with an entry's hidden key, before Fluent Forms
     * takes the entry up (`fluentform/before_insert_payment_form`, ahead of
     * Fluent Forms' own at 10): Fluent Forms would rewrite a Pending entry's
     * items and total first, then hand it to its payment method. An entry
     * whose crypto payment is on its way, held, part paid, paid, being paid
     * on a page with a coin chosen, or cannot be checked just now is not
     * taken up, whichever method the form is sent with: the form says why
     * (with the link back to that page, for a coin chosen), and nothing
     * changes.
     *
     * @param  array<string, mixed>|object  $insert  the entry about to be saved, its `response` as JSON
     * @param  array<string, mixed>  $data  the form's fields
     * @param  object  $form
     */
    public static function resubmitted($insert, $data, $form)
    {
        $insert = is_object($insert) ? (array) $insert : $insert;
        $response = is_array($insert) ? json_decode((string) ($insert['response'] ?? ''), true) : null;
        $hash = is_array($response) && is_string($response['__entry_intermediate_hash'] ?? null) ? $response['__entry_intermediate_hash'] : '';
        if ($hash === '' || ! is_object($form)) {
            return;
        }
        $meta = wpFluent()->table('fluentform_submission_meta')->where('meta_key', '__entry_intermediate_hash')
            ->where('value', $hash)->where('form_id', (int) $form->id)->first();
        $entry_id = is_object($meta) ? (int) $meta->response_id : 0;
        if ($entry_id <= 0 || Orboni_FF_Entries::sessions($entry_id) === [] || ! Orboni_FF_Entries::waiting_status(Orboni_FF_Entries::status($entry_id))) {
            return;
        }

        $code = self::taken($entry_id);
        if ($code === '') {
            return;
        }
        Orboni_FF_Log::info(sprintf('Entry %d: its form sent again, not taken up (%s).', $entry_id, $code));
        $error = esc_html(self::refusal($code));
        if ($code === 'picking') {
            // Back to that page: its link, which opens the page open now.
            $error .= ' <a class="orboni-ff-pay" href="'.esc_url(Orboni_FF_Plugin::return_url($entry_id, 'pay')).'">'.esc_html__('Go back to the payment page', 'orboni-for-fluent-forms').'</a>';
        }
        wp_send_json(['errors' => [$error]], 423);
    }

    /**
     * Why a waiting entry may not be paid again: a payment of its is being
     * recorded, on its way, held, part paid, or paid short; a coin is chosen
     * on its current page (`picking`); or that page cannot be read just
     * now. '' when it may.
     */
    private static function taken($entry_id)
    {
        if (Orboni_FF_Entries::unfinished($entry_id)) {
            return 'moving';
        }
        if (Orboni_FF_Entries::paid_short($entry_id)) {
            return 'settle';
        }
        if (Orboni_FF_Entries::part_paid_closed($entry_id)) {
            return 'part_paid';
        }
        if (Orboni_FF_Entries::on_its_way($entry_id)) {
            return 'moving';
        }
        $current = (string) Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_SESSION);
        if ($current === '' || Orboni_FF_Settings::secret_key() === '') {
            return '';
        }
        // Money may have come since the last read-back.
        $session = (new Orboni_FF_Api(Orboni_FF_Settings::secret_key()))->get_session($current);
        if (is_wp_error($session)) {
            return self::not_found($session) ? '' : 'checking';
        }
        if (self::part_paid_closed($session)) {
            return 'part_paid';
        }
        if (self::money_moving($session)) {
            Orboni_FF_Entries::sync($entry_id, $current);
            if (Orboni_FF_Entries::status($entry_id) === 'paid') {
                return 'paid';
            }

            return self::arrived($entry_id, $session);
        }
        if (Orboni_FF_Entries::picking($entry_id, $session)) {
            // A coin is chosen on the page: the payer may be paying it, from an exchange. Left open, and the
            // entry's total not rewritten under it: a payment there would no longer cover a new one.
            return 'picking';
        }

        return '';
    }

    /**
     * Money arrived, or is on its way, on this session: a payment the entry
     * follows. Part of the amount on a page that closed is not one.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_moving(array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');

        return in_array($payment, ['paid', 'processing', 'held'], true)
            || ($payment === 'partially_paid' && ($session['status'] ?? '') !== 'expired');
    }

    /**
     * The page closed with part of the amount paid.
     *
     * @param  array<string, mixed>  $session
     */
    public static function part_paid_closed(array $session)
    {
        return ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'partially_paid';
    }

    /** Orboni has no such session (another key's mode, a site moved): nothing can be paid on it. */
    public static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /**
     * A session the payer can still pay on: open, with its page, and more
     * than REUSE_MIN_SECONDS before it runs out.
     *
     * @param  mixed  $session
     */
    public static function reusable($session)
    {
        return is_array($session)
            && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null)
            && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS;
    }

    /** To Orboni's payment page (its host allowed for this one redirect). */
    public static function redirect_to($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });

        wp_safe_redirect($url, 303);
        exit;
    }

    /**
     * The payment page for the entry: the open session for its amount, or a
     * new one.
     *
     * @param  object  $entry  the entry's row
     * @param  array<string, mixed>|WP_Error|null  $current  the entry's current session, already read
     * @return string|WP_Error the page's address, or what to tell the payer
     */
    private static function session_url($entry, Orboni_FF_Api $api, $amount, $currency, $current)
    {
        $entry_id = (int) $entry->id;
        $priced = $amount.strtolower($currency);

        // Opened again for the same amount: the session still open is reused,
        // unless it has run out or is about to (REUSE_MIN_SECONDS).
        if (self::reusable($current) && Orboni_FF_Entries::belongs($entry_id, $current) && (string) Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_AMOUNT) === $priced) {
            Orboni_FF_Log::info(sprintf('Entry %d: session %s reused.', $entry_id, $current['id']));

            return $current['url'];
        }
        // A coin chosen on the open page for the same amount: the payer may be paying it. Not replaced, whatever
        // time it has left: a second page beside it would take a payment of its own.
        if (Orboni_FF_Entries::picking($entry_id, $current) && is_string($current['url'] ?? null) && (string) Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_AMOUNT) === $priced) {
            Orboni_FF_Log::info(sprintf('Entry %d: session %s, with a coin chosen on it, opened again.', $entry_id, $current['id']));

            return $current['url'];
        }

        $transaction = Orboni_FF_Entries::transaction($entry_id);
        if (! $transaction) {
            Orboni_FF_Log::error(sprintf('Entry %d: it has no transaction of this method to pay.', $entry_id));

            return self::refused('unavailable');
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_ATTEMPT) + 1;
        $body = self::session_body($entry, $transaction, $amount, $currency);
        $session = $api->create_session($body, self::idempotency_key($entry_id, $amount, $currency, $attempt));

        // That lost try was sent with other details (the payer's language, a
        // changed title): Orboni refuses the key for them, and a new one is taken.
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key($entry_id, $amount, $currency, $attempt));
        }

        if (is_wp_error($session)) {
            $type = self::error_type($session);
            Orboni_FF_Log::error(sprintf('Entry %d: Orboni refused a session (%s): %s', $entry_id, $type, $session->get_error_message()));
            Orboni_FF_Entries::note($entry_id, sprintf(
                /* translators: %s: Orboni's error, e.g. "authentication_error: Invalid API key." */
                __('Orboni did not open a payment page: %s', 'orboni-for-fluent-forms'),
                $type.': '.$session->get_error_message()
            ));

            // Under the minimum of every network it could be paid on.
            if ($type === 'amount_too_small') {
                return self::refused('minimum');
            }
            // Outside Orboni's own limits, at either end.
            $param = is_array($session->get_error_data()) ? (string) (($session->get_error_data())['param'] ?? '') : '';
            if ($type === 'invalid_request_error' && $param === 'amount') {
                return self::refused('amount');
            }

            return self::refused('unavailable');
        }

        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            Orboni_FF_Log::error(sprintf('Entry %d: Orboni answered without a session id or url.', $entry_id));

            return self::refused('unavailable');
        }

        $known = Orboni_FF_Entries::sessions($entry_id);
        $known[] = $session['id'];
        $expires = (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS;

        // Saved before the payer sees the page: a payment on a page the entry
        // does not know would be nobody's. The same page comes back on the next try.
        Orboni_FF_Entries::set_list($entry_id, Orboni_FF_Entries::META_SESSIONS, array_values(array_unique($known)));
        if (! in_array($session['id'], Orboni_FF_Entries::sessions($entry_id), true)) {
            Orboni_FF_Log::error(sprintf('Entry %d: session %s was not saved with the entry.', $entry_id, $session['id']));

            return self::refused('unavailable');
        }
        Orboni_FF_Entries::set_meta($entry_id, Orboni_FF_Entries::META_SESSION, $session['id']);
        Orboni_FF_Entries::set_meta($entry_id, Orboni_FF_Entries::META_AMOUNT, $priced);
        Orboni_FF_Entries::set_meta($entry_id, Orboni_FF_Entries::META_ATTEMPT, (string) $attempt);
        Orboni_FF_Entries::set_meta($entry_id, Orboni_FF_Entries::META_EXPIRES, (string) $expires);
        Orboni_FF_Entries::note($entry_id, sprintf(
            /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
            __('Payer sent to the Orboni payment page (session %1$s, %2$s).', 'orboni-for-fluent-forms'),
            $session['id'],
            Orboni_FF_Settings::format_minor($amount, $currency)
        ));
        Orboni_FF_Entries::schedule($entry_id, $expires);

        Orboni_FF_Log::info(sprintf('Entry %d: session %s for %s.', $entry_id, $session['id'], Orboni_FF_Settings::format_minor($amount, $currency)));

        return $session['url'];
    }

    /**
     * @param  object  $entry
     * @param  object  $transaction
     * @return array<string, mixed>
     */
    private static function session_body($entry, $transaction, $amount, $currency)
    {
        $entry_id = (int) $entry->id;
        $form = Orboni_FF_Entries::form((int) $entry->form_id);
        $form_title = $form ? trim(wp_strip_all_tags((string) $form->title), " \t\n\r\0\x0B") : '';
        $email = Orboni_FF_Entries::payer_email($entry_id);
        $user = (int) $entry->user_id > 0 ? get_userdata((int) $entry->user_id) : null;
        $locale = $user ? get_user_locale($user) : determine_locale();

        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit(self::items($entry_id, $form_title), 250),
            'details' => self::fit(sprintf(
                /* translators: 1: entry number, e.g. 42, 2: form title, 3: site name */
                __('Entry #%1$d of %2$s at %3$s', 'orboni-for-fluent-forms'),
                $entry_id,
                $form_title !== '' ? $form_title : __('a form', 'orboni-for-fluent-forms'),
                wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
            ), 500),
            'client_reference_id' => (string) $entry_id,
            'customer_email' => is_email($email) ? $email : null,
            'locale' => str_replace('_', '-', (string) $locale),
            // Orboni puts the page's own id in place of the placeholder: the payer comes back to the page they left.
            'success_url' => Orboni_FF_Plugin::return_url($entry_id, 'return', Orboni_FF_Plugin::SESSION_PLACEHOLDER),
            'cancel_url' => Orboni_FF_Plugin::return_url($entry_id, 'cancel', Orboni_FF_Plugin::SESSION_PLACEHOLDER),
            'metadata' => [
                'fluentforms_entry_id' => (string) $entry_id,
                'fluentforms_form_id' => (string) (int) $entry->form_id,
                'fluentforms_transaction_id' => (string) (int) $transaction->id,
                'fluentforms_site' => Orboni_FF_Settings::site_key(),
            ],
        ];

        return array_filter($body, static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * "Conference ticket × 2, T-shirt": the entry's items, what the payment
     * page shows as the purchase; the form's title when it lists none.
     */
    private static function items($entry_id, $form_title)
    {
        $names = [];
        foreach (Orboni_FF_Entries::items($entry_id) as $item) {
            if (($item->type ?? '') === 'discount') {
                continue;
            }
            $name = trim(wp_strip_all_tags(html_entity_decode((string) ($item->item_name ?? ''), ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B");
            if ($name === '') {
                continue;
            }
            $quantity = (int) ($item->quantity ?? 1);
            $names[] = $quantity > 1 ? $name.' × '.$quantity : $name;
        }

        if ($names !== []) {
            return implode(', ', $names);
        }

        return $form_title !== '' ? $form_title : sprintf(
            /* translators: %d: entry number */
            __('Entry #%d', 'orboni-for-fluent-forms'),
            $entry_id
        );
    }

    /**
     * At most `$max` characters, cut at a word with an ellipsis. Only the
     * multibyte functions WordPress provides without mbstring
     * (`mb_strlen()`, `mb_substr()`); the space looked for is one byte.
     */
    private static function fit($text, $max)
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B");
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = strrpos($cut, ' ');
        if ($space !== false && mb_strlen(substr($cut, 0, $space)) > $max / 2) {
            $cut = substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /**
     * The site, the entry, the amount and the try. The entry's own random
     * key is in it too: a site restored from a backup numbers its entries
     * again, and Orboni keeps a key a day.
     */
    private static function idempotency_key($entry_id, $amount, $currency, $attempt)
    {
        $instance = substr(hash('sha256', Orboni_FF_Entries::token($entry_id)), 0, 8);

        return sprintf('ff-%s-%d-%s-%d%s-%d', Orboni_FF_Settings::site_key(), (int) $entry_id, $instance, $amount, strtolower($currency), $attempt);
    }

    private static function error_type(WP_Error $error)
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ($data['type'] ?? '') : '';
    }

    private static function refused($code, $currency = '')
    {
        return new WP_Error($code, self::refusal($code, $currency));
    }

    /**
     * What the payer is told when crypto cannot take the entry: on the form,
     * and on the page after its "Pay with crypto" link.
     *
     * @param  string  $currency  the form's, for `currency`
     */
    public static function refusal($code, $currency = '')
    {
        switch ($code) {
            case 'paid':
                return __('This payment is complete.', 'orboni-for-fluent-forms');

            case 'moving':
                return Orboni_FF_Plugin::on_its_way();

            case 'part_paid':
                return __('Part of your payment arrived before the payment page closed. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-fluent-forms');

            case 'picking':
                return __('You have started paying this entry with crypto: a coin is chosen on its payment page. Finish that payment there, or send the form again once that page has closed.', 'orboni-for-fluent-forms');

            case 'settle':
                return __('Your payment arrived, but it does not cover what this entry costs now. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-fluent-forms');

            case 'checking':
                return __('Your crypto payment for this entry could not be checked just now. Please try again in a few minutes.', 'orboni-for-fluent-forms');

            case 'closed':
                return __('This entry is no longer waiting for a payment, so it cannot be paid with crypto.', 'orboni-for-fluent-forms');

            case 'subscription':
                return __('A payment that repeats cannot be made with crypto. Please choose another payment method.', 'orboni-for-fluent-forms');

            case 'currency':
                return sprintf(
                    /* translators: %s: the form's currency code, e.g. NGN */
                    __('Crypto payments are not taken in %s.', 'orboni-for-fluent-forms'),
                    strtoupper((string) $currency)
                );

            case 'minimum_usd':
                return __('This amount is below the minimum for a crypto payment ($1).', 'orboni-for-fluent-forms');

            case 'minimum':
                return __('This amount is below the minimum for a crypto payment.', 'orboni-for-fluent-forms');

            case 'amount':
                return __('This amount is too small or too large for a crypto payment.', 'orboni-for-fluent-forms');
        }

        return __('Crypto payment is not available right now. Please try again in a minute or choose another payment method.', 'orboni-for-fluent-forms');
    }
}
