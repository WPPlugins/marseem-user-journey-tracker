<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin Name: Marseem User Journey Tracker
 * Description: Tracks visitor page views and time spent on pages.
 * Version: 4.4.2
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Marseem
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: marseem-user-journey-tracker
 *
 * IMPORTANT:
 * - Page Views are identified by a unique browser-generated visit_id.
 * - Repeated Page View requests for the same visit_id update the same row.
 * - Page View rows are NOT created through the general event endpoint.
 */

/* =========================================================
   PLUGIN CONSTANTS
========================================================= */

if (!defined('MARSEEM_TRACKER_DIR')) {
    define('MARSEEM_TRACKER_DIR', plugin_dir_path(__FILE__));
}

if (!defined('MARSEEM_TRACKER_URL')) {
    define('MARSEEM_TRACKER_URL', plugin_dir_url(__FILE__));
}

/* =========================================================
   DB TABLE
========================================================= */

function marseem_tracker_table_name() {
    global $wpdb;

    return $wpdb->prefix . 'marseem_tracker_log';
}

/**
 * Normalize legacy event labels after upgrading to Lite 4.3.4.
 * This changes display labels only; it does not remove activity records.
 */
function marseem_tracker_migrate_action_labels_435() {
    global $wpdb;
    if (get_option('marseem_tracker_action_labels_migrated_435')) {
        return;
    }

    $table_name = marseem_tracker_table_name();
    $table_exists = $wpdb->get_var(
        $wpdb->prepare('SHOW TABLES LIKE %s', $table_name)
    );
    if ($table_exists !== $table_name) {
        return;
    }

    $labels = [
        'Add to Plane' => 'Add to Cart',
        'Remove from Plane' => 'Remove from Cart',
        'Add to Booking List' => 'Add to Wishlist',
        'Remove from Booking List' => 'Remove from Wishlist',
        'Request Placed' => 'Order Placed',
        'Place Request' => 'Order Placed',
        'Place Requested' => 'Order Placed',
    ];

    foreach ($labels as $old_label => $new_label) {
        $wpdb->update(
            $table_name,
            ['action' => $new_label],
            ['action' => $old_label],
            ['%s'],
            ['%s']
        );
    }

    foreach (['Request Received', 'Request Recived'] as $old_title) {
        $wpdb->update(
            $table_name,
            ['page_title' => 'Order Received'],
            ['page_title' => $old_title],
            ['%s'],
            ['%s']
        );
    }

    update_option('marseem_tracker_action_labels_migrated_435', 1, false);
}
add_action('admin_init', 'marseem_tracker_migrate_action_labels_435');


/**
 * Decode repeatedly-escaped titles before displaying them. Some page titles were
 * saved with WordPress/HTML entities already encoded, so a single decode leaves
 * strings such as "Between Ice &amp;#038; Water" partially encoded.
 */
function marseem_tracker_decode_title($value) {
    $value = (string) $value;
    for ($i = 0; $i < 5; $i++) {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $value) {
            break;
        }
        $value = $decoded;
    }
    return $value;
}

/* =========================================================
   CREATE / UPDATE TABLE
========================================================= */

function marseem_tracker_create_table() {
    global $wpdb;

    $table_name = marseem_tracker_table_name();
    $charset_collate = $wpdb->get_charset_collate();

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $sql = "CREATE TABLE {$table_name} (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        visit_id VARCHAR(64) DEFAULT NULL,
        session_id VARCHAR(64) DEFAULT NULL,
user_name VARCHAR(255) DEFAULT NULL,
mrs VARCHAR(20) NOT NULL DEFAULT 'No MRS ID',
marseem_id VARCHAR(20) DEFAULT NULL,
visitor_id VARCHAR(36) DEFAULT NULL,
user_email VARCHAR(255) DEFAULT NULL,
        status VARCHAR(20) DEFAULT 'Human',
        ip_address VARCHAR(100) DEFAULT NULL,
        user_agent TEXT DEFAULT NULL,
        country VARCHAR(100) DEFAULT NULL,
        action VARCHAR(255) DEFAULT NULL,
        page_id BIGINT(20) DEFAULT NULL,
        page_title VARCHAR(255) DEFAULT NULL,
        time_spent FLOAT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
is_active TINYINT(1) NOT NULL DEFAULT 0,
visit_finished TINYINT(1) NOT NULL DEFAULT 0,
PRIMARY KEY (id),
KEY visit_id (visit_id),
KEY session_id (session_id),
KEY active_created (is_active, created_at),
KEY active_user_ip (is_active, user_name, ip_address)
    ) {$charset_collate};";

    dbDelta($sql);
}

register_activation_hook(
    __FILE__,
    'marseem_tracker_create_table'
);

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('marseem_data_retention_daily');
});
/* =========================================================
   ADD MRS COLUMN TO EXISTING TABLE
========================================================= */

function marseem_tracker_add_mrs_column() {
    global $wpdb;

    $table_name = marseem_tracker_table_name();

    $column_exists = $wpdb->get_var(
        $wpdb->prepare(
            "SHOW COLUMNS FROM {$table_name} LIKE %s",
            'mrs'
        )
    );

    if (!$column_exists) {

        $wpdb->query(
            "ALTER TABLE {$table_name}
             ADD mrs VARCHAR(20) NOT NULL DEFAULT 'No MRS ID'
             AFTER user_name"
        );
    }
}
add_action(
    'admin_init',
    'marseem_tracker_add_mrs_column'
);
/* =========================================================
   GENERATE MRS ID
========================================================= */


/* =========================================================
   ADD visit_id TO EXISTING TABLE
========================================================= */

function marseem_tracker_add_visit_id_column() {

    global $wpdb;

    $table_name = marseem_tracker_table_name();

    $table_exists = $wpdb->get_var(
        $wpdb->prepare(
            "SHOW TABLES LIKE %s",
            $table_name
        )
    );

    if ($table_exists !== $table_name) {
        return;
    }

    $column_exists = $wpdb->get_var(
        $wpdb->prepare(
            "SHOW COLUMNS FROM `{$table_name}` LIKE %s",
            'visit_id'
        )
    );

    if (!$column_exists) {

        $wpdb->query(
            "ALTER TABLE `{$table_name}`
             ADD `visit_id` VARCHAR(64) DEFAULT NULL"
        );
    }

    $index_exists = $wpdb->get_var(
        $wpdb->prepare(
            "SHOW INDEX FROM `{$table_name}`
             WHERE Key_name = %s",
            'visit_id'
        )
    );

    if (!$index_exists) {

        $wpdb->query(
            "ALTER TABLE `{$table_name}`
             ADD INDEX `visit_id` (`visit_id`)"
        );
    }
}

add_action(
    'plugins_loaded',
    'marseem_tracker_add_visit_id_column'
);

/* =========================================================
   ADD SESSION ID TO EXISTING TRACKING TABLE
========================================================= */
function marseem_tracker_add_session_id_column() {
    global $wpdb;
    $table_name = marseem_tracker_table_name();
    $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name));
    if ($table_exists !== $table_name) { return; }
    $column_exists = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$table_name}` LIKE %s", 'session_id'));
    if (!$column_exists) {
        $wpdb->query("ALTER TABLE `{$table_name}` ADD `session_id` VARCHAR(64) DEFAULT NULL AFTER `visit_id`");
    }
    $index_exists = $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM `{$table_name}` WHERE Key_name = %s", 'session_id'));
    if (!$index_exists) { $wpdb->query("ALTER TABLE `{$table_name}` ADD INDEX `session_id` (`session_id`)"); }
}
add_action('plugins_loaded', 'marseem_tracker_add_session_id_column');

/* Add a durable final-visit flag so late heartbeats cannot reactivate a page. */
function marseem_tracker_add_visit_finished_column() {
    global $wpdb;
    $table_name = marseem_tracker_table_name();
    $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name));
    if ($table_exists !== $table_name) { return; }
    $column_exists = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$table_name}` LIKE %s", 'visit_finished'));
    if (!$column_exists) {
        $wpdb->query("ALTER TABLE `{$table_name}` ADD `visit_finished` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`");
    }
}
add_action('plugins_loaded', 'marseem_tracker_add_visit_finished_column', 20);


/* =========================================================
   ADD user_agent TO EXISTING TABLE
========================================================= */

function marseem_tracker_add_user_agent_column() {

    global $wpdb;

    $table_name = marseem_tracker_table_name();

    $table_exists = $wpdb->get_var(
        $wpdb->prepare(
            "SHOW TABLES LIKE %s",
            $table_name
        )
    );

    if ($table_exists !== $table_name) {
        return;
    }

    $column_exists = $wpdb->get_var(
        $wpdb->prepare(
            "SHOW COLUMNS FROM `{$table_name}` LIKE %s",
            'user_agent'
        )
    );

    if (!$column_exists) {

        $wpdb->query(
            "ALTER TABLE `{$table_name}`
             ADD `user_agent` TEXT NULL
             AFTER `ip_address`"
        );
    }
}

add_action(
    'plugins_loaded',
    'marseem_tracker_add_user_agent_column'
);

/* =========================================================
   ENSURE DATABASE EXISTS / COLUMNS EXIST
========================================================= */

add_action(
    'plugins_loaded',
    function() {

        global $wpdb;

        $table_name = marseem_tracker_table_name();

        $table_exists = $wpdb->get_var(
            $wpdb->prepare(
                "SHOW TABLES LIKE %s",
                $table_name
            )
        );

        if ($table_exists !== $table_name) {

            marseem_tracker_create_table();

            return;
        }

        /* Status */

        $has_status = $wpdb->get_var(
            "SHOW COLUMNS FROM `{$table_name}` LIKE 'status'"
        );

        if (!$has_status) {

            $wpdb->query(
                "ALTER TABLE `{$table_name}`
                 ADD COLUMN `status` VARCHAR(20)
                 DEFAULT 'Human'
                 AFTER `user_email`"
            );
        }

        /* user_agent */

        $has_user_agent = $wpdb->get_var(
            "SHOW COLUMNS FROM `{$table_name}` LIKE 'user_agent'"
        );

        if (!$has_user_agent) {

            $wpdb->query(
                "ALTER TABLE `{$table_name}`
                 ADD COLUMN `user_agent` TEXT NULL
                 AFTER `ip_address`"
            );
        }
/* MRS ID */

$has_mrs = $wpdb->get_var(
    "SHOW COLUMNS FROM `{$table_name}` LIKE 'mrs'"
);

if (!$has_mrs) {

    $wpdb->query(
        "ALTER TABLE `{$table_name}`
         ADD COLUMN `mrs` VARCHAR(20)
         NOT NULL DEFAULT 'No MRS ID'
         AFTER `user_name`"
    );
}
/* Internal Marseem ID compatibility field */

$has_marseem_id = $wpdb->get_var(
    "SHOW COLUMNS FROM `{$table_name}` LIKE 'marseem_id'"
);

if (!$has_marseem_id) {

    $wpdb->query(
        "ALTER TABLE `{$table_name}`
         ADD COLUMN `marseem_id` VARCHAR(20)
         DEFAULT NULL
         AFTER `user_name`"
    );
}
$has_visitor_id = $wpdb->get_var(
    "SHOW COLUMNS FROM `{$table_name}` LIKE 'visitor_id'"
);

if (!$has_visitor_id) {
    $wpdb->query(
        "ALTER TABLE `{$table_name}`
         ADD COLUMN `visitor_id` VARCHAR(36)
         DEFAULT NULL
         AFTER `marseem_id`"
    );
}
/* Active */

$has_is_active = $wpdb->get_var(
    "SHOW COLUMNS FROM `{$table_name}` LIKE 'is_active'"
);

if (!$has_is_active) {

    $wpdb->query(
        "ALTER TABLE `{$table_name}`
         ADD COLUMN `is_active` TINYINT(1)
         NOT NULL DEFAULT 0
         AFTER `time_spent`"
    );
}
        /* visit_id */

        $has_visit_id = $wpdb->get_var(
            "SHOW COLUMNS FROM `{$table_name}` LIKE 'visit_id'"
        );

        if (!$has_visit_id) {

            $wpdb->query(
                "ALTER TABLE `{$table_name}`
                 ADD COLUMN `visit_id` VARCHAR(64) DEFAULT NULL"
            );
        }

        /* time_spent */

        $wpdb->query(
            "ALTER TABLE `{$table_name}`
             MODIFY COLUMN `time_spent` FLOAT NOT NULL DEFAULT 0"
        );

        $wpdb->query(
            "UPDATE `{$table_name}`
             SET `time_spent` = 0
             WHERE `time_spent` IS NULL"
        );

        /*
         * A Page View must always have a visible
         * non-zero duration.
         */
        $wpdb->query(
            "UPDATE `{$table_name}`
             SET `time_spent` = 1
             WHERE `action` = 'Page View'
             AND (`time_spent` IS NULL OR `time_spent` <= 0)"
        );
    }
);

