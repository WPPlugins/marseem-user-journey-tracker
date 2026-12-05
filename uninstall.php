
<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Clear the plugin's scheduled task.
wp_clear_scheduled_hook('marseem_data_retention_daily');

// Remove plugin settings.
delete_option('marseem_tracker_enable_country_lookup');
delete_option('marseem_tracker_delete_data_on_uninstall');

// Remove plugin-specific user preferences.
delete_metadata('user', 0, 'marseem_dark_mode', '', true);
delete_metadata('user', 0, 'marseem_column_settings', '', true);
delete_metadata('user', 0, 'marseem_widget_order', '', true);

// Tracking activity data is intentionally preserved.
// The database table is NOT deleted.
