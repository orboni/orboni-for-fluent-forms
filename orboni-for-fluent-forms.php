<?php

/**
 * Plugin Name:       Orboni for Fluent Forms
 * Plugin URI:        https://orboni.com/docs/fluent-forms
 * Description:       Take payments, orders and donations through Fluent Forms in crypto — USDT, USDC, BTC, ETH and more — paid straight to your own wallets. A payment method for Fluent Forms' Payment Method field; Orboni never holds your money.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  fluentform
 * Author:            Orboni
 * Author URI:        https://orboni.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orboni-for-fluent-forms
 */
defined('ABSPATH') || exit;

use FluentForm\App\Helpers\Helper;

define('ORBONI_FF_VERSION', '1.0.0');
define('ORBONI_FF_FILE', __FILE__);
define('ORBONI_FF_DIR', plugin_dir_path(__FILE__));
define('ORBONI_FF_URL', plugin_dir_url(__FILE__));

/**
 * The Fluent Forms this is written against: 6.0 is the first whose free
 * plugin carries the payment module (its processors, transactions and
 * payment statuses) that third-party payment methods build on, and 6.0.4
 * the first that says when a form is deleted with its entries, whose
 * payment pages are closed then.
 */
define('ORBONI_FF_MIN_FLUENT_FORMS', '6.0.4');

/** The plugin's classes, loaded when first named. Two extend Fluent Forms' own, so they are named only once Fluent Forms is there. */
spl_autoload_register(static function ($class) {
    if (strpos($class, 'Orboni_FF_') !== 0) {
        return;
    }
    $file = ORBONI_FF_DIR.'includes/class-'.str_replace('_', '-', strtolower($class)).'.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

// Fluent Forms is loaded by now; its payment module starts on `plugins_loaded` (6.0) or `init` (6.1 and later).
add_action('plugins_loaded', 'orboni_ff_init', 20);

/** Hooks in once Fluent Forms 6.0.4 or later is there, with its payment module able to run. */
function orboni_ff_init()
{
    if (! defined('FLUENTFORM_VERSION') || version_compare(FLUENTFORM_VERSION, ORBONI_FF_MIN_FLUENT_FORMS, '<')
        || ! class_exists('FluentForm\App\Modules\Payments\PaymentMethods\BaseProcessor')
        || ! class_exists('FluentForm\App\Modules\Payments\PaymentMethods\BasePaymentMethod')) {
        add_action('admin_notices', 'orboni_ff_missing_notice');

        return;
    }
    // Fluent Forms Pro older than Fluent Forms' own minimum keeps its old payment module, which this is not written for.
    if (! Helper::isPaymentCompatible()) {
        add_action('admin_notices', 'orboni_ff_pro_notice');

        return;
    }

    Orboni_FF_Plugin::register();
}

/** Whether the Plugins screen is open, to whoever can activate plugins: the only place this plugin's notices show. */
function orboni_ff_on_plugins_screen()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    return $screen && $screen->id === 'plugins' && current_user_can('activate_plugins');
}

/** Shown on the Plugins screen only, while Fluent Forms is missing or older than 6.0.4. */
function orboni_ff_missing_notice()
{
    if (! orboni_ff_on_plugins_screen()) {
        return;
    }

    echo '<div class="notice notice-warning"><p>'.esc_html(sprintf(
        /* translators: %s: the least Fluent Forms version, e.g. 6.0.4 */
        __('Orboni for Fluent Forms needs Fluent Forms %s or later, active.', 'orboni-for-fluent-forms'),
        ORBONI_FF_MIN_FLUENT_FORMS
    )).'</p></div>';
}

/** Shown on the Plugins screen only, while Fluent Forms Pro is too old for Fluent Forms' payment module. */
function orboni_ff_pro_notice()
{
    if (! orboni_ff_on_plugins_screen()) {
        return;
    }

    echo '<div class="notice notice-warning"><p>'.esc_html__('Orboni for Fluent Forms needs Fluent Forms Pro to be updated: Fluent Forms runs its payments only with a Pro as new as itself.', 'orboni-for-fluent-forms').'</p></div>';
}

add_filter('plugin_action_links_'.plugin_basename(__FILE__), static function ($links) {
    $url = admin_url('admin.php?page=fluent_forms_settings#payments/payment_methods');
    array_unshift($links, '<a href="'.esc_url($url).'">'.esc_html__('Settings', 'orboni-for-fluent-forms').'</a>');

    return $links;
});
