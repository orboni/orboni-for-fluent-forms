<?php

defined('ABSPATH') || exit;

/**
 * `POST /wp-json/orboni-fluent-forms/v1/webhook`: Orboni's events for this
 * site. The signature is checked, the event matched to its entry, and the
 * session read back from Orboni before anything changes — the entry follows
 * the session as it is now, never an old event's copy of it.
 *
 * Its own route, not Fluent Forms' payment listener
 * (`?fluentform_payment_api_notify=1`): that one exists only while Fluent
 * Forms' payment module is switched on, and without it WordPress answers
 * the home page with a 200, which Orboni would count as an event taken.
 *
 * Answers: 200 for an event taken or one that is not this site's (Orboni
 * sends every event of a project to each of its endpoints, and a non-2xx
 * would be sent again for days); 401 for a bad signature; 400 for a body that
 * is no event; 503 while the site cannot decide yet (no signing secret saved,
 * Orboni not answering, the entry busy) — Orboni retries it later.
 */
class Orboni_FF_Webhook
{
    /** Apart from the other Orboni plugins' routes: a site may run several. */
    public const ROUTE_NAMESPACE = 'orboni-fluent-forms/v1';

    public const ROUTE = '/webhook';

    public static function register()
    {
        add_action('rest_api_init', static function () {
            register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
                'methods' => 'POST',
                'callback' => [self::class, 'handle'],
                // Orboni's server, not a signed-in user: the signature is the check.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    /** The address to add in the Orboni dashboard; with plain permalinks, its `?rest_route=` form. */
    public static function url()
    {
        return rest_url(self::ROUTE_NAMESPACE.self::ROUTE);
    }

    public static function handle(WP_REST_Request $request)
    {
        $secret = Orboni_FF_Settings::webhook_secret();
        $key = Orboni_FF_Settings::secret_key();
        if ($secret === '' || $key === '') {
            return self::answer(503, 'not_configured');
        }

        $body = (string) $request->get_body();
        if (! Orboni_FF_Signature::verify($secret, $body, $request->get_header('webhook_signature'))) {
            // Anyone can post here: written only with the debug log on, so nobody fills the log.
            Orboni_FF_Log::info('Webhook refused: the signature does not match this site\'s signing secret.');

            return self::answer(401, 'bad_signature');
        }

        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['type'] ?? null) || ! is_array($event['data']['object'] ?? null)) {
            return self::answer(400, 'bad_event');
        }

        $type = $event['type'];
        $object = $event['data']['object'];
        if (strpos($type, 'checkout.session.') !== 0) {
            return self::answer(200, 'ignored');
        }

        $id = (string) ($object['id'] ?? '');
        $reference = (string) ($object['client_reference_id'] ?? '');
        $site = (string) (((array) ($object['metadata'] ?? []))['fluentforms_site'] ?? '');
        if (preg_match(Orboni_FF_Api::SESSION_ID, $id) !== 1 || ! ctype_digit($reference) || $site !== Orboni_FF_Settings::site_key()) {
            // Another site's, or a payment link's: not ours to act on.
            return self::answer(200, 'ignored');
        }

        if (! Orboni_FF_Entries::entry((int) $reference) || ! in_array($id, Orboni_FF_Entries::sessions((int) $reference), true)) {
            Orboni_FF_Log::info(sprintf('Webhook %s for session %s: no entry of this site has it.', $type, $id));

            return self::answer(200, 'ignored');
        }

        // What the site prints while the entry changes is held back: it would go out
        // before this answer's status, and a 503 sent as a 200 is a retry lost. Fluent
        // Forms prints a failed database query's error while WP_DEBUG is on.
        ob_start();
        try {
            [$result] = Orboni_FF_Entries::sync((int) $reference, $id, $type, (string) ($event['id'] ?? ''));
        } finally {
            $printed = (string) ob_get_clean();
        }
        if ($printed !== '') {
            Orboni_FF_Log::error(sprintf('Webhook %s, entry %d: %d bytes the site printed meanwhile were not sent with the answer.', $type, $reference, strlen($printed)));
        }
        Orboni_FF_Log::info(sprintf('Webhook %s, entry %d: %s.', $type, $reference, $result));

        // Not all done: Orboni sends it again.
        if (in_array($result, ['busy', 'unavailable', 'failed'], true)) {
            return self::answer(503, $result);
        }

        return self::answer(200, $result === 'applied' ? 'received' : $result);
    }

    private static function answer($code, $result)
    {
        return new WP_REST_Response(['result' => $result], $code);
    }
}
