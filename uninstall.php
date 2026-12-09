<?php

// Deleted from the Plugins screen: the payment method's settings go (the
// secret key with them), its read-backs, and the locks an interrupted
// request left. Entries keep their notes, transactions and Orboni's session
// ids, which are the site's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('fluentform_payment_settings_orboni');

wp_unschedule_hook('orboni_fluent_forms_check_entry');

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the locks are kept outside the options' cache.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_fluent_forms_lock_').'%'));