/* =========================================================
   HELPERS
========================================================= */
function marseem_tracker_get_visitor_id() {

    $cookie_name = 'marseem_visitor_id';

    if (
        !empty($_COOKIE[$cookie_name]) &&
        is_string($_COOKIE[$cookie_name])
    ) {

        $visitor_id =
            sanitize_text_field(
                wp_unslash(
                    $_COOKIE[$cookie_name]
                )
            );

        if (
            preg_match(
                '/^[a-f0-9-]{36}$/i',
                $visitor_id
            )
        ) {
            return $visitor_id;
        }
    }

    $visitor_id =
        wp_generate_uuid4();

    setcookie(
        $cookie_name,
        $visitor_id,
        time() + YEAR_IN_SECONDS,
        COOKIEPATH ?: '/',
        COOKIE_DOMAIN,
        is_ssl(),
        true
    );

    $_COOKIE[$cookie_name] =
        $visitor_id;

    return $visitor_id;
}
function marseem_tracker_get_ip() {

    /*
     * Cloudflare.
     */
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {

        $ip = trim(
            wp_unslash(
                $_SERVER['HTTP_CF_CONNECTING_IP']
            )
        );

        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return sanitize_text_field($ip);
        }
    }

    /*
     * Other reverse proxy.
     */
    if (!empty($_SERVER['HTTP_TRUE_CLIENT_IP'])) {

        $ip = trim(
            wp_unslash(
                $_SERVER['HTTP_TRUE_CLIENT_IP']
            )
        );

        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return sanitize_text_field($ip);
        }
    }

    /*
     * X-Forwarded-For.
     */
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {

        $forwarded = explode(
            ',',
            wp_unslash(
                $_SERVER['HTTP_X_FORWARDED_FOR']
            )
        );

        foreach ($forwarded as $candidate) {

            $candidate = trim($candidate);

            if (
                filter_var(
                    $candidate,
                    FILTER_VALIDATE_IP,
                    FILTER_FLAG_NO_PRIV_RANGE |
                    FILTER_FLAG_NO_RES_RANGE
                )
            ) {
                return sanitize_text_field($candidate);
            }
        }
    }

    /*
     * X-Real-IP.
     */
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {

        $ip = trim(
            wp_unslash(
                $_SERVER['HTTP_X_REAL_IP']
            )
        );

        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return sanitize_text_field($ip);
        }
    }

    $remote =
        $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    return sanitize_text_field($remote);
}

function marseem_tracker_current_user() {

    $u = wp_get_current_user();

    if ($u && $u->exists()) {

        return [
            'name'  => $u->display_name,
            'email' => $u->user_email
        ];
    }

    return [
        'name'  => 'Visitor',
        'email' => 'No'
    ];
}

/* =========================================================
   PAGE VIEW LOCK
========================================================= */

function marseem_tracker_page_view_lock(
    $ip,
    $page_id
) {
    /*
     * Kept for compatibility with older code.
     *
     * Do not use MySQL GET_LOCK().
     */
    return [
        'name'   => '',
        'locked' => true
    ];
}

function marseem_tracker_page_view_unlock(
    $lock
) {
    return;
}

/* =========================================================
   MAIN LOGGER
========================================================= */

function marseem_tracker_log($data) {

    global $wpdb;

    $table_name =
        marseem_tracker_table_name();

    if (empty($table_name)) {
        return false;
    }

    /*
     * IP.
     */
    $ip =
        !empty($data['ip_address'])
            ? sanitize_text_field(
                $data['ip_address']
            )
            : marseem_tracker_get_ip();
$visitor_id =
    marseem_tracker_get_visitor_id();

    /*
     * User agent.
     */
    $user_agent =
        !empty($data['user_agent'])
            ? sanitize_textarea_field(
                $data['user_agent']
            )
            : (
                isset($_SERVER['HTTP_USER_AGENT'])
                    ? sanitize_textarea_field(
                        wp_unslash(
                            $_SERVER['HTTP_USER_AGENT']
                        )
                    )
                    : ''
            );

       /*
     * Ignore known bots and crawlers.
     */
    $bot_signatures = [
        'bot',
        'crawler',
        'spider',
        'slurp',
        'curl',
        'wget',
        'facebookexternalhit',
        'facebookcatalog',
        'bingpreview',
        'google-inspectiontool',
        'googlebot',
        'bingbot',
        'duckduckbot',
        'baiduspider',
        'yandexbot',
        'semrushbot',
        'ahrefsbot',
        'mj12bot',
        'dotbot',
        'petalbot',
        'bytespider',
        'gptbot',
        'claudebot',
        'anthropic-ai',
        'chatgpt-user'
    ];

    foreach ($bot_signatures as $bot_signature) {

        if (
            $bot_signature !== '' &&
            stripos(
                $user_agent,
                $bot_signature
            ) !== false
        ) {
            return false;
        }

    }

/*
 * Visit ID.
 */
$visit_id =
    !empty($data['visit_id'])
        ? sanitize_text_field($data['visit_id'])
        : '';
$session_id =
    !empty($data['session_id'])
        ? substr(sanitize_text_field($data['session_id']), 0, 64)
        : '';
$is_final =
    !empty($data['is_final'])
        ? 1
        : 0;
        /*
     * Preserve existing MRS ID for this visitor.
     */
    if (
        empty($data['marseem_id']) &&
        !empty($data['user_name']) &&
        !empty($ip)
    ) {

        $existing_marseem_id =
            $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT marseem_id
                     FROM {$table_name}
                     WHERE visitor_id = %s
AND marseem_id IS NOT NULL
AND marseem_id <> ''
LIMIT 1",
$visitor_id                )
            );

        if (!empty($existing_marseem_id)) {

            $data['marseem_id'] =
                $existing_marseem_id;
        }
    }

    /*
     * Prepare data.
     */
    $insert_data = [

        'visit_id' =>
            $visit_id,

        'session_id' =>
            $session_id !== '' ? $session_id : null,

                'user_name' =>
            isset($data['user_name']) &&
            trim((string) $data['user_name']) !== ''
                ? sanitize_text_field(
                    $data['user_name']
                )
                : 'Visitor',

        'marseem_id' =>
            isset($data['marseem_id']) &&
            trim((string) $data['marseem_id']) !== ''
                ? sanitize_text_field(
                    $data['marseem_id']
                )
                : null,
        'visitor_id' =>
            $visitor_id,

        'user_email' =>
            isset($data['user_email']) &&
            trim((string) $data['user_email']) !== ''
                ? sanitize_email(
                    $data['user_email']
                )
                : 'No',

        'status' =>
            isset($data['status'])
                ? sanitize_text_field(
                    $data['status']
                )
                : 'Human',

        'ip_address' =>
            $ip,

        'user_agent' =>
            $user_agent,

        'action' =>
            isset($data['action']) &&
            trim((string) $data['action']) !== ''
                ? sanitize_text_field(
                    $data['action']
                )
                : 'Unknown Action',

        'page_id' =>
            isset($data['page_id'])
                ? intval($data['page_id'])
                : 0,

        'page_title' =>
            isset($data['page_title']) &&
            trim((string) $data['page_title']) !== ''
                ? sanitize_text_field(
                    $data['page_title']
                )
                : 'Unknown',

        'time_spent' =>
            isset($data['time_spent'])
                ? max(
                    0,
                    floatval(
                        $data['time_spent']
                    )
                )
                : 0,

        'created_at' =>
    isset($data['created_at']) &&
    !empty($data['created_at'])
        ? sanitize_text_field(
            $data['created_at']
        )
        : current_time('mysql'),

'is_active' =>
    isset($data['is_active'])
        ? max(
            0,
            min(
                1,
                intval(
                    $data['is_active']
                )
            )
        )
        : 0,

    'visit_finished' => $is_final
];
/*
 * =====================================================
 * EXPIRE STALE ACTIVE PAGE VIEWS
 * =====================================================
 *
 * Tracking heartbeats arrive every 30 seconds.
 * Allow a 120-second window for delayed browser requests or background tabs.
 */

$active_cutoff = current_datetime()->modify('-120 seconds')->format('Y-m-d H:i:s');
$wpdb->query(
    $wpdb->prepare(
        "UPDATE `{$table_name}`
         SET is_active = 0
         WHERE action = 'Page View'
         AND is_active = 1
         AND created_at < %s",
        $active_cutoff
    )
);
    /*
     * =====================================================
     * PAGE VIEW DEDUPLICATION
     * =====================================================
     *
     * Every browser page load has one visit_id.
     *
     * If pagehide / beacon / fetch / duplicate script
     * submits the same visit_id more than once, the
     * existing Page View row is UPDATED.
     *
     * IMPORTANT:
     * We use the highest values so a short duplicate
     * request cannot overwrite a longer request.
     */
