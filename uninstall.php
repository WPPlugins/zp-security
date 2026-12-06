<?php

/** Uninstall — purge data only when the user explicitly opted in (default off). */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require __DIR__ . '/autoload.php';

/**
 * A site that never booted a build after the zpdock prefix rename still holds its
 * rows under the old names. Move them first, so everything below deletes one
 * spelling and nothing is left behind (root docs/build/zpdock-prefix.md §3.3). A
 * scope already done is one array lookup.
 */
if (class_exists(\Zpdock\Framework\Migrate\PrefixMigrator::class)) {
    \Zpdock\Framework\Migrate\PrefixMigrator::run('zp-security:framework', \Zpdock\Framework\Migrate\Plan::perSlug('zp-security'));
    \Zpdock\Framework\Migrate\PrefixMigrator::run('zp-security', \Zpdock\Framework\Migrate\Plan::from(\Zpdock\Security\Support\Prefix::plan()));
}

if (get_option('zpdock_zp-security_delete_data')) {
    // The lockouts and activity-log events tables + the schema version marker.
    // TODO(integrity-scan): delete this plugin's rows from the shared zpdock_jobs table.
    \Zpdock\Security\Schema::drop();
    // activity-log's pruner state (Log\Pruner::LAST_OPTION / STATUS_OPTION).
    delete_option('zpdock_security_log_last_prune');
    delete_option('zpdock_security_log_status');
    // ip-rules: the admin's list, its compiled index and the enforcer's hits
    // (Rules\Store::OPTION, Rules\Index::OPTION, Rules\Store::HITS_OPTION).
    delete_option('zpdock_security_ip_rules');
    delete_option('zpdock_security_ip_rules_index');
    delete_option('zpdock_security_ip_rules_hits');
    // Modules, settings, notices — and, once the framework's lifecycle slice lands,
    // `_license` + `_license_token`, the updates transient and the verify cron.
    // `_installation_id` is kept (lifecycle spec); the three license options are
    // the framework's to purge, never deleted here.
    \Zpdock\Framework\Lifecycle\Uninstaller::purge('zp-security');
    delete_option('zpdock_zp-security_proxy_notice');
    delete_option('zpdock_zp-security_artifacts_version');
    delete_option('zpdock_zp-security_delete_data');
}
