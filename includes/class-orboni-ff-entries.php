<?php

defined('ABSPATH') || exit;

use FluentForm\App\Helpers\Helper;
use FluentForm\App\Modules\Payments\PaymentHelper;

/**
 * An Orboni checkout session, read back, onto its Fluent Forms entry and
 * its transaction. The one place an entry changes for a payment: the
 * webhook, the payer's return, the page's back link and the scheduled
 * check all come here with the session as Orboni shows it now, so the
 * entry follows the payment whatever arrives first, twice or out of order.
 *
 * - complete + paid → the transaction and the entry Paid, then Fluent
 *   Forms' actions for a sent form (its emails, integrations, the
 *   confirmation), once, as its own Stripe checkout completes an entry;
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the site's review (held) → the entry stays Pending, with a note;
 * - expired with nothing paid → a note; the entry stays Pending, as
 *   Stripe's does, and the payer pays it from its "Pay with crypto" link;
 * - money that paid it left the chain → the transaction and the entry
 *   Failed: the webhook says it (`payment_reversed`), and so does the
 *   session (`review_reason`), in case that was lost. Paid in full again →
 *   Paid again, with no second round of actions. Nothing else takes a paid
 *   entry back;
 * - cancelled (its payment status set to Cancelled) or deleted → its pages
 *   that can still be paid, late payments included, are closed at Orboni;
 *   never one money is on its way to, which a note names instead.
 *
 * Fluent Forms marks a payment in steps, and its actions can stop half
 * way (another plugin's integration ending the request). {@see META_STEP}
 * keeps how far the entry got and which page paid it, and
 * {@see META_ACTIONS} whether its actions began, so a later call does what
 * is left without sending anything twice, and an entry that got there is
 * left to the site's admins.
 *
 * The notes are the entry's (Fluent Forms → the entry → Notes), for the
 * site's admins; the payer hears only the form's own emails.
 */
class Orboni_FF_Entries
{
    /** The session the entry is paid on now. */
    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the entry, as JSON: a payer may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** The amount the current session asks, in the currency's smallest unit, and its currency. */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    public const META_EXPIRES = '_orboni_expires_at';

    /** What was last applied, by page, as JSON: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    /**
     * How far its payment got, and the page that paid it, in one value:
     * "paying cs_…", "paid cs_…", "reversing cs_…" or "reversed cs_…".
     */
    public const META_STEP = '_orboni_step';

    /** The webhook events already taken, as JSON, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** The random key the return, back and pay addresses carry. */
    public const META_TOKEN = '_orboni_token';

    /** The entry's transaction this method pays. */
    public const META_TRANSACTION = '_orboni_transaction_id';

    /** "began" once Fluent Forms' actions for the paid entry were started, "ended" once they returned. */
    public const META_ACTIONS = '_orboni_actions';

    /** Pages said, in a note, to carry another address of this site (JSON). */
    public const META_FOREIGN = '_orboni_foreign';

    /** What the site's admin was emailed about, by reason (JSON): each reason once. */
    public const META_ALERTED = '_orboni_alerted';

    /** The pages the back link left open for the coin chosen on them, said once each (JSON). */
    public const META_SPARED = '_orboni_spared';

    public const EVENTS_KEPT = 30;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_fluent_forms_check_entry';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The entry's newest pages read by a check: a payer may have paid an older one. */
    private const PAGES_READ = 10;