/*
 * Each page visit has its own visit_id and Page View row.
 * Keep each visit active independently while its own browser tab sends
 * heartbeats. Do not deactivate another page row for the same visitor:
 * the main log table must show the active state for every page currently open.
 */
    if (
        $insert_data['action'] === 'Page View' &&
        !empty($visit_id)
    ) {

        $existing_id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id
                 FROM `{$table_name}`
                 WHERE visit_id = %s
                 AND action = 'Page View'
                 ORDER BY id ASC
                 LIMIT 1",
                $visit_id
            )
        );

        if (!empty($existing_id)) {

            $existing = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT marseem_id, time_spent, created_at, visit_finished
                     FROM `{$table_name}`
                     WHERE id = %d
                     LIMIT 1",
                    intval($existing_id)
                )
            );

            $merged_time = max(
                $existing ? (float) $existing->time_spent : 0,
                (float) $insert_data['time_spent'],
                1
            );

            $updated = $wpdb->update(
                $table_name,
                array(
                    'marseem_id' => !empty($insert_data['marseem_id']) ? $insert_data['marseem_id'] : ($existing ? $existing->marseem_id : null),
                    'page_id' => $insert_data['page_id'],
                    'page_title' => $insert_data['page_title'],
                    'time_spent' => $merged_time,
                    'is_active' => (!empty($existing->visit_finished) || $is_final) ? 0 : $insert_data['is_active'],
                    'visit_finished' => (!empty($existing->visit_finished) || $is_final) ? 1 : 0,
                    'created_at' => $is_final && $existing ? $existing->created_at : current_time('mysql'),
                ),
                array('id' => (int) $existing_id),
                array('%s', '%d', '%s', '%f', '%d', '%d', '%s'),
                array('%d')
            );

            if ($updated === false) {
                error_log('USER TRACKER PAGE VIEW UPDATE ERROR: ' . $wpdb->last_error);
                return false;
            }

            return (int) $existing_id;
        }
    }

    /*
     * =====================================================
     * INSERT
     * =====================================================
     */

    $result =
        $wpdb->insert(
            $table_name,
            $insert_data,
         [
    '%s', // visit_id
    '%s', // session_id
    '%s', // user_name
    '%s', // marseem_id
    '%s', // visitor_id
    '%s', // user_email
                '%s', // status
                '%s', // ip_address
                '%s', // user_agent
                            '%s', // action
                '%d', // page_id
                '%s', // page_title
                '%f', // time_spent
'%s', // created_at
'%d', // is_active
'%d'  // visit_finished
            ]
        );

    if ($result === false) {

        error_log(
            'USER TRACKER DB ERROR: ' .
            $wpdb->last_error
        );

        error_log(
            'USER TRACKER TABLE: ' .
            $table_name
        );

        error_log(
            'USER TRACKER ACTION: ' .
            (
                isset($data['action'])
                    ? $data['action']
                    : 'unknown'
            )
        );

        error_log(
            'USER TRACKER VISIT ID: ' .
            $visit_id
        );

        return false;
    }

    return (int) $wpdb->insert_id;
}

/* =========================================================
   SAFE TRACKER
========================================================= */

function marseem_safe_tracker() {

    if (
        !function_exists('wp_get_current_user') ||
        !class_exists('wpdb')
    ) {
        return;
    }

    if (
        !function_exists(
            'marseem_tracker_table_name'
        )
    ) {
        return;
    }

    $table_name =
        marseem_tracker_table_name();

    if (!$table_name) {
        return;
    }
}

add_action(
    'wp_loaded',
    'marseem_safe_tracker'
);

/* =========================================================
   FRONTEND JS
========================================================= */

/**
 * Resolve the WordPress object ID used by the frontend tracker.
 * A custom post type archive has no queried Page ID of its own, so when a
 * published landing Page exists at the archive URL, use that Page's ID.
 */
function marseem_tracker_resolve_frontend_page_context() {
    $page_id = 0;
    $page_title = wp_get_document_title();

    if (function_exists('is_account_page') && is_account_page() && function_exists('wc_get_page_id')) {
        $page_id = (int) wc_get_page_id('myaccount');
        $endpoint = '';
        if (function_exists('WC') && WC() && WC()->query) {
            $endpoint = (string) WC()->query->get_current_endpoint();
        }
        if ($endpoint === '') {
            $request_path = trim((string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
            $account_url = $page_id > 0 ? get_permalink($page_id) : '';
            $account_path = $account_url ? trim((string) wp_parse_url($account_url, PHP_URL_PATH), '/') : '';
            if ($account_path !== '' && strpos($request_path, $account_path) === 0) {
                $remaining = trim(substr($request_path, strlen($account_path)), '/');
                if ($remaining !== '') {
                    $parts = explode('/', $remaining);
                    $endpoint = (string) reset($parts);
                }
            }
        }
        if ($endpoint === '') {
            $endpoint = 'dashboard';
        }
        $page_title = 'My Account - ' . ucwords(str_replace(array('-', '_'), ' ', $endpoint));
    } elseif (function_exists('is_shop') && is_shop() && function_exists('wc_get_page_id')) {
        $page_id = (int) wc_get_page_id('shop');
        $page_title = 'Shop';
    } elseif (function_exists('is_singular') && is_singular()) {
        $page_id = (int) get_queried_object_id();
        if ($page_id > 0) {
            $page_title = get_the_title($page_id);
        }
    } elseif (function_exists('is_product_category') && is_product_category()) {
        $term = get_queried_object();
        if ($term) {
            $page_id = (int) $term->term_id;
            $page_title = $term->name;
        }
    } elseif (function_exists('is_product_tag') && is_product_tag()) {
        $term = get_queried_object();
        if ($term) {
            $page_id = (int) $term->term_id;
            $page_title = $term->name;
        }
    } elseif (function_exists('is_post_type_archive') && is_post_type_archive()) {
        $archive = get_queried_object();
        $archive_label = '';
        $candidate_paths = array();

        if ($archive && !empty($archive->labels->name)) {
            $archive_label = (string) $archive->labels->name;
        } elseif ($archive && !empty($archive->label)) {
            $archive_label = (string) $archive->label;
        }
        if ($archive_label !== '') {
            $page_title = $archive_label;
        }

        if ($archive && !empty($archive->name)) {
            $post_type_object = get_post_type_object($archive->name);
            if ($post_type_object && is_array($post_type_object->rewrite) && !empty($post_type_object->rewrite['slug'])) {
                $candidate_paths[] = trim((string) $post_type_object->rewrite['slug'], '/');
            }
            $candidate_paths[] = trim((string) $archive->name, '/');
        }

        // Also try the actual request path, which covers custom rewrite rules.
        $request_path = isset($_SERVER['REQUEST_URI'])
            ? trim((string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH), '/')
            : '';
        $home_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($home_path !== '' && strpos($request_path, $home_path . '/') === 0) {
            $request_path = substr($request_path, strlen($home_path) + 1);
        }
        if ($request_path !== '') {
            $candidate_paths[] = $request_path;
        }

        foreach (array_unique(array_filter($candidate_paths)) as $candidate_path) {
            $candidate_page = get_page_by_path($candidate_path, OBJECT, 'page');
            if ($candidate_page && !empty($candidate_page->ID)) {
                $page_id = (int) $candidate_page->ID;
                $page_title = get_the_title($page_id);
                break;
            }
            // For a hierarchical URL, also test its final segment as a Page slug.
            $segments = explode('/', trim($candidate_path, '/'));
            $last_segment = end($segments);
            if ($last_segment) {
                $candidate_page = get_page_by_path($last_segment, OBJECT, 'page');
                if ($candidate_page && !empty($candidate_page->ID)) {
                    $page_id = (int) $candidate_page->ID;
                    $page_title = get_the_title($page_id);
                    break;
                }
            }
        }

        // Final fallback: find an actual Page matching the archive label.
if ($page_id <= 0 && $archive_label !== '') {
    $page_query = new WP_Query([
        'post_type'      => 'page',
        'post_status'    => 'any',
        'title'          => $archive_label,
        'posts_per_page' => 1,
        'no_found_rows'  => true,
    ]);

    if (!empty($page_query->posts)) {
        $candidate_page = $page_query->posts[0];
        $page_id = (int) $candidate_page->ID;
        $page_title = get_the_title($page_id);
    }

    wp_reset_postdata();
}
    } elseif (function_exists('is_front_page') && is_front_page()) {
        $page_id = (int) get_option('page_on_front');
        $page_title = $page_id > 0 ? get_the_title($page_id) : 'Home';
    } elseif (function_exists('is_home') && is_home()) {
        $page_id = (int) get_option('page_for_posts');
        $page_title = $page_id > 0 ? get_the_title($page_id) : 'Blog';
    } else {
        $queried_id = (int) get_queried_object_id();
        if ($queried_id > 0) {
            $page_id = $queried_id;
            $queried_title = get_the_title($queried_id);
            if ($queried_title) {
                $page_title = $queried_title;
            }
        }
    }

    return array(
        'page_id' => max(0, (int) $page_id),
        'page_title' => (string) $page_title,
    );
}

   function marseem_tracker_enqueue_frontend_script() {

    $page_context = marseem_tracker_resolve_frontend_page_context();

    // Page-view tracking only. No e-commerce event scripts are loaded.
    $page_id = (int) $page_context['page_id'];
    $page_title = $page_context['page_title'];

    wp_enqueue_script(
        'marseem-tracker-page-view',
        MARSEEM_TRACKER_URL . 'js/page-view-tracker.js',
        [],
        '4.4.2',
        true
    );

    wp_localize_script(
        'marseem-tracker-page-view',
        'marseemPageView',
        [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('marseem_tracker_nonce'),
            'pageId' => $page_id,
            'pageTitle' => $page_title,
        ]
    );
}
add_action(
    'wp_enqueue_scripts',
    'marseem_tracker_enqueue_frontend_script',
    20
);

/* =========================================================
   DATA RETENTION SAVE
========================================================= */

add_action(
    'wp_ajax_marseem_save_retention',
    'marseem_save_retention'
);

function marseem_save_retention() {

    if (
        !current_user_can(
            'manage_options'
        )
    ) {
        wp_send_json_error(
            'Permission denied.'
        );
    }

    check_ajax_referer(
        'marseem_retention_nonce',
        'nonce'
    );

    $retention =
        isset($_POST['retention'])
            ? absint($_POST['retention'])
            : 0;

    $allowed_values = [
0,
1,
2,
3,
7,
30,
90,
180,
365
];


    if (
        !in_array(
            $retention,
            $allowed_values,
            true
        )
    ) {
        wp_send_json_error(
            'Invalid retention period.'
        );
    }

update_option(
    'marseem_data_retention',
    $retention
);

/*
 * Run cleanup immediately after saving.
 */
marseem_run_data_retention();

wp_send_json_success(
    [
        'retention' => $retention
    ]
);
}
/* =========================================================
   DATA RETENTION CLEANUP
========================================================= */

function marseem_run_data_retention() {

    global $wpdb;

    $retention =
        absint(
            get_option(
                'marseem_data_retention',
                0
            )
        );

    /*
     * 0 means keep all tracking data.
     */
    if ($retention === 0) {
        return;
    }

$table =
    marseem_tracker_table_name();


    $cutoff =
        gmdate(
            'Y-m-d H:i:s',
            time() -
            (
                $retention *
                DAY_IN_SECONDS
            )
        );

    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$table}
             WHERE created_at < %s",
            $cutoff
        )
    );
}
/* =========================================================
   DATA RETENTION MANUAL CLEANUP AJAX
========================================================= */

add_action(
    'wp_ajax_marseem_run_retention',
    'marseem_run_retention_ajax'
);

function marseem_run_retention_ajax() {

    if (
        !current_user_can(
            'manage_options'
        )
    ) {
        wp_send_json_error(
            'Permission denied.'
        );
    }

    check_ajax_referer(
        'marseem_retention_nonce',
        'nonce'
    );

    marseem_run_data_retention();

    wp_send_json_success();
}

add_action(
    'admin_post_marseem_export_csv',
    'marseem_export_csv'
);

