<?php

// Deleted from the Plugins screen: the payment method's settings go (the
// secret key with them). Entries keep their notes, transactions and
// Orboni's session ids, which are the site's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('fluentform_payment_settings_orboni');

wp_unschedule_hook('orboni_fluent_forms_check_entry');
