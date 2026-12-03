<?php
/**
 * The support messages shown to owners and team members on the plugin's own dashboard screens.
 *
 * This file is the only place the texts live. It ships inside the plugin, so the messages change
 * only when the plugin is updated: nothing is downloaded from anywhere. To change a message, edit
 * this file. Rules (checked when a message is shown, wrong entries are skipped):
 *
 * - 'id'    short unique name (letters, numbers, dashes).
 * - 'text'  plain text, one or two friendly sentences. No HTML (it is shown as text).
 * - 'label' the link's words, plain text.
 * - 'url'   a plain https:// link. It opens in a new tab. No tracking, no pictures, no scripts.
 *
 * The messages take turns (a different one each hour).
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

// Owner, 2026-12-02: one short credit line, no asking.
return array(
	array(
		'id'    => 'credit',
		'text'  => 'Eh? Feedback by Oscar Santiago.',
		'label' => 'osantiago.ca',
		'url'   => 'https://osantiago.ca/',
	),
);