function marseem_export_csv() {

    if (
        !current_user_can(
            'manage_options'
        )
    ) {
        wp_die(
            'Permission denied.'
        );
    }
    check_admin_referer(
        'marseem_export_csv'
    );

    global $wpdb;

    $table =
        $wpdb->prefix .
        'marseem_tracker_log';

   $log_ids =
    isset($_GET['log_ids'])
        ? array_map(
            'absint',
            (array) $_GET['log_ids']
        )
        : [];

$log_ids =
    array_filter(
        $log_ids
    );

if (!empty($log_ids)) {

    $placeholders =
        implode(
            ',',
            array_fill(
                0,
                count($log_ids),
                '%d'
            )
        );

   $logs =
    $wpdb->get_results(
        $wpdb->prepare(
            "SELECT *
             FROM {$table}
             WHERE id IN ({$placeholders})
             ORDER BY created_at DESC",
            ...$log_ids
        )
    );

} else {

    $visitor_filter =
        isset($_GET['visitor_filter'])
            ? sanitize_text_field(
                wp_unslash(
                    $_GET['visitor_filter']
                )
            )
            : '';

    if (!empty($visitor_filter)) {

        $visitor_parts =
            explode(
                '|',
                $visitor_filter,
                2
            );

        $visitor_user =
            $visitor_parts[0] ?? '';

        $visitor_ip =
            $visitor_parts[1] ?? '';

        $logs =
            $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT *
                     FROM {$table}
                     WHERE user_name = %s
                     AND ip_address = %s
                     ORDER BY created_at DESC",
                    $visitor_user,
                    $visitor_ip
                ),
                ARRAY_A
            );

    } else {

        $logs =
            $wpdb->get_results(
                "SELECT *
                 FROM {$table}
                 ORDER BY created_at DESC",
                ARRAY_A
            );

    }

}
    if (ob_get_length()) {
        ob_end_clean();
    }

    header(
        'Content-Type: text/csv; charset=utf-8'
    );

    header(
        'Content-Disposition: attachment; filename=marseem-tracking-export-' .
        gmdate('Y-m-d-H-i-s') .
        '.csv'
    );

    $output =
        fopen(
            'php://output',
            'w'
        );

    if (!$output) {
        exit;
    }

    if (!empty($logs)) {

    fputcsv(
        $output,
        [
            'ID',
            'IP Address',
            'User Email',
            'User Name',
            'Page ID',
            'Page Title',
            'Time Spent',
            'Created At'
        ]
    );

    foreach (
        $logs as $log
    ) {

        fputcsv(
            $output,
            [
                $log['id'] ?? '',
                $log['ip_address'] ?? '',
                $log['user_email'] ?? '',
                $log['user_name'] ?? '',
                $log['page_id'] ?? '',
                $log['page_title'] ?? '',
                $log['time_spent'] ?? 0,
                $log['created_at'] ?? ''
            ]
        );

    }

}
    // php://output is closed automatically when the request ends.
    exit;
}
/* =========================================================
   DATA RETENTION CRON
========================================================= */

add_action(
    'marseem_data_retention_daily',
    'marseem_run_data_retention'
);

if (
    !wp_next_scheduled(
        'marseem_data_retention_daily'
    )
) {
    wp_schedule_event(
        time(),
        'daily',
        'marseem_data_retention_daily'
    );
}




















/* =========================================================
   WIDGET ORDER AJAX
========================================================= */

add_action(
    'wp_ajax_marseem_save_widget_order',
    function() {

        if (
            !current_user_can(
                'manage_options'
            )
        ) {
            wp_send_json_error();
        }

        check_ajax_referer(
            'marseem_tracker_nonce',
            'nonce'
        );

        $order =
            isset($_POST['order'])
                ? json_decode(
                    wp_unslash(
                        $_POST['order']
                    ),
                    true
                )
                : [];

        if (!is_array($order)) {
            wp_send_json_error();
        }

        $allowed_widgets = [
    'marseem-active-users-widget',
    'marseem-overall-activity-widget',
    'marseem-latest-activity-widget',
];

        $clean_order = [];

        foreach ($order as $widget) {

            if (
                in_array(
                    $widget,
                    $allowed_widgets,
                    true
                )
            ) {
                $clean_order[] =
                    $widget;
            }
        }

        update_user_meta(
            get_current_user_id(),
            'marseem_widget_order',
            $clean_order
        );

        wp_send_json_success();
    }
);








/* =========================================================
   PAGE VIEW / TIME
========================================================= */

add_action(
    'wp_ajax_marseem_track_time_spent',
    'marseem_track_time_spent'
);

add_action(
    'wp_ajax_nopriv_marseem_track_time_spent',
    'marseem_track_time_spent'
);

function marseem_track_time_spent() {

    global $wpdb;

    check_ajax_referer(
        'marseem_tracker_nonce',
        'nonce'
    );

    $page_id =
        intval(
            $_POST['page_id'] ?? 0
        );

    /*
     * WordPress archive routes (for example, an unassigned Shop or
     * Posts page) can legitimately have queried object ID 0. They
     * still need a heartbeat and time counter, so do not reject them.
     */
    if ($page_id < 0) {
        $page_id = 0;
    }

    $page_title =
        sanitize_text_field(
            $_POST['page_title'] ?? 'Unknown'
        );

    if ($page_title === '') {
        $page_title = 'Unknown';
    }

    $time_spent =
        max(
            1,
            intval(
                $_POST['time_spent'] ?? 1
            )
        );
$is_final =
    !empty(
        $_POST['is_final']
    )
        ? 1
        : 0;
    /*
     * THIS IS THE IMPORTANT PART.
     *
     * Read the browser-generated page-load ID.
     */
    $visit_id =
        isset($_POST['visit_id'])
            ? sanitize_text_field(wp_unslash($_POST['visit_id']))
            : '';
    $session_id = isset($_POST['session_id'])
        ? substr(sanitize_text_field(wp_unslash($_POST['session_id'])), 0, 64)
        : '';

    /*
     * Reject Page View requests without a visit_id.
     *
     * This prevents old/stale JavaScript from generating
     * anonymous duplicate Page View records.
     */
    if (empty($visit_id)) {

        error_log(
            'USER TRACKER: Page View rejected because visit_id was missing.'
        );

        wp_send_json_error(
            [
                'message' =>
                    'Missing page view ID.'
            ],
            400
        );
    }

    /*
     * Basic length protection.
     */
    if (strlen($visit_id) > 64) {

        $visit_id =
            substr(
                $visit_id,
                0,
                64
            );
    }

    $u =
        marseem_tracker_current_user();

    /*
     * marseem_tracker_log() performs the actual
     * insert/update deduplication.
     */
    $new_id =
        marseem_tracker_log(
            [
                'visit_id' =>
                    $visit_id,
                'session_id' =>
                    $session_id,

                'user_name' =>
                    $u['name'],

                'user_email' =>
                    $u['email'],

                'ip_address' =>
                    marseem_tracker_get_ip(),

                'action' =>
                    'Page View',

                'page_id' =>
                    $page_id,

                'page_title' =>
                    $page_title,

                'time_spent' =>
                    $time_spent,

'is_active' =>
    $is_final ? 0 : 1,

                'is_final' =>
                    $is_final
            ]
        );

    if (!$new_id) {

        error_log(
            'USER TRACKER TIME LOG ERROR: ' .
            $wpdb->last_error
        );

        wp_send_json_error(
            [
                'message' =>
                    'Could not save Page View.'
            ],
            500
        );
    }

    wp_send_json_success(
        [
            'log_id' =>
                (int) $new_id,

            'time_spent' =>
                $time_spent,

            'visit_id' =>
                $visit_id
        ]
    );
}


/* =========================================================
   ADMIN MENU
========================================================= */

add_action(
    'admin_menu',
    function() {

        add_submenu_page(
            null,
            'User Tracker',
            'User Tracker',
            'manage_options',
            'marseem-tracker',
            'marseem_tracker_admin_page'
        );
    }
);


/* =========================================================
   ADMIN BAR
========================================================= */

add_action(
    'admin_bar_menu',
    function($wp_admin_bar) {

        if (
            !current_user_can(
                'manage_options'
            )
        ) {
            return;
        }

       
        $wp_admin_bar->add_node(
            [
                'id' =>
                    'marseem_tracker_top',

                'title' =>
                    'User Tracker',

                'href' =>
                    admin_url(
                        'admin.php?page=marseem-tracker'
                    ),

                'meta' =>
                    [
                        'title' =>
                            'View User Tracker Logs'
                    ]
            ]
        );
    },
    999
);

/* =========================================================
   ADMIN PAGE
========================================================= */

function marseem_tracker_admin_page() {

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to view tracker settings.', 'marseem-user-journey-tracker'));
    }


    global $wpdb;

    $table_name =
        marseem_tracker_table_name();

   /* =====================================================
ACTIVE USERS
===================================================== */

$active_users = 0;

$active_user_list = [];
$active_cutoff = current_datetime()->modify('-120 seconds')->format('Y-m-d H:i:s');
$latest_activity =
    $wpdb->get_results(
        $wpdb->prepare(
            "SELECT
                activity_row.user_name,
                activity_row.ip_address,
                activity_row.page_title,
                activity_row.action,
                activity_row.created_at,
                COALESCE(activity_row.time_spent, 0) AS time_spent,
                activity_row.visit_id,
                CASE WHEN EXISTS (
                    SELECT 1
                    FROM {$table_name} AS active_visit
                    WHERE active_visit.user_name = activity_row.user_name
                      AND active_visit.ip_address = activity_row.ip_address
                      AND active_visit.action = 'Page View'
                      AND active_visit.is_active = 1
                      AND active_visit.created_at >= %s
                    LIMIT 1
                ) THEN 1 ELSE 0 END AS visitor_is_active
             FROM {$table_name} AS activity_row
             ORDER BY activity_row.created_at DESC
             LIMIT %d",
            $active_cutoff,
            5
        )
    );
$overall_activity =
    $wpdb->get_row(
        "
        SELECT

            COUNT(
                DISTINCT CONCAT(
                    user_name,
                    '|',
                    ip_address
                )
            ) AS unique_visitors,

            SUM(
                CASE
                    WHEN action = 'Page View'
                    THEN 1
                    ELSE 0
                END
            ) AS page_views,

            COUNT(*) AS total_actions,

            AVG(
                CASE
                    WHEN time_spent IS NOT NULL
                    THEN time_spent
                    ELSE NULL
                END
            ) AS average_time

        FROM {$table_name}
        "
    );

$overall_unique_visitors =
    intval(
        $overall_activity->unique_visitors
    );

$overall_page_views =
    intval(
        $overall_activity->page_views
    );

$overall_total_actions =
    intval(
        $overall_activity->total_actions
    );

$overall_average_time =
    intval(
        $overall_activity->average_time
    );
    $per_page = 20;

    $paged =
        max(
            1,
            intval(
                $_GET['paged'] ?? 1
            )
        );

    /* =====================================================
       CLEAR LOGS
    ===================================================== */

    if (
        isset(
            $_POST['marseem_clear_logs']
        )
    ) {

        check_admin_referer(
    'marseem_delete_logs_nonce'
);
        $wpdb->query(
            "TRUNCATE TABLE {$table_name}"
        );

        
    }


/* =====================================================
   BULK DELETE
===================================================== */

