<?php
/*
 * Settings for the oobe.ca contact form on cPanel.
 *
 * 1. Copy this file to your cPanel home folder:
 *        /home/<cpanel-user>/oobe-config.php
 *    (never inside public_html or the site's own folder)
 * 2. Fill in the two keys. In cPanel File Manager: right-click > Edit.
 * 3. Set its permissions to 600 (right-click > Change Permissions).
 */
return [
    // Resend API key (resend.com > API Keys). Use a "Sending access" key limited to oobe.ca.
    'resend_api_key' => '',

    // Cloudflare Turnstile secret key (Cloudflare > Turnstile > the oobe.ca widget > Settings).
    'turnstile_secret_key' => '',

    // Who receives the form, and who it is sent from (a sender on a domain verified in Resend).
    'contact_to' => 'info@oobe.ca',
    'contact_from' => 'OOBE Website <website@oobe.ca>',

    // Sites the form may be sent from. Must match the hostnames on the Turnstile widget.
    'hostnames' => ['oobe.ca', 'www.oobe.ca'],

    // Only while testing on the host's temporary address before DNS moves: add that hostname
    // here (for example 'server123.hostname.com'). Remove it again after the switch.
    // 'test_hostnames' => [],

    // Folder for the rate limit counters, outside public_html. Created automatically.
    // Default: /home/<cpanel-user>/oobe-data (your home folder)
    // 'data_dir' => '/home/<cpanel-user>/oobe-data',
];
