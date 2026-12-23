<?php
/*
Plugin Name:  Mellon-Auth
Plugin URI:   https://www.laltrello.com
Description:  A plugin to utilize mod_auth_mellon for WordPress authentication
Version:      1.2.0
Author:       Rob Laltrello
Author URI:   https://www.laltrello.com/
License:      GPL2
Update URI:   false
*/

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/Mellon-Auth-Settings.php';

class MellonAuth {

    public function __construct() {
        // Only hook into the authentication flow
        add_filter('authenticate', array($this, 'mellon_authenticate'), 10, 3);
    }

    public function mellon_authenticate($user, $username, $password) {
        // 1. Bail if Mellon variables are missing (not an SSO attempt)
        if (empty($_SERVER['MELLON_email'])) {
            return $user; 
        }

        // 2. Fetch Settings
        $options = get_option('mellon_auth_option_name');
        $create_enabled = isset($options['create_new_user']) && $options['create_new_user'] == 1;
        $allowed_domains_raw = $options['domain_names'] ?? '';
        $redirect_pref = $options['redirect_location'] ?? 'site';

        // 3. Sanitize data from $_SERVER
        $mellon_email = sanitize_email($_SERVER['MELLON_email']);
        $mellon_fname = sanitize_text_field($_SERVER['MELLON_fname'] ?? '');
        $mellon_lname = sanitize_text_field($_SERVER['MELLON_lname'] ?? '');

        // 4. Domain Whitelist Check
        $tmp = explode('@', $mellon_email);
        $user_domain = strtolower(end($tmp));
        $is_allowed = false;

        if (empty($allowed_domains_raw)) {
            $is_allowed = true; // Fail-open per original design
        } else {
            // Trim whitespace and lowercase for strict comparison
            $domain_array = array_map('trim', explode(',', strtolower($allowed_domains_raw)));
            if (in_array($user_domain, $domain_array)) {
                $is_allowed = true;
            }
        }

        if (!$is_allowed) {
            return new WP_Error('denied_domain', "<strong>SSO Error</strong>: Your domain ($user_domain) is not authorized.");
        }

        // 5. Check for existing user
        $wp_user = get_user_by('email', $mellon_email);

        // 6. Create user if they don't exist
        if (!$wp_user && $create_enabled) {
            $user_id = wp_insert_user(array(
                'user_login'   => $mellon_email,
                'user_email'   => $mellon_email,
                'first_name'   => $mellon_fname,
                'last_name'    => $mellon_lname,
                'display_name' => trim("$mellon_fname $mellon_lname"),
                'role'         => 'subscriber',
                'user_pass'    => wp_generate_password()
            ));

            if (is_wp_error($user_id)) {
                return $user_id;
            }

            // Multisite: Add to current blog
            if (is_multisite()) {
                add_user_to_blog(get_current_blog_id(), $user_id, 'subscriber');
            }

            $wp_user = get_user_by('id', $user_id);
        }

        // 7. Final Auth & Redirect
        if ($wp_user && !is_wp_error($wp_user)) {
            wp_set_auth_cookie($wp_user->ID, true);
            // Respect disabled accounts: WordPress and security plugins hook in here
            $wp_user = apply_filters('wp_authenticate_user', $wp_user, '');
            if (is_wp_error($wp_user)) {
                return $wp_user;
            }
            if (is_multisite() && is_user_spammy($wp_user)) {
                return new WP_Error('spammer_account', '<strong>SSO Error</strong>: This account is disabled.');
            }

            // Session cookie (ends with the browser session or after 2 days), not a 14-day one
            wp_set_auth_cookie($wp_user->ID, false);
            // Lets audit logs and other plugins see the login
            do_action('wp_login', $wp_user->user_login, $wp_user);

            // Return people to the page they came from, on this site only
            $default = ($redirect_pref === 'admin') ? admin_url() : home_url();
            $asked = isset($_REQUEST['redirect_to']) ? (string) wp_unslash($_REQUEST['redirect_to']) : '';
            $target = apply_filters('login_redirect', $asked !== '' ? $asked : $default, $asked, $wp_user);
            wp_safe_redirect(wp_validate_redirect($target, $default));
            exit;
        }

        return $user;
    }
}

new MellonAuth();