if (
    isset($_SERVER['REQUEST_METHOD']) &&
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['apply_bulk_action']) &&
    isset($_POST['bulk_action']) &&
    $_POST['bulk_action'] === 'delete' &&
    !empty($_POST['log_ids']) &&
    is_array($_POST['log_ids'])
) {

    check_admin_referer(
        'marseem_delete_logs_nonce'
    );

    $ids = array_values(
        array_unique(
            array_filter(
                array_map(
                    'absint',
                    wp_unslash($_POST['log_ids'])
                )
            )
        )
    );

    if (!empty($ids)) {

        $placeholders = implode(
            ',',
            array_fill(0, count($ids), '%d')
        );

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table_name}
                 WHERE id IN ({$placeholders})",
                $ids
            )
        );

        if ($deleted === false) {
            wp_die(
                'Bulk delete failed: ' .
                esc_html($wpdb->last_error)
            );
        }

        $redirect_url = add_query_arg(
            array(
                'page'    => 'marseem-tracker',
                'deleted' => (int) $deleted,
            ),
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }
}


    /* =====================================================
       SEARCH / FILTER
    ===================================================== */

    $search =
        isset($_REQUEST['search'])
            ? sanitize_text_field(
                wp_unslash(
                    $_REQUEST['search']
                )
            )
            : '';

    $action_filter =
        isset($_REQUEST['action_filter'])
            ? sanitize_text_field(
                wp_unslash(
                    $_REQUEST['action_filter']
                )
            )
            : '';
$visitor_filter =
    isset($_REQUEST['visitor_filter'])
        ? sanitize_text_field(
            wp_unslash(
                $_REQUEST['visitor_filter']
            )
        )
        : '';
    /*
     * =====================================================
     * BUILD WHERE CLAUSE
     * =====================================================
     */

    // A constant prepared predicate keeps every query on the prepared path,
    // including the unfiltered dashboard view.
    $where =
        " WHERE %d = %d ";
    $query_params = [1, 1];

    /*
     * Hide Page View rows with a recorded duration below 3 seconds
     * from the main admin activity table.
     *
     * The comparison uses the stored numeric time_spent value, and
     * normalizes action text to avoid case/spacing mismatches.
     * This is a display filter only; it does not delete database records.
     * Visits under 5 seconds are hidden even if is_active is still set.
     */
    $where .= " AND (
    LOWER(TRIM(COALESCE(action, ''))) <> 'page view'
    OR COALESCE(time_spent, 0) >= 5
    OR is_active = 1
)";

    if (!empty($search)) {

        $like =
            '%' .
            strtolower(
                $wpdb->esc_like(
                    $search
                )
            ) .
            '%';

        $where .=
            " AND (
                LOWER(user_name) LIKE %s
                OR LOWER(user_email) LIKE %s
                OR ip_address LIKE %s
                OR LOWER(page_title) LIKE %s
                OR CAST(page_id AS CHAR) LIKE %s
                OR LOWER(action) LIKE %s
                OR CAST(created_at AS CHAR) LIKE %s
            )";

        for (
            $i = 0;
            $i < 7;
            $i++
        ) {
            $query_params[] =
                $like;
        }
    }

    if (!empty($action_filter)) {

        $where .=
            " AND action = %s";

        $query_params[] =
            $action_filter;
    }
if (!empty($visitor_filter)) {

    $visitor_parts =
        explode(
            '|',
            $visitor_filter,
            2
        );

    $visitor_user =
        $visitor_parts[0] ?? '';

    $visitor_ip =
        $visitor_parts[1] ?? '';

    $where .=
        " AND user_name = %s
          AND ip_address = %s";

    $query_params[] =
        $visitor_user;

    $query_params[] =
        $visitor_ip;
}

    /*
     * =====================================================
     * TOTAL
     * =====================================================
     */

    $total = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$table_name}
             {$where}",
            ...$query_params
        )
    );
$visitor_options =
    $wpdb->get_results(
        "SELECT
            MAX(visit_id) AS visit_id,
            user_name,
            ip_address,
            MAX(created_at) AS last_seen
         FROM {$table_name}
         WHERE ip_address IS NOT NULL
         AND ip_address <> ''
         GROUP BY user_name, ip_address
         ORDER BY last_seen DESC"
        );


    /*
     * =====================================================
     * PAGINATION
     * =====================================================
     */

$is_visitor_filter =
    !empty(
        $visitor_filter
    );

$is_search =
    !empty(
        $search
    );

$display_per_page =
    (
        $is_visitor_filter ||
        $is_search
    )
        ? max(
            1,
            $total
        )
        : $per_page;

$total_pages =
    (int)
    ceil(
        $total /
        $display_per_page
    );

if (
    $paged > $total_pages &&
    $total_pages > 0
) {
    $paged =
        $total_pages;
}

$offset =
    ($paged - 1) *
    $display_per_page;
    /*
     * =====================================================
     * LOG QUERY
     * =====================================================
     */

    $active_cutoff_for_rows = current_datetime()->modify('-120 seconds')->format('Y-m-d H:i:s');
    $query =
    "SELECT
        {$table_name}.*,
        CASE WHEN {$table_name}.is_active = 1
                  AND {$table_name}.created_at >= %s
             THEN 1 ELSE 0 END AS visitor_is_active
     FROM {$table_name}
     {$where}
     ORDER BY created_at DESC
     LIMIT %d OFFSET %d";

    // The first placeholder belongs to visitor_is_active; the remaining
    // placeholders are the existing search/filter and pagination values.
    $query_params_with_limit =
        array_merge([$active_cutoff_for_rows], $query_params);

$query_params_with_limit[] =
    $display_per_page;

    $query_params_with_limit[] =
        $offset;

    $logs = $wpdb->get_results(
        $wpdb->prepare(
            $query,
            ...$query_params_with_limit
        )
    );


    echo
        '<div class="wrap"><div
    style="
        display:flex;
        justify-content:space-between;
        align-items:center;
        margin-bottom:15px;
    "
>
    <h1 style="margin:0;">
        User Tracker
    </h1>


</div>';

echo
    '<div
        class="marseem-active-users-widget"
        style="
            display:inline-block;
            margin-top:0;
            margin-bottom:20px;
            padding:18px 22px;
            background:#fff;
            border:1px solid #dcdcde;
            border-radius:10px;
            min-width:240px;
            box-shadow:0 1px 2px rgba(0,0,0,0.04);
        ">

       <div
    style="
        display:flex;
        align-items:center;
        justify-content:space-between;
        font-size:13px;
        color:#646970;
        margin-bottom:10px;
    ">

    <div
        style="
            display:flex;
            align-items:center;
        ">
        <span class="marseem-active-dot"></span>
        Active Users
    </div>

    ' .
(
    count($active_user_list) > 1
        ? '<button
            type="button"
            id="marseem-active-toggle"
            style="
                border:0;
                background:none;
                cursor:pointer;
                font-size:14px;
                color:#646970;
                padding:0;
            ">
            ▼
        </button>'
        : ''
) .
'</div>

                <div
            class="marseem-active-users-number"
            style="
                font-size:34px;
                font-weight:600;
                line-height:1.2;
            ">' .
            intval($active_users) .
        '</div>

                <div
            style="
                margin-top:7px;
                font-size:12px;
                color:#646970;
            ">
            Currently Active Visitors
        </div>

        <div
            style="
                margin-top:12px;
                padding-top:10px;
                border-top:1px solid #f0f0f1;
            ">';

    foreach (
    $active_user_list
    as $active_index => $active_user
) {

        $active_name =
            !empty($active_user->user_name)
                ? $active_user->user_name
                : 'Visitor';

        $active_ip =
            !empty($active_user->ip_address)
                ? $active_user->ip_address
                : 'Unknown IP';

                echo
    '<div
        style="
            margin-bottom:8px;' .
            (
                $active_index > 0
                    ? ' display:none;'
                    : ''
            ) .
            '
        ">

        
        <div
            style="
                font-size:13px;
                font-weight:600;
            ">
            <span class="marseem-active-dot"></span>
            <a
                href="' .
                esc_url(
                    add_query_arg(
                        [
                            'page' =>
                                'marseem-tracker',

                            'visitor_filter' =>
                                $active_user->user_name .
                                '|' .
                                $active_user->ip_address
                        ],
                        admin_url('admin.php')
                    )
                ) .
                '"
                style="text-decoration:none;">
                ' .
                esc_html($active_name) .
                '
            </a>
        </div>
                <div
                    style="
                        margin-left:16px;
                        margin-top:2px;
                        font-size:11px;
                        color:#8c8f94;
                    ">' .
                    esc_html($active_ip) .
                '</div>

            </div>';
    }

    echo
        '</div>

    </div>';
echo
    '<div
        class="marseem-latest-activity-widget"
        style="
            display:inline-block;
            vertical-align:top;
            margin-top:20px;
            margin-bottom:20px;
            margin-left:15px;
            padding:18px 22px;
            background:#fff;
            border:1px solid #dcdcde;
            border-radius:10px;
            min-width:300px;
            box-shadow:0 1px 2px rgba(0,0,0,0.04);
        ">

        <div
            style="
                display:flex;
                align-items:center;
                justify-content:space-between;
                font-size:13px;
                color:#646970;
                margin-bottom:12px;
            ">

            <span>
    Latest Activity
</span>

' .
(
    count($latest_activity) > 1
        ? '<button
            type="button"
            id="marseem-latest-activity-toggle"
            style="
                border:0;
                background:none;
                cursor:pointer;
                font-size:14px;
                color:#646970;
                padding:0;
            ">
            ▼
        </button>'
        : ''
) .
'

        </div>';

if (
    !empty($latest_activity)
) {

   foreach (
    $latest_activity
    as $latest_index => $latest_item
) {
        $latest_name =
            !empty(
                $latest_item->user_name
            )
                ? $latest_item->user_name
                : 'Visitor';

        if (
            $latest_name === 'Guest'
        ) {
            $latest_name =
                'Visitor';
        }

        echo
            '<div
                data-visitor-active="' . intval($latest_item->visitor_is_active ?? 0) . '"
                style="
    padding:8px 0;
    border-bottom:1px solid #f0f0f1;' .
    (
        $latest_index > 0
            ? ' display:none;'
            : ''
    ) .
'
">

                <div
    style="
        font-size:13px;
        font-weight:600;
    ">
    <a
    href="' .
    esc_url(
        add_query_arg(
            [
                'page' =>
                    'marseem-tracker',

                'visitor_filter' =>
                    $latest_item->user_name .
                    '|' .
                    $latest_item->ip_address
            ],
            admin_url('admin.php')
        )
    ) .
    '"
    class="marseem-latest-user-link"
        data-user-name="' .
        esc_attr(
            $latest_name
        ) .
        '"
        data-ip="' .
        esc_attr(
            $latest_item->ip_address
        ) .
        '"
        style="
            color:#46970;
            text-decoration:none;
            cursor:pointer;
        ">
        ' .
        esc_html(
            $latest_name
        ) .
    '</a>
</div>

              <div
    style="
        margin-top:3px;
        font-size:11px;
        color:#8c8f94;
    ">
    ' .
    esc_html(
        $latest_item->ip_address
    ) .
'</div>

<div
    style="
        margin-top:6px;
        font-size:11px;
        color:#646970;
    ">
    ' .
    esc_html(
        $latest_item->action
    ) .
    ' · ' .
    esc_html(
        !empty(
            $latest_item->page_title
        )
            ? marseem_tracker_decode_title($latest_item->page_title)
            : 'Unknown Page'
    ) .
    ' · ' .
    esc_html(
        (function ($seconds) {
            $seconds = max(0, (int) $seconds);
            $minutes = (int) floor($seconds / 60);
            $remaining = $seconds % 60;
            if ($minutes >= 60) {
                $hours = (int) floor($minutes / 60);
                $minutes = $minutes % 60;
                return $hours . 'h ' . $minutes . 'm ' . $remaining . 's active';
            }
            return $minutes . 'm ' . $remaining . 's active';
        })(isset($latest_item->time_spent) ? $latest_item->time_spent : 0)
    ) .
'</div>

<div
    style="
        margin-top:3px;
        font-size:11px;
        color:#8c8f94;
    ">
    ' .
    esc_html(
        $latest_item->created_at
    ) .
'</div>

            </div>';
    }

} else {

    echo
        '<div
            style="
                font-size:12px;
                color:#8c8f94;
                padding:8px 0;
            ">
            No recent activity.
        </div>';
}

