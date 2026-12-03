<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Keeps all data unless the owner ticked "delete all Eh? Feedback data" (per site).
 * With the box ticked it removes, on every site of a network: our tables, options, transients,
 * scheduled events, per-person settings, stored capabilities and the private uploads folder.
 *
 * @package EhFeedback
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-eh-feedback-visibility.php';
require_once __DIR__ . '/includes/class-eh-feedback-schema.php';
require_once __DIR__ . '/includes/class-eh-feedback-files.php';
require_once __DIR__ . '/includes/class-eh-feedback-recordings.php';
require_once __DIR__ . '/includes/class-eh-feedback-settings.php';
require_once __DIR__ . '/includes/class-eh-feedback-roles.php';
// Eh_Feedback_Features is built from these traits (0.14.2 split): without them PHP stops with
// "Trait not found" and nothing is deleted.
require_once __DIR__ . '/includes/trait-eh-feedback-features-unread.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-groups.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-tags.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-archive.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-mentions.php';
require_once __DIR__ . '/includes/trait-eh-feedback-features-notifications.php';
require_once __DIR__ . '/includes/class-eh-feedback-features.php';
require_once __DIR__ . '/includes/class-eh-feedback-support.php';

Eh_Feedback_Schema::uninstall_all();
