<?php

defined('ABSPATH') || exit;

/**
 * The payment method in Fluent Forms: registered among its payment
 * methods, and the three addresses an entry's payer is sent to (back from
 * Orboni's payment page once paid, by its back link, and "Pay with crypto"
 * for an entry still waiting), answered with Fluent Forms' own payment
 * page: the form's confirmation once paid, otherwise what happened and the
 * link to pay.
 *
 * Fluent Forms has no way to pay a pending entry again; its Stripe
 * checkout's entries stay Pending when the page runs out. So an unpaid
 * entry is paid from its own "Pay with crypto" link, which opens its
 * payment page (the same one while it is open).
 */
class Orboni_FF_Plugin
{
    /** The query argument of the return, back and pay addresses. */
    public const ACTION_ARG = 'orboni-fluent-forms';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    public static function register()
    {
        new Orboni_FF_Method;
        (new Orboni_FF_Processor)->init();
        Orboni_FF_Entries::register();
        Orboni_FF_Webhook::register();

        add_action('template_redirect', [self::class, 'on_return'], 1);
        // Before Fluent Forms takes an entry up again (its own runs at 10).
        add_action('fluentform/before_insert_payment_form', [Orboni_FF_Checkout::class, 'resubmitted'], 5, 3);
    }

    /**
     * Where Orboni's payment page sends the payer (`return` once paid,
     * `cancel` by its back link), with the page's id; and the entry's `pay`
     * link. The transaction's own key goes along for Fluent Forms, which
     * signs in a payer its form registered only on such a return.
     */
    public static function return_url($entry_id, $action, $session = '')
    {
        $args = [
            self::ACTION_ARG => $action,
            'entry' => (int) $entry_id,
            'key' => Orboni_FF_Entries::token($entry_id),
        ];
        $transaction = Orboni_FF_Entries::transaction($entry_id);
        if ($transaction && (string) $transaction->transaction_hash !== '') {
            $args['transaction_hash'] = (string) $transaction->transaction_hash;
        }
        $url = add_query_arg($args, home_url('/'));

        // Added as it is: the placeholder's braces are what Orboni looks for.
        return $session !== '' ? $url.'&session='.$session : $url;
    }