echo
    '</div>';
echo
    '<div
        class="marseem-overall-activity-widget"
        style="
            display:inline-block;
            vertical-align:top;
            margin-top:20px;
            margin-bottom:20px;
            margin-left:15px;
            padding:18px 22px;
            background:#fff;
            border:1px solid #dcdcde;
            border-radius:10px;
            min-width:300px;
            box-shadow:0 1px 2px rgba(0,0,0,0.04);
        ">

        <div
            style="
                display:flex;
                align-items:center;
                justify-content:space-between;
                font-size:13px;
                color:#646970;
                margin-bottom:14px;
            ">

            <span>
                Overall Activity
            </span>

        </div>

        <div
            style="
                display:grid;
                grid-template-columns:1fr 1fr;
                gap:14px 20px;
            ">

            <div>
                <div
                    style="
                        font-size:11px;
                        color:#8c8f94;
                        margin-bottom:3px;
                    ">
                    Unique Visitors
                </div>

                
<div
    id="marseem-overall-unique"
    style="
        font-size:22px;
        font-weight:600;
    ">' .
                    number_format(
                        $overall_unique_visitors
                    ) .
                '</div>
            </div>

            <div>
                <div
                    style="
                        font-size:11px;
                        color:#8c8f94;
                        margin-bottom:3px;
                    ">
                    Page Views
                </div>

                <div
                    id="marseem-overall-views"
                    style="
                        font-size:22px;
                        font-weight:600;
                    ">' .
                    number_format(
                        $overall_page_views
                    ) .
                '</div>
            </div>

            <div>
                <div
                    style="
                        font-size:11px;
                        color:#8c8f94;
                        margin-bottom:3px;
                    ">
                    Total Actions
                </div>

                <div
                    id="marseem-overall-actions"
                    style="
                        font-size:22px;
                        font-weight:600;
                    ">' .
                    number_format(
                        $overall_total_actions
                    ) .
                '</div>
            </div>

            <div>
                <div
                    style="
                        font-size:11px;
                        color:#8c8f94;
                        margin-bottom:3px;
                    ">
                    Avg. Time
                </div>

                <div
                    id="marseem-overall-time"
                    style="
                        font-size:22px;
                        font-weight:600;
                    ">' .
                    esc_html(
                        round(
                            $overall_average_time / 60,
                            1
                        )
                    ) .
                    ' min
                </div>
            </div>

        </div>

    </div>';
/*
   
    /*
     * =====================================================
     * SEARCH / BULK
     * =====================================================
     */

    echo
        '<form method="post"
               style="margin-top:12px;">';
echo
    '<input
        type="hidden"
        name="page"
        value="marseem-tracker">';
    wp_nonce_field(
        'marseem_delete_logs_nonce'
    );

    echo
        '<div class="tablenav top">
            <div class="alignleft actions bulkactions">';

  
    echo
        '<input
            type="text"
            name="search"
            placeholder="Search"
            value="' .
            esc_attr($search) .
            '"
            style="margin-left:5px;">';
echo
    '<button
        type="submit"
        name="apply_filters"
        value="1"
        class="button action marseem-tracker-toolbar-button"
        style="margin-left:10px;">
        Apply
    </button>';

echo '
<input type="hidden" name="bulk_action" value="delete">

<button
    type="submit"
    name="apply_bulk_action"
    value="1"
    class="button action marseem-tracker-toolbar-button"
    style="margin-left:5px;">
    Delete Selected
</button>
';

    echo
        '<select
            name="action_filter"
            style="margin-left:4px;">

            <option value="">
                All Actions
            </option>

            <option value="Page View" ' .
                selected(
                    $action_filter,
                    'Page View',
                    false
                ) . '>
                Page View
            </option>

                    </select>';

    echo
        '<select
            name="visitor_filter"
            style="margin-left:4px;">

            <option value="">
                All Visitors
            </option>';

    foreach ($visitor_options as $visitor) {

        $visitor_name =
            !empty($visitor->user_name)
                ? $visitor->user_name
                : 'Visitor';

        $visitor_ip =
            !empty($visitor->ip_address)
                ? $visitor->ip_address
                : 'Unknown IP';

        echo
            '<option
                value="' .
esc_attr(
    $visitor->user_name .
    '|' .
    $visitor->ip_address
) .
'" ' .
                selected(
    $visitor_filter,
    $visitor->user_name .
    '|' .
    $visitor->ip_address,
    false
) .
                '>' .
                esc_html(
                    $visitor_name .
                    ' · ' .
                    $visitor_ip
                ) .
                '</option>';
    }

    echo
        '</select>';
    echo
    '<button
        type="submit"
        name="marseem_clear_logs"
        class="button button-secondary marseem-tracker-toolbar-button"
        style="margin-left:5px;">
        Clear Logs
    </button>';
echo
    '<button
        type="button"
        class="button marseem-tracker-toolbar-button"
        id="marseem-screen-options-toggle"
        style="margin-left:10px;">
        Screen Options ▾
    </button>';
echo
    '<button
        type="button"
        class="button marseem-tracker-toolbar-button"
        id="marseem-data-retention-toggle"
        style="margin-left:10px;">
        Data Retention ▾
    </button>';
echo
    '<button
        type="button"
        class="button marseem-tracker-toolbar-button"
        id="marseem-export-csv"
        style="margin-left:10px;">
        Export CSV ▾
    </button>'; 
 
 echo
    '</div>
    </div>';
$csv_visitors =
    $wpdb->get_results(
        "SELECT
            user_name,
            ip_address
         FROM {$table_name}
         GROUP BY
            user_name,
            ip_address
         ORDER BY
            user_name ASC,
            ip_address ASC"
    );
echo '
<div
    id="marseem-export-csv-options"
    class="marseem-data-retention-options"
    style="display:none;">

    <label
    style="display:flex; align-items:center; margin:0 10px 0 0;">
    <strong>Export logs for:</strong>
</label>

    <select
        id="marseem-export-csv-select">

        <option value="' .
       esc_url(
    wp_nonce_url(
        admin_url(
            'admin-post.php?action=marseem_export_csv'
        ),
        'marseem_export_csv'
    )
).
        '">
            All Visitors
        </option>';

foreach (
    $csv_visitors as $visitor
) {

    $visitor_name =
    !empty(
        $visitor->user_name
    )
        ? $visitor->user_name
        : 'Visitor';

if (
    $visitor_name === 'Guest'
) {
    $visitor_name = 'Visitor';
}
    $visitor_ip =
        $visitor->ip_address;

    $visitor_filter =
        $visitor->user_name .
        '|' .
        $visitor->ip_address;

    echo '
        <option
            value="' .
           esc_url(
    wp_nonce_url(
        add_query_arg(
            [
                'visitor_filter' =>
                    $visitor_filter
            ],
            admin_url(
                'admin-post.php?action=marseem_export_csv'
            )
        ),
        'marseem_export_csv'
    )
) .
            '">
            ' .
            esc_html(
                $visitor_name .
                ' · ' .
                $visitor_ip
            ) .
            '
        </option>';

}

echo '
    </select>

    <button
        type="button"
        class="button"
        id="marseem-export-csv-selected">
        Export
    </button>

</div>';
 /*
 * =====================================================
 * TABLE COLUMN OPTIONS
 * =====================================================
 */
$saved_columns =
    get_user_meta(
        get_current_user_id(),
        'marseem_column_settings',
        true
    );

if (!is_array($saved_columns)) {
    $saved_columns = array();
}

echo '
<div class="marseem-screen-options">

    <div
        id="marseem-column-options"
        class="marseem-column-options"
        style="display:none;"
    >


        <label>
            <input
                type="checkbox"
                data-column="ip"
                checked
            >
            IP Address
        </label>

        <label>
            <input
                type="checkbox"
                data-column="email"
                checked
            >
            User Email
        </label>

        <label>
            <input
                type="checkbox"
                data-column="user"
                checked
            >
            User Name
        </label>

        

        <label>
            <input
                type="checkbox"
                data-column="page-id"
                checked
            >
            Page ID
        </label>

        <label>
            <input
                type="checkbox"
                data-column="page-title"
                checked
            >
            Page Title
        </label>

        

        

        

        

        

        <label>
            <input
                type="checkbox"
                data-column="time"
                checked
            >
            Time Spent
        </label>

        <label>
            <input
                type="checkbox"
                data-column="date"
                checked
            >
            Created At
        </label>
<label>
    <input
        type="checkbox"
        id="marseem-select-all-columns"
    >
    Select All
</label>

        <p style="margin-top:12px;">
            <button
                type="button"
                class="button"
                id="marseem-save-columns"
            >
                Save Columns
            </button>
        </p>

    </div>

</div>';
echo '
<div
    id="marseem-data-retention-options"
    class="marseem-data-retention-options"
    style="display:none;">

    <label>
        <strong>Delete tracking data older than:</strong>
    </label>

    <select
        id="marseem-data-retention-select">

        <option value="0" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 0
        ? 'selected="selected"'
        : ''
) .
'>
    Keep all data
</option>

<option value="1" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 1
        ? 'selected="selected"'
        : ''
) .
'>
    1 day
</option>

<option value="2" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 2
        ? 'selected="selected"'
        : ''
) .
'>
    2 days
</option>

<option value="3" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 3
        ? 'selected="selected"'
        : ''
) .
'>
    3 days
</option>

<option value="7" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 7
        ? 'selected="selected"'
        : ''
) .
'>
    7 days
</option>

<option value="30" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 30
        ? 'selected="selected"'
        : ''
) .
'>
    30 days
</option>

<option value="90" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 90
        ? 'selected="selected"'
        : ''
) .
'>
    90 days
</option>

<option value="180" ' .
(
    (int) get_option(
        'marseem_data_retention',
        0
    ) === 180
        ? 'selected="selected"'
        : ''
) .
'>
    180 days
</option>

        <option value="365" ' .
        (
            (int) get_option(
                'marseem_data_retention',
                0
            ) === 365
                ? 'selected="selected"'
                : ''
        ) .
        '>
            1 year
        </option>

    </select>

   <button
    type="button"
    class="button"
    id="marseem-save-retention">
    Save
</button>

<button
    type="button"
    class="button"
    id="marseem-run-retention"
    style="margin-left:6px;">
    Run Cleanup Now
</button>
</div>';

echo
    '<div style="margin-bottom:25px;"></div>';

echo
    '<table
        id="marseem-tracker-logs"
        class="widefat striped">';

    echo
        '<thead>
            <tr>

                <th class="check-column">
                    <input
                        type="checkbox"
                        id="marseem-select-all">
                </th>

                <th>ID</th>
<th data-column="ip">IP Address</th>
<th data-column="email">User Email</th>
<th data-column="user">User Name</th>

<th data-column="page-id">Page ID</th>
<th data-column="page-title">Page Title</th>