    /** The payment statuses of an entry still waiting for its payment. */
    private const WAITING = ['pending', 'processing'];

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        // However its status turned Cancelled: an admin in the entry's payment details, or another plugin.
        add_action('fluentform/after_payment_status_change', [self::class, 'status_changed'], 10, 2);
        // A paid entry set back: by its payment details opened before the payment and saved after it, or another change.
        add_action('fluentform/before_payment_status_change', [self::class, 'set_back'], 10, 2);
        add_action('fluentform/before_deleting_entries', [self::class, 'deleting'], 10, 2);
        // A form deleted with its entries (Fluent Forms 6.0.4 and later fire this; its entries go without `before_deleting_entries`).
        add_action('fluentform/before_form_delete', [self::class, 'form_deleting']);
    }

    /**
     * The payer's own request (the form sent, their return, their pay link):
     * Fluent Forms' actions run here as in its own payment checkouts'
     * returns, not as after a gateway's notification.
     *
     * @var bool
     */
    private static $payer = false;

    public static function payer_here()
    {
        self::$payer = true;
    }

    /** The entry's row as it is now, or null. @return object|null */
    public static function entry($entry_id)
    {
        $entry_id = (int) $entry_id;
        if ($entry_id <= 0) {
            return null;
        }
        $row = wpFluent()->table('fluentform_submissions')->where('id', $entry_id)->first();

        return is_object($row) ? $row : null;
    }

    /** The entry's payment status as saved: pending, paid, failed, refunded… */
    public static function status($entry_id)
    {
        $entry = self::entry($entry_id);

        return $entry ? (string) $entry->payment_status : '';
    }

    public static function waiting_status($status)
    {
        return in_array((string) $status, self::WAITING, true);
    }

    /** @return object|null */
    public static function form($form_id)
    {
        $form = wpFluent()->table('fluentform_forms')->where('id', (int) $form_id)->first();

        return is_object($form) ? $form : null;
    }

    /** @return list<object> the entry's order lines */
    public static function items($entry_id)
    {
        return self::rows(wpFluent()->table('fluentform_order_items')->where('submission_id', (int) $entry_id)->get());
    }

    /** @return list<object> a query's rows, as Fluent Forms' query builder gives them (a list, or a collection) */
    private static function rows($result)
    {
        if (is_object($result) && method_exists($result, 'all')) {
            $result = $result->all();
        }

        return is_array($result) ? array_values($result) : [];
    }

    /** @return string the meta's value, or '' */
    public static function meta($entry_id, $key)
    {
        $value = Helper::getSubmissionMeta((int) $entry_id, $key, '');

        return is_scalar($value) ? (string) $value : '';
    }

    public static function set_meta($entry_id, $key, $value)
    {
        Helper::setSubmissionMeta((int) $entry_id, $key, (string) $value);
    }

    /** @return array<mixed> a meta kept as JSON */
    private static function json_meta($entry_id, $key)
    {
        $value = json_decode(self::meta($entry_id, $key), true);

        return is_array($value) ? $value : [];
    }

    /** @param  array<mixed>  $value */
    public static function set_list($entry_id, $key, array $value)
    {
        self::set_meta($entry_id, $key, (string) wp_json_encode($value));
    }

    /** @return list<string> */
    public static function sessions($entry_id)
    {
        return array_values(array_filter(self::json_meta($entry_id, self::META_SESSIONS), 'is_string'));
    }

    /** The entry's random key for its return, back and pay addresses, made the first time it is asked. */
    public static function token($entry_id)
    {
        $token = self::meta($entry_id, self::META_TOKEN);
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            self::set_meta($entry_id, self::META_TOKEN, $token);
        }

        return $token;
    }

    /**
     * The entry's transaction this method pays: the one its checkout made,
     * or its newest of this method.
     *
     * @return object|null
     */
    public static function transaction($entry_id)
    {
        $entry_id = (int) $entry_id;
        $id = (int) self::meta($entry_id, self::META_TRANSACTION);
        $row = $id > 0 ? wpFluent()->table('fluentform_transactions')->where('id', $id)->where('submission_id', $entry_id)->first() : null;
        if (! is_object($row)) {
            $row = wpFluent()->table('fluentform_transactions')->where('submission_id', $entry_id)
                ->where('payment_method', Orboni_FF_Settings::ID)->where('transaction_type', '!=', 'refund')
                ->orderBy('id', 'DESC')->first();
        }

        return is_object($row) ? $row : null;
    }

    /** The payer's email: the transaction's, or the form's as Fluent Forms reads it. */
    public static function payer_email($entry_id)
    {
        $transaction = self::transaction($entry_id);
        if ($transaction && is_email((string) $transaction->payer_email)) {
            return (string) $transaction->payer_email;
        }
        $entry = self::entry($entry_id);
        if (! $entry) {
            return '';
        }
        $entry->response = json_decode((string) $entry->response, true);
        $email = PaymentHelper::getCustomerEmail($entry, self::form((int) $entry->form_id));

        return is_string($email) ? $email : '';
    }

    /** A note on the entry, which Fluent Forms shows its admins under the entry's Notes. */
    public static function note($entry_id, $message)
    {
        $entry = self::entry($entry_id);
        if (! $entry) {
            return;
        }
        $now = current_time('mysql');
        wpFluent()->table('fluentform_submission_meta')->insert([
            'response_id' => (int) $entry->id,
            'form_id' => (int) $entry->form_id,
            'meta_key' => '_notes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Fluent Forms' own table of an entry's notes, not post meta.
            'value' => sanitize_textarea_field($message),
            'status' => 'info',
            'user_id' => 0,
            'name' => 'Orboni',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** A processor bound to the entry: Fluent Forms' own steps for a payment, its hooks included. */
    private static function processor($entry_id)
    {
        $processor = new Orboni_FF_Processor;
        $processor->setSubmissionId((int) $entry_id);

        return $processor;
    }

    /**
     * One of the entry's sessions read back and applied, with the entry to
     * itself: the webhook, the payer's return and a check can land in the
     * same second, and a session read before the lock could be older than
     * what another request has applied. A step that fails is logged, and a
     * later call goes on from it; the event is taken only after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such entry) or
     *                                                        `gone` (Orboni has no such session); or, to be tried again, `busy`,
     *                                                        `unavailable` (Orboni did not answer) or `failed`. Then the session,
     *                                                        when it was read.
     */
    public static function sync($entry_id, $session_id, $event = '', $event_id = '')
    {
        $entry_id = (int) $entry_id;
        $lock = 'orboni_fluent_forms_lock_'.$entry_id;
        if (! Orboni_FF_Lock::take($lock)) {
            self::check_again($entry_id);

            return ['busy', null];
        }

        $session = null;
        try {
            $entry = self::entry($entry_id);
            if (! $entry) {
                return ['none', null];
            }

            $taken = self::json_meta($entry_id, self::META_EVENTS);
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $read = (new Orboni_FF_Api(Orboni_FF_Settings::secret_key()))->get_session($session_id);
            if (is_wp_error($read) && Orboni_FF_Checkout::not_found($read)) {
                // Another key's mode, a site moved: nothing can be paid on it, and nothing reads it again for that.
                Orboni_FF_Log::info(sprintf('Entry %d: Orboni has no session %s.', $entry_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_FF_Log::error(sprintf('Entry %d: could not read session %s: %s', $entry_id, $session_id, $read->get_error_message()));
                self::check_again($entry_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($entry_id, $session, $event);
            self::keep_watching($entry_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_list($entry_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_FF_Log::error(sprintf('Entry %d, session %s: %s Tried again later.', $entry_id, $session_id, $e->getMessage()));
            self::check_again($entry_id);

            return ['failed', $session];
        } finally {
            Orboni_FF_Lock::release($lock);
        }
    }

    /**
     * Read-backs for a new session: the entry is right even when no webhook
     * is set up and the payer never comes back, and a payment that arrives
     * up to a day after the page expired is still found.
     */
    public static function schedule($entry_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $entry_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($entry_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$entry_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$entry_id]);
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($entry_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $entry_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $entry_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the entry's newest page ended, for three days.
     * While money is on its way as last read back ({@see watched()}), for
     * as long as {@see keep_watching()} would read it: one read that fails
     * on day four must not end the watch, which only a read that worked
     * goes on with.
     */
    private static function check_again($entry_id)
    {
        $past = time() - (int) self::meta($entry_id, self::META_EXPIRES);
        if ($past < self::WATCH_DAYS * DAY_IN_SECONDS && self::watched($entry_id)) {
            self::add_check($entry_id, time() + self::back_off($past, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($entry_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /** One of the entry's pages, as last read back, has money on its way, held, or part paid while open, and the entry still waits. */
    private static function watched($entry_id)
    {
        if (! self::waiting_status(self::status($entry_id))) {
            return false;
        }
        foreach (self::states($entry_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A payment on its way, held for review, or part paid on a page still
     * open, for an entry still waiting: read back again, further apart the
     * longer ago its page ended, for 14 days, so it is recorded once final
     * (or accepted in the Orboni dashboard) even when no webhook comes.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_watching($entry_id, array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $on_its_way = in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
        if (! $on_its_way || ! self::belongs($entry_id, $session) || ! self::waiting_status(self::status($entry_id))) {
            return;
        }

        $since = time() - (int) ($session['expires_at'] ?? 0);
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($entry_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        }
    }

    /** A scheduled read-back: the entry's newest pages, the oldest of them first. */
    public static function check($entry_id)
    {
        $entry_id = (int) $entry_id;
        try {
            if (! self::entry($entry_id) || Orboni_FF_Settings::secret_key() === '') {
                return;
            }

            self::read_back($entry_id);
        } catch (Throwable $e) {
            // A read that failed before any page was asked: the next read-back is still set.
            Orboni_FF_Log::error(sprintf('Entry %d: the read-back failed: %s Tried again later.', $entry_id, $e->getMessage()));
            try {
                self::check_again($entry_id);
            } catch (Throwable $again) {
                // The database itself failing, say: nothing is set, and the cron callback ends quietly.
                Orboni_FF_Log::error(sprintf('Entry %d: the next read-back could not be set either: %s', $entry_id, $again->getMessage()));
            }
        }
    }

    /**
     * The entry's newest pages read back and applied now, the oldest of
     * them first.
     *
     * @return bool false when one of them could not be (Orboni did not
     *              answer, another request has the entry, a step failed)
     */
    public static function read_back($entry_id)
    {
        $read = true;
        foreach (array_slice(self::sessions($entry_id), -self::PAGES_READ) as $id) {
            [$result] = self::sync($entry_id, $id);
            $read = $read && in_array($result, ['applied', 'duplicate', 'gone'], true);
        }

        return $read;
    }

    /**
     * How far the entry's payment got, and the page that paid it; two
     * empty strings while none has.
     *
     * @return array{0: string, 1: string}
     */
    private static function step($entry_id)
    {
        $parts = explode(' ', self::meta($entry_id, self::META_STEP), 2);
        if (count($parts) !== 2 || ! in_array($parts[0], [self::PAYING, self::PAID, self::REVERSING, self::REVERSED_STEP], true)) {
            return ['', ''];
        }

        return $parts;
    }

    /** Paid or taken back, with a step Fluent Forms has not done yet. */
    public static function unfinished($entry_id)
    {
        return in_array(self::step($entry_id)[0], [self::PAYING, self::REVERSING], true);
    }

    /** @return array<string, string> by page */
    private static function states($entry_id)
    {
        return self::json_meta($entry_id, self::META_STATE);
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($entry_id, array $session)
    {
        $states = self::states($entry_id);
        $states[(string) $session['id']] = self::state($session);
        self::set_list($entry_id, self::META_STATE, $states);
    }

    /**
     * Money arrived, or is on its way, on one of the entry's pages: a
     * payment that marks the entry paid by itself once it is final. Part of
     * the amount on a page that closed does not: the site settles it.
     */
    public static function on_its_way($entry_id)
    {
        foreach (self::states($entry_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held', 'paid'], true) || ($payment === 'partially_paid' && $status !== 'expired')) {
                return true;
            }
        }

        return false;
    }

    /**
     * One of the entry's pages was paid in full, and the entry still waits:
     * that payment did not cover what the entry costs now. Not on its way.
     */
    public static function paid_short($entry_id)
    {
        return in_array('complete:paid', self::states($entry_id), true) && ! self::unfinished($entry_id) && self::waiting_status(self::status($entry_id));
    }

    /** One of the entry's pages closed with part of the amount paid: the payer is to settle it with the site. */
    public static function part_paid_closed($entry_id)
    {
        return in_array('expired:partially_paid', self::states($entry_id), true);
    }

    /**
     * The entry's newest page ended less than LATE_HOURS ago, or has not
     * ended: Orboni may still take a payment on it.
     */
    private static function late($entry_id)
    {
        return (int) self::meta($entry_id, self::META_EXPIRES) > time() - self::LATE_HOURS * HOUR_IN_SECONDS;
    }

    /**
     * An entry's payment status changed, through Fluent Forms' own step
     * (its admin's transaction editor, a gateway, another plugin): set to
     * Cancelled, its pages that can still be paid are closed.
     *
     * @param  string  $status
     * @param  object|false  $submission
     */
    public static function status_changed($status, $submission)
    {
        if ($status === 'cancelled' && is_object($submission) && ! empty($submission->id)) {
            self::close_pages((int) $submission->id, true);
        }
    }

    /**
     * A paid entry set back, just before Fluent Forms writes it: one this
     * plugin paid (its step `paid`), from Paid to a status that waits,
     * Cancelled or Failed. Fluent Forms' payment details (the entry's
     * transaction editor) post the whole transaction as the screen holds
     * it, its charge ID included: details opened before the payment was
     * recorded post another charge ID than the page that paid it, and set
     * back what they showed; details that post that page are a change on
     * purpose. Nothing is changed back: a note says so, and the site's
     * admin gets one email, unless it was on purpose. Not Refunded, which
     * nobody sets by mistake, and not this plugin's own change after money
     * left the chain, made while its step says so.
     *
     * @param  string  $status  the new payment status
     * @param  object|false  $submission  the entry as it is before the change
     */
    public static function set_back($status, $submission)
    {
        $status = (string) $status;
        if (! is_object($submission) || empty($submission->id) || (string) ($submission->payment_status ?? '') !== 'paid'
            || ! in_array($status, ['pending', 'processing', 'cancelled', 'failed'], true)) {
            return;
        }
        $entry_id = (int) $submission->id;
        try {
            [$step, $paid_by] = self::step($entry_id);
            if ($step !== self::PAID || $paid_by === '') {
                return;
            }
            $label = self::status_label($status);
            $saved = self::screen_charge();
            if ($saved !== null && $saved !== $paid_by) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's new payment status, e.g. "Pending", 3: the charge ID the payment details saved, or "none" */
                    __('This entry was paid with crypto (Orboni payment page %1$s), and its payment status has just been set to %2$s by its payment details, which were opened before the payment was recorded and saved after it: they saved the charge ID %3$s over the page that paid it. If that was not meant, set its payment status back to Paid and its charge ID to %1$s.', 'orboni-for-fluent-forms'),
                    $paid_by,
                    $label,
                    $saved !== '' ? $saved : __('(none)', 'orboni-for-fluent-forms')
                );
                self::note($entry_id, $text);
                self::alert($entry_id, 'set_back:'.$paid_by.':'.$status, $text);
            } elseif ($saved !== null) {
                self::note($entry_id, sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's new payment status, e.g. "Pending" */
                    __('This entry was paid with crypto (Orboni payment page %1$s), and its payment status has just been set to %2$s on its payment details.', 'orboni-for-fluent-forms'),
                    $paid_by,
                    $label
                ));
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's new payment status, e.g. "Pending" */
                    __('This entry was paid with crypto (Orboni payment page %1$s), and its payment status has just been set to %2$s by another change than its payment details (another plugin, or a change made on purpose). Check that it should not be Paid.', 'orboni-for-fluent-forms'),
                    $paid_by,
                    $label
                );
                self::note($entry_id, $text);
                self::alert($entry_id, 'set_back:'.$paid_by.':'.$status, $text);
            }
        } catch (Throwable $e) {
            // A listener of Fluent Forms': the change itself goes on.
            Orboni_FF_Log::error(sprintf('Entry %d: set to %s after it was paid, but that could not be noted: %s', $entry_id, $status, $e->getMessage()));
        }
    }

    /**
     * The charge ID that Fluent Forms' payment details save in this request,
     * as the screen held it; null outside that save.
     *
     * @return string|null
     */
    private static function screen_charge()
    {
        // phpcs:disable WordPress.Security.NonceVerification -- read inside Fluent Forms' own save of the payment details, which checked its nonce first.
        if (! wp_doing_ajax() || ! isset($_REQUEST['route'], $_REQUEST['transaction']) || $_REQUEST['route'] !== 'update_transaction' || ! is_array($_REQUEST['transaction'])) {
            return null;
        }
        $charge = isset($_REQUEST['transaction']['charge_id']) && is_string($_REQUEST['transaction']['charge_id']) ? sanitize_text_field(wp_unslash($_REQUEST['transaction']['charge_id'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification

        return $charge;
    }

    /**
     * An email to the site's admin address, once an entry and reason: what
     * needs their attention, and the entry's screen.
     *
     * @return bool whether it was sent now
     */
    private static function alert($entry_id, $reason, $text)
    {
        $entry_id = (int) $entry_id;
        $alerted = array_values(array_filter(self::json_meta($entry_id, self::META_ALERTED), 'is_string'));
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        self::set_list($entry_id, self::META_ALERTED, $alerted);

        $entry = self::entry($entry_id);
        $screen = $entry ? admin_url('admin.php?page=fluent_forms&route=entries&form_id='.(int) $entry->form_id.'#/entries/'.$entry_id) : admin_url('admin.php?page=fluent_forms');
        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: entry number */
                __('[%1$s] A crypto payment needs your attention: entry #%2$d', 'orboni-for-fluent-forms'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                $entry_id
            ), $text."\n\n".sprintf(
                /* translators: %s: the entry's screen in the admin */
                __('The entry: %s', 'orboni-for-fluent-forms'),
                $screen
            )."\n");
        } catch (Throwable $e) {
            // Another plugin's mailer: the note says it all the same.
            Orboni_FF_Log::error(sprintf('Entry %d: the email to the site\'s admin failed: %s', $entry_id, $e->getMessage()));

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: logged, and not tried again (the note, or the log, says it all the same).
            Orboni_FF_Log::error(sprintf('Entry %d: the email to the site\'s admin could not be sent (%s).', $entry_id, $reason));

            return false;
        }
        Orboni_FF_Log::info(sprintf('Entry %d: the site\'s admin was emailed (%s).', $entry_id, $reason));

        return true;
    }

    /**
     * Entries about to be deleted for good: their pages that can still be
     * paid are closed first, and their read-backs dropped. A deleted entry
     * has nowhere to keep a note, so only the log says what happened.
     *
     * @param  mixed  $entry_ids
     */
    public static function deleting($entry_ids, $form_id = 0)
    {
        foreach ((array) $entry_ids as $entry_id) {
            $entry_id = (int) $entry_id;
            if ($entry_id > 0 && self::sessions($entry_id) !== []) {
                self::close_pages($entry_id, false);
                wp_clear_scheduled_hook(self::CHECK_HOOK, [$entry_id]);
            }
        }
    }

    /**
     * A form about to be deleted with all its entries: the pages of those
     * that have one are closed first, as for an entry deleted.
     *
     * @param  int  $form_id
     */
    public static function form_deleting($form_id)
    {
        $rows = wpFluent()->table('fluentform_submission_meta')->where('form_id', (int) $form_id)
            ->where('meta_key', self::META_SESSIONS)->select(['response_id'])->get();
        foreach (self::rows($rows) as $row) {
            self::deleting([(int) $row->response_id], $form_id);
        }
    }

    /**
     * An entry no longer to be paid: its pages that can still be paid are
     * closed at Orboni — the open ones, and those that ran out less than a
     * day ago, on which Orboni would still complete a late payment. Money
     * that still arrives on a closed page is held for the site's review in
     * the Orboni dashboard, never completed; a page paid meanwhile stays
     * paid, and the webhook or a check says so on the entry.
     *
     * Never a page money is on its way to: closed, a payment sent in time
     * would be held too. Fluent Forms has changed the entry by now, so that
     * page is left as it is, and a note names it. Nor one that cannot be
     * read just now: a note asks to look at it, and nothing tries again. A
     * page seen run out, of an entry whose newest page ended over LATE_HOURS
     * ago, cannot be paid any more and is not asked about. Each page is
     * asked once, with a short wait: once Orboni is not reached, no other
     * page of that request is asked, and each page left unread gets its note.
     *
     * @param  bool  $notes  whether the entry stays to keep notes (a delete has none)
     */
    private static function close_pages($entry_id, $notes)
    {
        $entry_id = (int) $entry_id;
        if (self::sessions($entry_id) === [] || Orboni_FF_Settings::secret_key() === '') {
            return;
        }

        $say = static function ($message) use ($entry_id, $notes) {
            if ($notes) {
                self::note($entry_id, $message);
            } else {
                Orboni_FF_Log::error(sprintf('Entry %d, deleted: %s', $entry_id, $message));
            }
        };
        $api = new Orboni_FF_Api(Orboni_FF_Settings::secret_key(), true);
        $states = self::states($entry_id);
        $ended = ! self::late($entry_id);
        foreach (array_slice(self::sessions($entry_id), -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0)) {
                continue;
            }
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing to close.
                if (! Orboni_FF_Checkout::not_found($session)) {
                    Orboni_FF_Log::error(sprintf('Entry %d: session %s could not be read to close it: %s', $entry_id, $id, $session->get_error_message()));
                    $say(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This entry is no longer to be paid, but its Orboni payment page %s could not be checked, so it was not closed. Check it in the Orboni dashboard, and close it there if it can still be paid.', 'orboni-for-fluent-forms'),
                        $id
                    ));
                }

                continue;
            }
            // Not this site's (a copy of the site, its database and key, under another address): not its to close.
            if (! self::belongs($entry_id, $session)) {
                Orboni_FF_Log::error(sprintf('Entry %d: session %s is not this site\'s; not closed.', $entry_id, $id));
                if ($notes) {
                    self::foreign($entry_id, $session);
                }

                continue;
            }
            if (self::money_on_its_way($session)) {
                $say(sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('This entry is no longer to be paid, but money for it is on its way to, or has arrived on, its Orboni payment page %s, which was left as it is, so that payment is not held for review. Check it in the Orboni dashboard.', 'orboni-for-fluent-forms'),
                    $id
                ));

                continue;
            }
            if (! self::payable($session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_FF_Checkout::not_found($closed)) {
                    Orboni_FF_Log::error(sprintf('Entry %d: session %s could not be closed: %s', $entry_id, $id, $closed->get_error_message()));
                    $say(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This entry is no longer to be paid, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so it cannot be paid.', 'orboni-for-fluent-forms'),
                        $id
                    ));
                }

                continue;
            }
            // Orboni leaves a page it cannot close as it is: said only once it is closed.
            if (($closed['status'] ?? '') === 'expired' && ! empty($closed['closed_at'])) {
                $say(sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('Its Orboni payment page %s is closed, so it can no longer be paid. A payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-fluent-forms'),
                    $id
                ));
            }
        }
    }

    /**
     * A page Orboni may still complete a payment on: open, or ran out less
     * than LATE_HOURS ago and not closed since; not one held for the
     * site's review, which Orboni does not close.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return empty($session['needs_review']) && ($status === 'open'
            || ($status === 'expired' && empty($session['closed_at']) && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS));
    }

    /**
     * Money on its way on the page, at any age (processing), part of it on a
     * page still open, or all of it there and not recorded yet: a page that
     * is never closed.
     *
     * @param  array<string, mixed>  $session
     */
    private static function money_on_its_way(array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || ($status === 'complete' && $payment === 'paid');
    }

    /**
     * This entry's session: made for it by this site. The webhook checks the
     * same before reading anything back, and a session read back is checked
     * again here.
     *
     * @param  array<string, mixed>  $session
     */
    public static function belongs($entry_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && in_array($id, self::sessions($entry_id), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) (int) $entry_id
            && Orboni_FF_Settings::is_site(((array) ($session['metadata'] ?? []))['fluentforms_site'] ?? '');
    }

    /**
     * A page of this entry that nobody may be paying, as Orboni shows it
     * now: open, nothing paid, within its time, and no coin chosen on it. A
     * coin chosen means an address was shown, and the payer may have sent to
     * it from an exchange; Orboni's page chooses the coin by itself when it
     * offers only one.
     *
     * @param  mixed  $session
     */
    public static function untouched($entry_id, $session)
    {
        return is_array($session) && self::belongs($entry_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page of this entry, open with nothing paid, with a coin chosen on
     * it: the payer may be paying it.
     *
     * @param  mixed  $session
     */
    public static function picking($entry_id, $session)
    {
        return is_array($session) && self::belongs($entry_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the payer comes
     * back by it.
     */
    public static function spare($entry_id, $session_id)
    {
        $spared = array_values(array_filter(self::json_meta($entry_id, self::META_SPARED), 'is_string'));
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::set_list($entry_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /**
     * Whether the page asked the entry's whole total, in its currency: read
     * only, nothing noted. False when the entry costs more now.
     *
     * @param  array<string, mixed>  $session
     */
    public static function covered($entry_id, array $session)
    {
        $entry = self::entry($entry_id);
        if (! $entry) {
            return false;
        }
        $currency = strtoupper((string) $entry->currency);

        return strtoupper((string) ($session['currency'] ?? '')) === $currency
            && (int) ($session['amount_total'] ?? 0) >= Orboni_FF_Settings::minor((int) $entry->payment_total, $currency);
    }

    /**
     * The session is this entry's (its id among the entry's pages, the entry
     * as its reference) but names another site: this site's address changed
     * (http to https, a www) after the page was made. It is left alone, and
     * a note says why, once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function foreign($entry_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        if ($id === '' || ! in_array($id, self::sessions($entry_id), true) || (string) ($session['client_reference_id'] ?? '') !== (string) (int) $entry_id) {
            return;
        }
        $said = array_values(array_filter(self::json_meta($entry_id, self::META_FOREIGN), 'is_string'));
        if (in_array($id, $said, true)) {
            return;
        }
        $said[] = $id;
        self::set_list($entry_id, self::META_FOREIGN, $said);
        self::note($entry_id, sprintf(
            /* translators: %s: Orboni checkout session id */
            __('Orboni\'s payment page %s was made for this entry, but under another address of this site (the site\'s address changed since, from http to https or to or from www, say). It is left alone here; check it in the Orboni dashboard and mark the entry paid by hand if it was paid.', 'orboni-for-fluent-forms'),
            $id
        ));
        Orboni_FF_Log::error(sprintf('Entry %d: session %s was made under another address of this site; left alone.', (int) $entry_id, $id));
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($entry_id, array $session, $event = '')
    {
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($entry_id, $session)) {
            Orboni_FF_Log::error(sprintf('Entry %d: session %s is not this entry\'s; left alone.', $entry_id, $id));
            self::foreign($entry_id, $session);

            return;
        }

        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';

        [$step, $paid_by] = self::step($entry_id);
        if ($paid_by !== '') {
            self::follow($entry_id, $session, $event, $step, $paid_by);

            return;
        }

        if ((self::states($entry_id)[$id] ?? '') === $state) {
            return;
        }

        if (! self::waiting_status(self::status($entry_id))) {
            // Paid another way, refunded, cancelled or failed in the admin: not changed
            // by itself. Money that arrives anyway is said.
            if ($paid_here || in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
                self::left_alone($entry_id, $session);
            } else {
                self::vanished($entry_id, $session, __('This entry does not wait for it: nothing is to be sent back for it.', 'orboni-for-fluent-forms'));
            }
        } elseif ($paid_here) {
            if (! self::complete($entry_id, $session)) {
                return;
            }
        } else {
            self::note_unpaid($entry_id, $session);
        }

        self::set_state($entry_id, $session);
    }

    /**
     * Money arrived for an entry that is not waiting for it.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($entry_id, array $session)
    {
        $status = self::status($entry_id);
        $payment = (string) ($session['payment_status'] ?? '');
        if ($status === 'paid') {
            // Marked paid by hand, as an admin does who has seen this money, or paid another way.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this entry, which was marked paid by hand or paid another way before this payment was recorded. Check whether the payer also paid another way before sending anything back.', 'orboni-for-fluent-forms'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } else {
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the entry's payment status, e.g. "Cancelled" */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this entry, whose payment status is %3$s. It was left as it is: send the money back from your wallet, or record the payment by hand.', 'orboni-for-fluent-forms'),
                (string) $session['id'],
                self::money($session, 'amount_received'),
                self::status_label($status)
            );
            Orboni_FF_Log::error(sprintf('Entry %d: paid on session %s while %s.', $entry_id, $session['id'], $status));
        }
        self::note($entry_id, $text);
        // Money that came and is the site's to settle: held, part of it, or all of it.
        if (in_array($payment, ['held', 'partially_paid', 'paid'], true)) {
            self::alert($entry_id, 'alone:'.$session['id'].':'.$payment, $text);
        }
    }

    /**
     * Money a page had, on its way, held, part paid or paid short, that
     * Orboni now shows unpaid: it left the chain or never confirmed. Judged
     * by the page as just read; its state as last applied only says what
     * money was on it. A note, and one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $then  what it means for the entry
     * @return bool whether it was so
     */
    private static function vanished($entry_id, array $session, $then)
    {
        $id = (string) $session['id'];
        $was = (string) (explode(':', (string) (self::states($entry_id)[$id] ?? ''), 2)[1] ?? '');
        if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            return false;
        }
        $text = sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-fluent-forms'),
            $id
        ).' '.$then;
        self::note($entry_id, $text);
        Orboni_FF_Log::error(sprintf('Entry %d: the money on session %s (%s) is gone.', $entry_id, $id, $was));
        self::alert($entry_id, 'vanished:'.$id.':'.$was, $text);

        return true;
    }

    /** "Cancelled", "Refunded": Fluent Forms' name for a payment status. */
    private static function status_label($status)
    {
        $labels = PaymentHelper::getPaymentStatuses();

        return (string) ($labels[$status] ?? $status);
    }

    /**
     * The line for a session that has not paid the entry.
     *
     * @param  array<string, mixed>  $session
     */
    private static function note_unpaid($entry_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        switch ($payment) {
            case 'processing':
                self::note($entry_id, __('A payment is on the chain and waiting for confirmations. The entry will be marked paid by itself once it is final.', 'orboni-for-fluent-forms'));

                return;

            case 'partially_paid':
                self::note($entry_id, $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the payer (send the rest back or ask for the difference); Orboni will not complete this payment.', 'orboni-for-fluent-forms'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the payer for the rest.', 'orboni-for-fluent-forms'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::note($entry_id, sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this entry is marked paid.', 'orboni-for-fluent-forms'),
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;
        }

        self::vanished($entry_id, $session, __('The entry still waits for its payment.', 'orboni-for-fluent-forms'));

        if ($status === 'expired' && $payment === 'unpaid' && self::meta($entry_id, self::META_SESSION) === (string) $session['id']) {
            self::note($entry_id, __('The Orboni payment page expired with nothing paid. The entry stays Pending: the payer can pay it from the "Pay with crypto" link they were shown, or send the form again.', 'orboni-for-fluent-forms'));
        }
    }

    /**
     * Paid in full: the page that paid it saved first, then the entry
     * marked paid and Fluent Forms' actions run.
     *
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when Fluent Forms did not do a step
     */
    private static function complete($entry_id, array $session)
    {
        $id = (string) $session['id'];
        if (! self::covers($entry_id, $session)) {
            return true;
        }

        self::reach($entry_id, self::PAYING, $id);
        self::note($entry_id, self::paid_note($session));
        self::grant($entry_id, $session);

        return false;
    }

    /**
     * Whether the page asked the entry's whole total, in its currency. Not
     * when the entry costs more now: changed in the admin, or sent again
     * (Fluent Forms rewrites a Pending or Failed entry's items and total
     * when its form is sent again with the entry's hidden key). Said once
     * in a note when it does not.
     *
     * @param  array<string, mixed>  $session
     */
    private static function covers($entry_id, array $session)
    {
        if (self::covered($entry_id, $session)) {
            return true;
        }
        $entry = self::entry($entry_id);
        $currency = strtoupper((string) $entry->currency);
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $due = Orboni_FF_Settings::minor((int) $entry->payment_total, $currency);

        if ((self::states($entry_id)[(string) $session['id']] ?? '') !== self::state($session)) {
            self::note($entry_id, sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the entry's total, with its currency */
                __('Orboni completed a payment of %1$s, but this entry totals %2$s. Check it before marking the entry paid by hand.', 'orboni-for-fluent-forms'),
                Orboni_FF_Settings::format_minor($asked, $asked_in),
                Orboni_FF_Settings::format_minor($due, $currency)
            ));
            Orboni_FF_Log::error(sprintf('Entry %d: session %s paid %d %s, the entry totals %d %s.', $entry_id, (string) $session['id'], $asked, $asked_in, $due, $currency));
        }

        return false;
    }

    /**
     * What is left of a paid entry: the transaction and the entry Paid (each
     * through Fluent Forms' own step, which fires its hooks), the paid total,
     * then its actions, once.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($entry_id, array $session)
    {
        $id = (string) $session['id'];
        $transaction = self::transaction($entry_id);
        if (! $transaction) {
            throw new RuntimeException('The entry has no transaction of this method.');
        }
        $transaction_id = (int) $transaction->id;
        $processor = self::processor($entry_id);

        if ((string) $transaction->status !== 'paid' || (string) $transaction->charge_id !== $id) {
            // The page that paid it, where Fluent Forms shows a payment's reference.
            $processor->updateTransaction($transaction_id, [
                'charge_id' => $id,
                'payment_mode' => empty($session['livemode']) ? 'test' : 'live',
                'payment_note' => (string) wp_json_encode(self::payment_summary($session)),
            ]);
        }
        if (self::status($entry_id) !== 'paid') {
            $processor->forget();
            $processor->changeSubmissionPaymentStatus('paid');
        }
        if ((string) self::transaction($entry_id)->status !== 'paid') {
            $processor->forget();
            $processor->changeTransactionStatus($transaction_id, 'paid');
        }
        $processor->forget();
        $processor->recalculatePaidTotal();

        if (self::status($entry_id) !== 'paid' || (string) self::transaction($entry_id)->status !== 'paid') {
            throw new RuntimeException('Fluent Forms did not mark the entry paid.');
        }

        self::run_actions($entry_id, $processor);

        self::settle($entry_id, self::PAID, $session);
        Orboni_FF_Log::info(sprintf('Entry %d: paid by session %s.', $entry_id, $id));
    }

    /**
     * Fluent Forms' actions for a paid entry (its emails, integrations, the
     * confirmation), as its Stripe checkout runs them: once. When they began
     * in an earlier request that stopped inside them, they are not run
     * again: what ran is not known, and a second email is worse than a
     * note asking to check.
     */
    private static function run_actions($entry_id, Orboni_FF_Processor $processor)
    {
        if (Helper::getSubmissionMeta((int) $entry_id, 'is_form_action_fired') === 'yes') {
            return;
        }

        $began = self::meta($entry_id, self::META_ACTIONS);
        if ($began === 'began') {
            Helper::setSubmissionMeta((int) $entry_id, 'is_form_action_fired', 'yes');
            self::set_meta($entry_id, self::META_ACTIONS, 'ended');
            self::note($entry_id, __('Fluent Forms\' actions for this paid entry (its emails and integrations) began in an earlier request that stopped before they ended. They are not run again: check which of them reached their destination.', 'orboni-for-fluent-forms'));
            Orboni_FF_Log::error(sprintf('Entry %d: its actions had begun in a request that stopped; not run again.', $entry_id));

            return;
        }
        if ($began === 'ended') {
            return;
        }

        // A double opt-in still to be confirmed: its confirmation runs them, as after Stripe's checkout.
        $entry = self::entry($entry_id);
        if ($entry && (string) $entry->status === 'unconfirmed' && Helper::getSubmissionMeta((int) $entry_id, '_double_optin_hash')) {
            if (self::meta($entry_id, self::META_ACTIONS) !== 'waits') {
                self::set_meta($entry_id, self::META_ACTIONS, 'waits');
                self::note($entry_id, __('Paid. The form\'s emails and integrations run once the payer confirms their email address (double opt-in).', 'orboni-for-fluent-forms'));
            }

            return;
        }

        self::set_meta($entry_id, self::META_ACTIONS, 'began');
        if (self::meta($entry_id, self::META_ACTIONS) !== 'began') {
            throw new RuntimeException('The mark that the entry\'s actions began was not saved.');
        }
        // Away from the payer (a webhook, a scheduled check), Fluent Forms' steps are told so as
        // after a gateway's notification: its own read the same flag, and an add-on registering
        // the payer leaves their sign-in to their return, which carries the transaction's key.
        $notify = ! self::$payer && ! isset($_REQUEST['fluentform_payment_api_notify']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only whether Fluent Forms' own flag is there.
        if ($notify) {
            $_REQUEST['fluentform_payment_api_notify'] = '1';
        }
        try {
            $processor->forget();
            $processor->completePaymentSubmission(false);
        } finally {
            if ($notify) {
                unset($_REQUEST['fluentform_payment_api_notify']);
            }
        }
        self::set_meta($entry_id, self::META_ACTIONS, 'ended');
    }

    /**
     * What is left of taking a paid entry back: the transaction and the
     * entry Failed, and the paid total.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function take_back($entry_id, array $session)
    {
        $transaction = self::transaction($entry_id);
        $processor = self::processor($entry_id);
        if ($transaction && (string) $transaction->status === 'paid') {
            $processor->changeTransactionStatus((int) $transaction->id, 'failed');
        }
        if (self::status($entry_id) === 'paid') {
            $processor->forget();
            $processor->changeSubmissionPaymentStatus('failed');
        }
        $processor->forget();
        $processor->recalculatePaidTotal();

        $transaction = self::transaction($entry_id);
        if (self::status($entry_id) === 'paid' || ($transaction && (string) $transaction->status === 'paid')) {
            throw new RuntimeException('Fluent Forms did not take the reversed payment back.');
        }

        self::settle($entry_id, self::REVERSED_STEP, $session);
    }

    /** @throws RuntimeException when it was not saved */
    private static function reach($entry_id, $step, $session_id)
    {
        $value = $step.' '.$session_id;
        self::set_meta($entry_id, self::META_STEP, $value);
        if (self::meta($entry_id, self::META_STEP) !== $value) {
            throw new RuntimeException('The entry\'s step was not saved.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($entry_id, $step, array $session)
    {
        self::reach($entry_id, $step, (string) $session['id']);
        self::set_state($entry_id, $session);
        self::schedule_at((int) $entry_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * An entry a page paid: the rest of a step that failed, its money gone
     * or back, and money on another page.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the entry's payment got
     * @param  string  $paid_by  the page that paid it
     *
     * @throws RuntimeException when Fluent Forms did not do a step
     */
    private static function follow($entry_id, array $session, $event, $step, $paid_by)
    {
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($entry_id)[$id] ?? '') !== $state;
        $status = self::status($entry_id);

        if ($paid_by === $id) {
            $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
            $grant = $paid_here && in_array($step, [self::PAYING, self::REVERSING, self::REVERSED_STEP], true);
            $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID], true)));

            if (! in_array($status, ['pending', 'processing', 'paid', 'failed'], true)) {
                // Refunded or cancelled by an admin meanwhile: left so. Money that came
                // back, or left, is said, before anyone sends back what never came.
                if ($grant && $new) {
                    self::left_alone($entry_id, $session);
                    self::set_state($entry_id, $session);
                } elseif ($left && $new) {
                    $text = sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this entry left the chain (a reorganisation or a double spend); %s still counts as received. The entry was left as it is.', 'orboni-for-fluent-forms'),
                        self::money($session, 'amount_received')
                    );
                    self::note($entry_id, $text);
                    self::set_state($entry_id, $session);
                    Orboni_FF_Log::error(sprintf('Entry %d: payment reversed on session %s, the entry left as it is.', $entry_id, $id));
                    self::alert($entry_id, 'reversed:'.$id, $text);
                }
            } elseif ($grant && ! self::covers($entry_id, $session)) {
                // Paid again, or a step left to do, on an entry that costs more now: left to the site.
                self::set_state($entry_id, $session);
            } elseif ($grant) {
                if ($step !== self::PAYING) {
                    self::note($entry_id, sprintf(
                        /* translators: %s: Orboni session id */
                        __('Orboni shows session %s paid in full again: the entry is marked paid again.', 'orboni-for-fluent-forms'),
                        $id
                    ));
                    self::reach($entry_id, self::PAYING, $id);
                }
                self::grant($entry_id, $session);
            } elseif ($take_back) {
                if ($step !== self::REVERSING) {
                    $text = sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this entry left the chain (a reorganisation or a double spend); %s still counts as received. The entry is marked Failed until the Orboni dashboard shows it paid again. The emails and integrations that ran when it was paid are not undone.', 'orboni-for-fluent-forms'),
                        self::money($session, 'amount_received')
                    );
                    self::note($entry_id, $text);
                    Orboni_FF_Log::error(sprintf('Entry %d: payment reversed on session %s.', $entry_id, $id));
                    self::reach($entry_id, self::REVERSING, $id);
                    self::alert($entry_id, 'reversed:'.$id, $text);
                }
                self::take_back($entry_id, $session);
            }

            if ($event === self::EXTRA) {
                $text = sprintf(
                    /* translators: %s: the amount received in all, with its currency */
                    __('More money arrived after this entry was paid: %s received in all. Orboni does not complete a payment twice; send the difference back from your wallet if the payer asks.', 'orboni-for-fluent-forms'),
                    self::money($session, 'amount_received')
                );
                self::note($entry_id, $text);
                self::alert($entry_id, 'extra:'.$id.':'.self::money($session, 'amount_received'), $text);
            }

            return;
        }

        if ($paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && in_array($status, ['pending', 'processing', 'failed'], true)) {
                // The money that paid it first is gone: this pays it now.
                if (self::complete($entry_id, $session)) {
                    self::set_state($entry_id, $session);
                }

                return;
            }

            // Another of the entry's sessions paid too.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('This entry was already paid, and another payment page (%1$s) was paid as well: %2$s. Send it back to the payer from your wallet.', 'orboni-for-fluent-forms'),
                $id,
                self::money($session, 'amount_received')
            );
            self::note($entry_id, $text);
            self::set_state($entry_id, $session);
            Orboni_FF_Log::error(sprintf('Entry %d: paid twice, again by session %s.', $entry_id, $id));
            self::alert($entry_id, 'paid_twice:'.$id, $text);
        } elseif ($new) {
            self::money_elsewhere($entry_id, $session, $step);
        }
    }

    /**
     * Money on its way, held for review, or part of a payment, on another
     * page of an entry a page paid: a note, once a page and kind, and one
     * email when something is to be done (held money, part of it to send
     * back, money that left the chain); money on its way gets a note only.
     * When a payment in full there would still pay the entry (taken back
     * after the money that paid it left the chain, and still to be paid),
     * part paid on the page still open is said as such: the page asks for
     * the rest, and nothing is to be sent back yet; held money is said to
     * pay it once accepted. What completes is left to its own handling:
     * "paid as well", or the entry's payment. The page's state is kept, so
     * money that later leaves the chain there is seen.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the entry's payment got
     */
    private static function money_elsewhere($entry_id, array $session, $step)
    {
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        $status = self::status($entry_id);
        // Taken back after the money that paid it left the chain: a payment in full here still pays it.
        $waits = in_array($step, [self::REVERSING, self::REVERSED_STEP], true) && in_array($status, ['pending', 'processing', 'failed'], true);
        if ($payment === 'unpaid') {
            // What was on that page left the chain or never confirmed: said, and nothing more to look for there. Not
            // counted for the entry otherwise, whatever its status (one set back to Pending after another page paid
            // it included).
            $then = $waits ? __('The entry still waits for its payment.', 'orboni-for-fluent-forms') : __('It was not counted for this entry: nothing is to be sent back for it.', 'orboni-for-fluent-forms');
            if (self::vanished($entry_id, $session, $then)) {
                self::set_state($entry_id, $session);
            }

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }
        $kind = static function ($page, $payment) use ($waits) {
            if ($payment === 'processing' || $payment === 'held') {
                return $payment;
            }

            return $payment === 'partially_paid' ? ($page === 'open' && $waits ? 'asks' : 'back') : '';
        };
        [$was_status, $was_payment] = array_pad(explode(':', (string) (self::states($entry_id)[$id] ?? ''), 2), 2, '');
        $now = $kind((string) ($session['status'] ?? ''), $payment);
        // Said once a kind: part paid while the page was open, then when it closed, is said again only when it changes what to do.
        if ($kind($was_status, $was_payment) !== $now) {
            $label = self::status_label($status);
            if ($now === 'processing') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's payment status, e.g. "Paid" */
                    __('A payment is on its way to Orboni payment page %1$s of this entry, whose payment status is %2$s.', 'orboni-for-fluent-forms'),
                    $id,
                    $label
                ).' '.($waits
                    ? __('Once it is final, it pays this entry.', 'orboni-for-fluent-forms')
                    : __('It does not pay this entry: once it is final, a note here says so.', 'orboni-for-fluent-forms'));
            } elseif ($now === 'held' && $waits) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's payment status, e.g. "Failed", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this entry, whose payment status is %2$s: %3$s, held for your review in the Orboni dashboard. Accepted there, it pays this entry.', 'orboni-for-fluent-forms'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's payment status, e.g. "Paid", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this entry, whose payment status is %2$s: %3$s, held for your review in the Orboni dashboard. Decide there, and send it back to the payer from your wallet if they paid twice.', 'orboni-for-fluent-forms'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'asks') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's payment status, e.g. "Failed", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this entry, whose payment status is %2$s: %3$s of %4$s. The page asks the payer for the rest, and a payment in full there pays this entry: nothing is to be sent back yet.', 'orboni-for-fluent-forms'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the entry's payment status, e.g. "Paid", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this entry, whose payment status is %2$s: %3$s of %4$s. It does not pay this entry: send it back to the payer from your wallet.', 'orboni-for-fluent-forms'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($entry_id, $text);
            Orboni_FF_Log::error(sprintf('Entry %d: money %s on session %s of an entry another page paid.', $entry_id, $payment, $id));
            if ($now === 'back' || $now === 'held') {
                // Money to settle: on its way is emailed only if it then leaves the chain ({@see vanished()}) or lands.
                self::alert($entry_id, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($entry_id, $session);
    }

    /**
     * What the transaction keeps of the payment: the coin, its amount and
     * network, and whether it came late.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function payment_summary(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];

        return array_filter([
            'orboni_session' => (string) $session['id'],
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'network' => isset($payment['chain']) ? self::chain($payment) : null,
            'received' => self::money($session, 'amount_received'),
            'paid_late' => ! empty($session['paid_late']) ? true : null,
            'test' => empty($session['livemode']) ? true : null,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-fluent-forms') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-fluent-forms') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-fluent-forms'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chain($payment),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-fluent-forms'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /** "TRON", "BNB Chain". @param  array<string, mixed>  $payment */
    private static function chain(array $payment)
    {
        $chain = (string) ($payment['chain'] ?? '');

        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_FF_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