    /**
     * The payer back from the payment page, or paying an entry again. The
     * page they come from (the entry's current one when the address does not
     * name one of its own) is read and applied first, so the entry is right
     * even before the webhook comes, or without one; then: paid → the form's
     * confirmation; on its way → a page saying so; still open → the same
     * payment page; ran out, or Orboni has no such page → a page with the
     * link to pay again. By the page's back link that page, and no other, is
     * closed while it is open with nothing paid on it. Never a page money is
     * on its way to (its "Cancel and go back" shows while a payment
     * confirms), nor one that ran out (its "Back to the store", while a
     * transfer sent at its last second may still come): closed, that payment
     * would be held for review.
     */
    public static function on_return()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page or the entry's own page; the entry's random key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET['entry'], $_GET['key']) || ! is_string($_GET[self::ACTION_ARG]) || ! is_string($_GET['entry']) || ! is_string($_GET['key'])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $entry_id = absint(wp_unslash($_GET['entry']));
        $key = sanitize_text_field(wp_unslash($_GET['key']));
        $from = isset($_GET['session']) && is_string($_GET['session']) ? sanitize_text_field(wp_unslash($_GET['session'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel', 'pay'], true)) {
            return;
        }

        nocache_headers();
        Orboni_FF_Entries::payer_here();
        $entry = Orboni_FF_Entries::entry($entry_id);
        $token = $entry ? Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_TOKEN) : '';
        if (! $entry || $token === '' || ! hash_equals($token, $key)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        if ($action === 'pay') {
            self::pay($entry_id);
        }

        // The page the payer left, when it is one of the entry's own; otherwise its current one.
        $id = in_array($from, Orboni_FF_Entries::sessions($entry_id), true) ? $from : Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_SESSION);
        $secret = Orboni_FF_Settings::secret_key();
        $session = null;
        $result = '';
        if ($id !== '' && $secret !== '' && (self::open($entry_id) || Orboni_FF_Entries::unfinished($entry_id))) {
            $api = new Orboni_FF_Api($secret);
            [$result, $session] = Orboni_FF_Entries::sync($entry_id, $id);
            if ($action === 'cancel' && $result === 'applied' && Orboni_FF_Entries::picking($entry_id, $session)) {
                // An address was shown: the payer may have sent to it from an exchange. Left open; said once.
                if (Orboni_FF_Entries::spare($entry_id, $id)) {
                    Orboni_FF_Entries::note($entry_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The payer went back from the Orboni payment page %s after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. A payment that arrives on it still pays this entry.', 'orboni-for-fluent-forms'),
                        $id
                    ));
                }
            } elseif ($action === 'cancel' && $result === 'applied' && Orboni_FF_Entries::untouched($entry_id, $session)) {
                // Nobody may be paying it: closed, so nothing arrives on it later.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_FF_Log::error(sprintf('Entry %d: the payer went back, but session %s could not be closed: %s', $entry_id, $id, $closed->get_error_message()));
                } else {
                    // Paid in the meantime, it is answered as it is: the entry follows that.
                    [$result, $read] = Orboni_FF_Entries::sync($entry_id, $id);
                    $session = is_array($read) ? $read : $closed;
                    if (! empty($closed['closed_at'])) {
                        Orboni_FF_Entries::note($entry_id, __('The payer left the Orboni payment page by its back link; the page was closed.', 'orboni-for-fluent-forms'));
                    }
                }
            }
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the payer.
                $read = $api->get_session($id);
                $result = is_wp_error($read) && Orboni_FF_Checkout::not_found($read) ? 'gone' : $result;
                $session = is_wp_error($read) ? null : $read;
            }
        }

        if (Orboni_FF_Entries::status($entry_id) === 'paid') {
            self::paid_page($entry_id);
        }
        if (! self::open($entry_id)) {
            self::page($entry_id, 'closed');
        }
        // Paid in full on its page, and the entry still waits: it did not cover it, and is not on its way. Judged the
        // same whether this request applied the page or another request holds the entry (`busy`): a page that covers
        // the entry and is not recorded yet is on its way, one that does not is said so now.
        if ((is_array($session) && Orboni_FF_Checkout::paid_short($session) && ! Orboni_FF_Entries::covered($entry_id, $session)) || Orboni_FF_Entries::paid_short($entry_id)) {
            self::page($entry_id, 'settle');
        }
        if (is_array($session) && Orboni_FF_Checkout::money_moving($session)) {
            self::page($entry_id, 'moving');
        }
        if (is_array($session) && Orboni_FF_Checkout::part_paid_closed($session)) {
            self::page($entry_id, 'part_paid');
        }
        // Still open: the page they came from, never another.
        if ($action === 'return' && Orboni_FF_Checkout::reusable($session) && $session['id'] === $id) {
            Orboni_FF_Checkout::redirect_to($session['url']);
        }
        // Orboni could not be read: nothing is said to be paid or not. It has no such page
        // (`gone`): nothing can be paid on it, and the payer is told as of a page that ran out.
        if (! is_array($session) && $result !== 'gone' && $id !== '' && $secret !== '') {
            self::page($entry_id, 'checking');
        }

        // A coin chosen on the page they left: open still, and said so, with the way back to it. Left open by this
        // back link, found so while another request holds the entry, or come back to with too little time left
        // to be sent on to it.
        if (Orboni_FF_Entries::picking($entry_id, $session) && $session['id'] === $id) {
            self::page($entry_id, 'left_open', '', self::back_to($entry_id, $session));
        }
        // Gone back from a page that is still open (another request holds the entry, or Orboni did not close it):
        // neither cancelled nor kept for a coin.
        if ($action === 'cancel' && is_array($session) && ($session['status'] ?? '') === 'open') {
            self::page($entry_id, 'left');
        }

        self::page($entry_id, $action === 'cancel' ? 'cancelled' : 'expired');
    }

    /**
     * The way back to a page left open for the coin chosen on it: the
     * entry's "Pay with crypto" link, which opens it again, when it is the
     * entry's current page; the page itself when it is an older one.
     *
     * @param  array<string, mixed>  $session
     */
    private static function back_to($entry_id, array $session)
    {
        if ($session['id'] !== Orboni_FF_Entries::meta($entry_id, Orboni_FF_Entries::META_SESSION) && is_string($session['url'] ?? null)) {
            return $session['url'];
        }

        return self::return_url($entry_id, 'pay');
    }

    /** "Pay with crypto" on an entry still waiting: its payment page, the one open or a new one; or a page saying why not. */
    private static function pay($entry_id)
    {
        if (self::open($entry_id)) {
            $page = Orboni_FF_Checkout::payment_page($entry_id);
            if (is_string($page)) {
                Orboni_FF_Checkout::redirect_to($page);
            }
            if ($page->get_error_code() !== 'paid') {
                self::page($entry_id, $page->get_error_code(), $page->get_error_message());
            }
        }
        if (Orboni_FF_Entries::status($entry_id) === 'paid') {
            self::paid_page($entry_id);
        }

        self::page($entry_id, 'closed');
    }

    /** Waiting for its payment, as Fluent Forms has it. */
    private static function open($entry_id)
    {
        return Orboni_FF_Entries::waiting_status(Orboni_FF_Entries::status($entry_id));
    }

    public static function on_its_way()
    {
        return __('Your payment is on its way. It is recorded by itself as soon as the network confirms the transfer; you can close this page.', 'orboni-for-fluent-forms');
    }

    /** The form's own confirmation, on Fluent Forms' payment page (or its redirect), for a paid entry. */
    private static function paid_page($entry_id)
    {
        // Fluent Forms' own once the actions ran (a payer its form registered signed in);
        // the confirmation alone while they wait (a double opt-in, say): nothing fired from here.
        $processor = new Orboni_FF_Processor;
        $data = $processor->confirmation($entry_id);
        $data['type'] = 'success';
        $data['is_new'] = false;

        $processor->showPaymentView($data);
        exit;
    }

    /**
     * Fluent Forms' payment page with what happened to the payment, and the
     * entry's "Pay with crypto" link while it can be paid with crypto.
     */
    private static function page($entry_id, $what, $message = '', $link = '')
    {
        $titles = [
            'moving' => __('Payment on its way', 'orboni-for-fluent-forms'),
            'part_paid' => __('Part of the payment arrived', 'orboni-for-fluent-forms'),
            'settle' => __('Payment arrived', 'orboni-for-fluent-forms'),
            'checking' => __('Payment not checked yet', 'orboni-for-fluent-forms'),
            'cancelled' => __('Payment cancelled', 'orboni-for-fluent-forms'),
            'expired' => __('Payment page closed', 'orboni-for-fluent-forms'),
            'left_open' => __('Payment page left open', 'orboni-for-fluent-forms'),
            'left' => __('Payment not finished', 'orboni-for-fluent-forms'),
            'closed' => __('Payment', 'orboni-for-fluent-forms'),
        ];
        $texts = [
            'moving' => self::on_its_way(),
            'part_paid' => Orboni_FF_Checkout::refusal('part_paid'),
            'settle' => Orboni_FF_Checkout::refusal('settle'),
            'checking' => __('Your payment could not be checked just now. If you paid, it is recorded by itself once it is confirmed; you can close this page.', 'orboni-for-fluent-forms'),
            'cancelled' => __('The crypto payment was cancelled. Your entry is kept: pay it with crypto here, or send the form again to pay another way.', 'orboni-for-fluent-forms'),
            'expired' => __('The payment page closed before a payment arrived. Your entry is kept: pay it again here.', 'orboni-for-fluent-forms'),
            'left_open' => __('The payment page was left open, since a coin was chosen on it: a payment sent to it still pays this entry. To go back to it, pay with crypto here.', 'orboni-for-fluent-forms'),
            'left' => __('You left the payment page before paying. Your entry is kept: pay it with crypto here, or send the form again to pay another way.', 'orboni-for-fluent-forms'),
            'closed' => Orboni_FF_Checkout::refusal('closed'),
        ];
        $title = $titles[$what] ?? __('Crypto payment', 'orboni-for-fluent-forms');
        $text = $message !== '' ? $message : ($texts[$what] ?? Orboni_FF_Checkout::refusal($what));

        $html = '<p>'.esc_html($text).'</p>';
        if (in_array($what, ['cancelled', 'expired', 'unavailable', 'left_open', 'left'], true) && self::open($entry_id) && ! Orboni_FF_Entries::on_its_way($entry_id) && ! Orboni_FF_Entries::part_paid_closed($entry_id)) {
            $html .= '<p><a class="orboni-ff-pay" href="'.esc_url($link !== '' ? $link : self::return_url($entry_id, 'pay')).'">'.esc_html__('Pay with crypto', 'orboni-for-fluent-forms').'</a></p>';
        }

        $processor = new Orboni_FF_Processor;
        $processor->setSubmissionId((int) $entry_id);
        $processor->showPaymentView([
            'insert_id' => (int) $entry_id,
            'title' => $title,
            'result' => false,
            'error' => $html,
            'type' => in_array($what, ['moving', 'checking', 'left_open'], true) ? 'pending' : 'failed',
            'is_new' => false,
        ]);
        exit;
    }
}