<th data-column="time">Time Spent</th>
<th data-column="date">Created At</th>

            </tr>
        </thead>

        <tbody>';

    if (!empty($logs)) {

        foreach ($logs as $log) {

            $row_style = '';

            $time_seconds =
                max(
                    0,
                    (int) (
                        $log->time_spent ??
                        0
                    )
                );

            $time_display =
                $time_seconds > 0
                    ? gmdate(
                        'H:i:s',
                        $time_seconds
                    )
                    : '00:00:00';

            echo
    '<tr
        data-log-id="' .
        intval(
            $log->id
        ) .
        '"
        class="marseem-log-row"
        data-tracker-active="' . ( !empty($log->visitor_is_active) ? '1' : '0' ) . '"
        data-user-name="' .
        esc_attr(
            $log->user_name
        ) .
        '"
        data-ip="' .
        esc_attr(
            $log->ip_address
        ) .
        '"
        data-visit-id="' .
        esc_attr(
            $log->visit_id
        ) .
        '"
        style="' .
        esc_attr(
            $row_style
        ) .
        '">';

            echo
                '<td class="check-column">
                    <input
                        type="checkbox"
                        name="log_ids[]"
                        value="' .
                        intval(
                            $log->id
                        ) .
                        '">
                </td>';

      echo
    '<td
        class="marseem-log-id-cell"
        data-log-id="' .
        intval(
            $log->id
        ) .
    '">' .

       '<span
    class="marseem-id-hover"
    onclick="alert(\'ID clicked: #' .
    intval(
        $log->id
    ) .
    '\')"
    style="display:inline-block !important; position:relative !important; z-index:999999 !important; cursor:pointer !important;"
    title="Visitor ID: #' .
            intval(
                $log->id
            ) .
        '">' .
            intval(
                $log->id
            ) .
        '</span>' .

    '</td>';
            echo
    '<td data-column="ip">' .
    esc_html(
        $log->ip_address
    ) .
    '</td>';

            echo
    '<td data-column="email">' .
    esc_html(
    !empty(
        $log->user_email
    )
        ? $log->user_email
        : 'No'
) .
    '</td>';

echo
    '<td data-column="user">' .
    (
        !empty($log->user_email) &&
        $log->user_email !== 'No' &&
        !empty($log->user_name) &&
        $log->user_name !== 'Visitor'
            ? '<span class="marseem-user-name-text' . (!empty($log->visitor_is_active) ? ' marseem-active-user-name' : '') . '">' .
                esc_html(
                    $log->user_name
                ) .
              '</span>'
            : '<span class="marseem-user-name-text' . (!empty($log->visitor_is_active) ? ' marseem-active-user-name' : '') . '">' .
                esc_html(
                    !empty($log->user_name)
                        ? $log->user_name
                        : 'Visitor'
                ) .
              '</span>'
    ) .
    '</td>';           
    echo
    '<td data-column="page-id">' .
    (
        $log->page_id !== null
            ? intval(
                $log->page_id
            )
            : ''
    ) .
    '</td>';

            echo
    '<td data-column="page-title">' .
    esc_html(
        !empty(
            $log->page_title
        )
            ? marseem_tracker_decode_title($log->page_title)
            : 'Unknown'
    ) .
    '</td>';

echo
    '<td data-column="time">' .
    esc_html(
        $time_display
    ) .
    '</td>';

echo
    '<td data-column="date">' .
    esc_html(
        $log->created_at
    ) .
    '</td>';

echo '</tr>';
        }

    } else {

        echo
            '<tr>
                <td colspan="10">
                    No logs yet.
                </td>
            </tr>';
    }

    echo
        '</tbody>
        </table>';

       ?>

<?php

    /*
     * =====================================================
     * PAGINATION
     * =====================================================
     */

    
if (
    empty($action_filter) &&
    $total_pages > 1
) {


        echo
            '<div class="tablenav">
                <div class="tablenav-pages">';

        for (
            $i = 1;
            $i <= $total_pages;
            $i++
        ) {

            $class =
                $i == $paged
                    ? 'page-number current'
                    : 'page-number';

            $pagination_url =
                add_query_arg(
                    [
                        'page' =>
                            'marseem-tracker',

                        'paged' =>
                            $i,

                        'search' =>
                            $search,

'action_filter' =>
    $action_filter
                    ],
                    admin_url(
                        'admin.php'
                    )
                );

            echo
                '<a
                    class="' .
                    esc_attr(
                        $class
                    ) .
                    '"
                    href="' .
                    esc_url(
                        $pagination_url
                    ) .
                    '">' .
                    intval($i) .
                '</a> ';
        }

        echo
            '</div>
            </div>';
    }

    echo
        '</form></div>';
}
/*
 * Bulk active-page heartbeat.
 *
 * Each browser tab keeps a short-lived list of its own open page-view IDs
 * in same-origin localStorage. A single request refreshes all currently
 * live page-view rows, so multiple open tabs remain visible as active.
 * Finished visits are never reactivated.
 */
function marseem_tracker_bulk_heartbeat() {
    check_ajax_referer('marseem_tracker_nonce', 'nonce');

    global $wpdb;
    $table_name = marseem_tracker_table_name();

    $raw_ids = isset($_POST['visit_ids']) && is_string($_POST['visit_ids'])
        ? wp_unslash($_POST['visit_ids'])
        : '[]';
    $visit_ids = json_decode($raw_ids, true);

    if (!is_array($visit_ids)) {
        wp_send_json_error(['message' => 'Invalid visit list.'], 400);
    }

    $visit_ids = array_values(array_unique(array_filter(
        array_map(function($id) {
            return substr(sanitize_text_field((string) $id), 0, 64);
        }, $visit_ids),
        function($id) {
            return $id !== '';
        }
    )));

    // Bound request size and avoid an unnecessarily large SQL statement.
    $visit_ids = array_slice($visit_ids, 0, 30);

    if (empty($visit_ids)) {
        wp_send_json_success(['updated' => 0]);
    }

    $placeholders = implode(',', array_fill(0, count($visit_ids), '%s'));
    $updated = $wpdb->query(
        $wpdb->prepare(
            "UPDATE `{$table_name}`
             SET is_active = 1, created_at = %s
             WHERE action = 'Page View'
               AND visit_finished = 0
               AND visit_id IN ({$placeholders})",
            ...array_merge([current_time('mysql')], $visit_ids)
        )
    );
    if ($updated === false) {
        wp_send_json_error(['message' => 'Bulk heartbeat update failed.'], 500);
    }

    wp_send_json_success(['updated' => (int) $updated]);
}
add_action('wp_ajax_marseem_tracker_bulk_heartbeat', 'marseem_tracker_bulk_heartbeat');
add_action('wp_ajax_nopriv_marseem_tracker_bulk_heartbeat', 'marseem_tracker_bulk_heartbeat');

add_action(
    'wp_ajax_marseem_tracker_get_active_users',
    function() {
        check_ajax_referer('marseem_tracker_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Not allowed.'], 403);
        }

        global $wpdb;
        $table_name = marseem_tracker_table_name();
        $active_cutoff = current_datetime()->modify('-120 seconds')->format('Y-m-d H:i:s');

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE `{$table_name}`
                 SET is_active = 0
                 WHERE action = 'Page View'
                   AND is_active = 1
                   AND created_at < %s",
                $active_cutoff
            )
        );

        $active_users = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*)
                 FROM (
                     SELECT user_name, ip_address
                     FROM `{$table_name}`
                     WHERE action = 'Page View'
                       AND is_active = 1
                       AND created_at >= %s
                     GROUP BY user_name, ip_address
                 ) AS active_visitors",
                $active_cutoff
            )
        );

        $active_user_list = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    current_row.id,
                    current_row.visit_id,
                    current_row.user_name,
                    current_row.user_email,
                    current_row.ip_address,
                    current_row.page_id,
                    current_row.page_title,
                    current_row.action,
                    current_row.time_spent,
                    current_row.created_at AS last_seen
                 FROM `{$table_name}` AS current_row
                 WHERE current_row.action = 'Page View'
                   AND current_row.is_active = 1
                   AND current_row.created_at >= %s
                 ORDER BY current_row.created_at DESC",
                $active_cutoff
            )
        );

        foreach ($active_user_list as $active_user) {
            $active_user->page_title = marseem_tracker_decode_title($active_user->page_title ?? '');
            $active_stats = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT
                        COALESCE(SUM(CASE WHEN time_spent IS NOT NULL THEN time_spent ELSE 0 END), 0) AS total_time,
                        COALESCE(SUM(CASE WHEN action = 'Page View' THEN 1 ELSE 0 END), 0) AS page_views,
                        COUNT(*) AS total_actions
                     FROM `{$table_name}`
                     WHERE user_name = %s
                       AND ip_address = %s",
                    $active_user->user_name,
                    $active_user->ip_address
                )
            );

            $active_user->total_time = $active_stats ? (int) $active_stats->total_time : 0;
            $active_user->page_views = $active_stats ? (int) $active_stats->page_views : 0;
            $active_user->total_actions = $active_stats ? (int) $active_stats->total_actions : 0;
        }

        wp_send_json_success([
            'count' => $active_users,
            'users' => $active_user_list,
        ]);
    }
);

add_action(
    'wp_ajax_marseem_tracker_get_overall_activity',
    function() {
        check_ajax_referer('marseem_tracker_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Not allowed.'], 403);
        }

        global $wpdb;
        nocache_headers();
        $table_name = marseem_tracker_table_name();

        $overall = $wpdb->get_row(
            "SELECT
                COUNT(
                    DISTINCT CONCAT(user_name, '|', ip_address)
                ) AS unique_visitors,
                SUM(
                    CASE WHEN action = 'Page View'
                    THEN 1 ELSE 0 END
                ) AS page_views,
                COUNT(*) AS total_actions,
                AVG(time_spent) AS average_time
            FROM {$table_name}"
        );

        wp_send_json_success([
            'unique_visitors' => (int) ($overall->unique_visitors ?? 0),
            'page_views'      => (int) ($overall->page_views ?? 0),
            'total_actions'   => (int) ($overall->total_actions ?? 0),
            'average_time'    => (int) ($overall->average_time ?? 0),
            'refreshed_at'    => current_time('mysql')
        ]);
    }
);

add_action(
    'wp_ajax_marseem_tracker_get_latest_activity',
    function() {
        check_ajax_referer('marseem_tracker_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Not allowed.'], 403);
        }

        global $wpdb;

        $table_name =
            marseem_tracker_table_name();

        $active_cutoff = current_datetime()->modify('-120 seconds')->format('Y-m-d H:i:s');
        $latest_activity =
            $wpdb->get_results(
                $wpdb->prepare(
"SELECT
    activity_row.id,
    activity_row.visit_id,
    activity_row.user_name,
    activity_row.user_email,
    activity_row.ip_address,
    activity_row.page_id,
    activity_row.page_title,
    activity_row.action,
    activity_row.time_spent,
    activity_row.created_at,
    CASE WHEN EXISTS (
        SELECT 1
        FROM {$table_name} AS active_visit
        WHERE active_visit.user_name = activity_row.user_name
          AND active_visit.ip_address = activity_row.ip_address
          AND active_visit.action = 'Page View'
          AND active_visit.is_active = 1
          AND active_visit.created_at >= %s
        LIMIT 1
    ) THEN 1 ELSE 0 END AS visitor_is_active
 FROM {$table_name} AS activity_row
 ORDER BY activity_row.id DESC
 LIMIT %d",
$active_cutoff,
10
                )
            );

        foreach ((array) $latest_activity as $activity_item) {
            if (isset($activity_item->page_title)) {
                $activity_item->page_title = marseem_tracker_decode_title($activity_item->page_title);
            }
        }

        wp_send_json_success(
            [
                'activities' =>
                    $latest_activity
            ]
        );
    }
);
add_action(
    'wp_ajax_marseem_save_column',
    'marseem_save_column'
);

function marseem_save_column() {

    check_ajax_referer('marseem_columns_nonce', 'nonce');

    if (
        !is_user_logged_in() ||
        !current_user_can('manage_options')
    ) {
        wp_send_json_error();
    }

    $column =
        isset($_POST['column'])
            ? sanitize_key($_POST['column'])
            : '';

    $visible =
        isset($_POST['visible'])
            ? (int) $_POST['visible']
            : 1;

    if (!$column) {
        wp_send_json_error();
    }

    $settings =
        get_user_meta(
            get_current_user_id(),
            'marseem_column_settings',
            true
        );

    if (!is_array($settings)) {
        $settings = [];
    }

    $settings[$column] =
        $visible ? 1 : 0;

    update_user_meta(
        get_current_user_id(),
        'marseem_column_settings',
        $settings
    );

    wp_send_json_success();
}
add_action(
    'wp_ajax_marseem_save_columns',
    'marseem_save_columns'
);

function marseem_save_columns() {
check_ajax_referer('marseem_columns_nonce', 'nonce');

    if (
        !is_user_logged_in() ||
        !current_user_can('manage_options')
    ) {
        wp_send_json_error();
    }

    $columns =
        isset($_POST['columns'])
            ? json_decode(
                stripslashes(
                    $_POST['columns']
                ),
                true
            )
            : [];

    if (!is_array($columns)) {
        wp_send_json_error();
    }

    $allowed_columns = array(
        'ip',
        'email',
        'user',
        'page-id',
        'page-title',
        'time',
        'date'
    );

    $settings = array();

    foreach (
        $allowed_columns as $column
    ) {

        $settings[$column] =
            (
                isset($columns[$column]) &&
                (int) $columns[$column] === 1
            )
                ? 1
                : 0;
    }

    update_user_meta(
        get_current_user_id(),
        'marseem_column_settings',
        $settings
    );

    wp_send_json_success();
}
/* =========================================================
   RECENT ACTIVITY
========================================================= */

function marseem_display_recent_activity() {

    $logs =
        get_transient(
            'marseem_tracker_logs'
        ) ?: [];


    $current_time =
        current_time('timestamp');

    $recent_threshold =
        60;

    $recent_logs =
        array_filter(
            $logs,
            function($log)
            use (
                $current_time,
                $recent_threshold
            ) {

                return isset(
                    $log['timestamp']
                ) &&
                $log['timestamp']
                    >= (
                        $current_time -
                        $recent_threshold
                    );
            }
        );

    if (empty($recent_logs)) {
        return;
    }


    /*
     * Get newest recent activity.
     */

    $recent_logs =
        array_values(
            $recent_logs
        );

    $latest =
        end(
            $recent_logs
        );

    if (empty($latest)) {
        return;
    }


    $action =
        isset($latest['action'])
            ? $latest['action']
            : 'Activity';

    $message =
        ucwords(
            str_replace(
                ['_', '-'],
                ' ',
                $action
            )
        );

    ?>

    <div
        id="recent-activity-bubble"
        style="
            display:none;
            position:fixed;
            right:20px;
            bottom:20px;
            z-index:999999;
            background:#ffffff;
            border:1px solid #ddd;
            border-radius:8px;
            box-shadow:0 4px 18px rgba(0,0,0,.15);
            padding:12px 16px;
            font-size:14px;
            line-height:1.4;
        "
    >
        <?php echo esc_html($message); ?>
    </div>

    
    <?php
}

/* =========================================================
   SCREEN OPTIONS / COLUMN CONTROLS
========================================================= */

function marseem_column_controls_script() {

    $saved_columns =
        get_user_meta(
            get_current_user_id(),
            'marseem_column_settings',
            true
        );

    if (!is_array($saved_columns)) {
        $saved_columns = array();
    }

    ?>

    
    <?php
}


add_action(
    'wp_footer',
    'marseem_display_recent_activity'
);

add_action(
    'admin_footer',
    'marseem_column_controls_script'
);



/**
 * Suggest privacy-policy wording for the data collected by this plugin.
 * This Lite edition does not perform country detection or contact a geolocation provider.
 */
function marseem_tracker_add_privacy_policy_content() {
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }

    $content = '<p>Marseem User Journey Tracker records visitor activity on this website. Depending on site configuration, this can include IP address, browser user agent, visitor/session identifiers, page details (page ID and title), activity type, and time spent. These records are stored in this WordPress site database and can be viewed or exported by site administrators. The plugin includes data-retention controls; administrators should configure a retention period appropriate to their needs.</p>';

    wp_add_privacy_policy_content('Marseem User Journey Tracker', wp_kses_post($content));
}
add_action('admin_init', 'marseem_tracker_add_privacy_policy_content');


/** Register the WordPress personal-data exporter for records with an email address. */
function marseem_tracker_register_privacy_exporter($exporters) {
    $exporters['marseem-user-journey-tracker'] = array(
        'exporter_friendly_name' => __('Marseem User Journey Tracker', 'marseem-user-journey-tracker'),
        'callback' => 'marseem_tracker_privacy_exporter',
    );
    return $exporters;
}
add_filter('wp_privacy_personal_data_exporters', 'marseem_tracker_register_privacy_exporter');

function marseem_tracker_privacy_exporter($email_address, $page = 1) {
    global $wpdb;
    $table = marseem_tracker_table_name();
    $limit = 100;
    $offset = max(0, ((int) $page - 1) * $limit);
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, user_name, user_email, ip_address, user_agent, visitor_id, session_id, page_id, page_title, action, time_spent, created_at
         FROM `{$table}` WHERE user_email = %s ORDER BY id ASC LIMIT %d OFFSET %d",
        $email_address, $limit, $offset
    ), ARRAY_A);

    $data = array();
    foreach ((array) $rows as $row) {
        $data[] = array(
            'group_id' => 'marseem-tracker',
            'group_label' => __('Visitor activity', 'marseem-user-journey-tracker'),
            'item_id' => 'activity-' . (int) $row['id'],
            'data' => array(
                array('name' => __('Name', 'marseem-user-journey-tracker'), 'value' => $row['user_name']),
                array('name' => __('Email', 'marseem-user-journey-tracker'), 'value' => $row['user_email']),
                array('name' => __('IP address', 'marseem-user-journey-tracker'), 'value' => $row['ip_address']),
                array('name' => __('Browser user agent', 'marseem-user-journey-tracker'), 'value' => $row['user_agent']),
                array('name' => __('Visitor ID', 'marseem-user-journey-tracker'), 'value' => $row['visitor_id']),
                array('name' => __('Session ID', 'marseem-user-journey-tracker'), 'value' => $row['session_id']),
                array('name' => __('Page ID', 'marseem-user-journey-tracker'), 'value' => $row['page_id']),
                array('name' => __('Page title', 'marseem-user-journey-tracker'), 'value' => $row['page_title']),
                array('name' => __('Activity', 'marseem-user-journey-tracker'), 'value' => $row['action']),
                array('name' => __('Time spent (seconds)', 'marseem-user-journey-tracker'), 'value' => $row['time_spent']),
                array('name' => __('Date', 'marseem-user-journey-tracker'), 'value' => $row['created_at']),
            ),
        );
    }

    return array(
        'data' => $data,
        'done' => count($rows) < $limit,
    );
}

/** Register the WordPress personal-data eraser for records with an email address. */
function marseem_tracker_register_privacy_eraser($erasers) {
    $erasers['marseem-user-journey-tracker'] = array(
        'eraser_friendly_name' => __('Marseem User Journey Tracker', 'marseem-user-journey-tracker'),
        'callback' => 'marseem_tracker_privacy_eraser',
    );
    return $erasers;
}
add_filter('wp_privacy_personal_data_erasers', 'marseem_tracker_register_privacy_eraser');

function marseem_tracker_privacy_eraser($email_address, $page = 1) {
    global $wpdb;
    $table = marseem_tracker_table_name();
    $limit = 100;

    // Always process the first remaining batch. WordPress calls the eraser again
    // when done is false; deleting an offset-based batch would otherwise skip rows.
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM `{$table}` WHERE user_email = %s ORDER BY id ASC LIMIT %d",
        $email_address,
        $limit
    ));

    $removed = 0;
    if (!empty($ids)) {
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $removed = (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM `{$table}` WHERE id IN ({$placeholders})",
                ...array_map('intval', $ids)
            )
        );
    }

    $remaining = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM `{$table}` WHERE user_email = %s",
        $email_address
    ));

    return array(
        'items_removed' => $removed > 0,
        'items_retained' => false,
        'messages' => array(),
        'done' => 0 === $remaining,
    );
}

function marseem_tracker_enqueue_admin_styles($hook) {
    if (strpos($hook, 'marseem') === false) {
        return;
    }

    wp_enqueue_style(
        'marseem-tracker-admin-dashboard',
        MARSEEM_TRACKER_URL . 'css/admin-dashboard.css',
        [],
        '4.4.2'
    );

    // Add the current user's saved column visibility before styles are printed.
    $saved_columns = get_user_meta(
        get_current_user_id(),
        'marseem_column_settings',
        true
    );

    if (is_array($saved_columns)) {
        $allowed_columns = [
            'date',
            'email',
            'ip',
            'page-id',
            'page-title',
            'time',
            'user',
        ];

        $column_css = '';

        foreach ($saved_columns as $column => $visible) {
            $column = sanitize_key($column);

            if (
                in_array($column, $allowed_columns, true) &&
                (int) $visible === 0
            ) {
                $column_css .=
                    '#marseem-tracker-logs [data-column="' .
                    $column .
                    '"] { display: none; }';
            }
        }

        if ($column_css !== '') {
            wp_add_inline_style(
                'marseem-tracker-admin-dashboard',
                $column_css
            );
        }
    }
}


add_action('admin_enqueue_scripts', 'marseem_tracker_enqueue_admin_styles');
function marseem_tracker_enqueue_admin_dashboard_script($hook) {
    if (strpos($hook, 'marseem') === false) {
        return;
    }

    wp_enqueue_script(
        'marseem-tracker-admin-dashboard',
        MARSEEM_TRACKER_URL . 'js/admin-dashboard.js',
        [],
        '4.4.2',
        true
    );

    wp_localize_script(
        'marseem-tracker-admin-dashboard',
        'marseemAdminDashboard',
        [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('marseem_tracker_nonce'),
            'retentionNonce' => wp_create_nonce('marseem_retention_nonce'),
            'savedWidgetOrder' => get_user_meta(get_current_user_id(), 'marseem_widget_order', true),
'savedColumns' => get_user_meta(get_current_user_id(), 'marseem_column_settings', true),
'columnsNonce' => wp_create_nonce('marseem_columns_nonce'),
        ]
    );
}
add_action('admin_enqueue_scripts', 'marseem_tracker_enqueue_admin_dashboard_script');

function marseem_tracker_enqueue_dashboard_styles() {
    wp_enqueue_style(
        'marseem-tracker-dashboard',
        MARSEEM_TRACKER_URL . 'css/dashboard.css',
        [],
        '4.4.2'
    );
}
add_action('wp_enqueue_scripts', 'marseem_tracker_enqueue_dashboard_styles');
