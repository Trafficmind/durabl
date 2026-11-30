<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * The sentences a finding adds about what to do with its file: one about deletion, chosen by
 * the reason DeletePolicy gave, and one about restoring a modified file whose release cannot be
 * fetched. Empty where nothing needs saying.
 */
final class DeleteAdvice {

	public static function for_reason( string $reason ): string {
		switch ( $reason ) {
			case DeletePolicy::REASON_UNOFFICIAL_IN_COMPONENT:
				return __( 'Not part of the official release. Delete it only if nothing loads it.', 'durabl' );
			case DeletePolicy::REASON_CORE:
				return __( 'Part of WordPress, so deletion is not offered. Reinstall WordPress and check the file.', 'durabl' );
			case DeletePolicy::REASON_UNVERIFIABLE_COMPONENT:
				return __( 'This component has no official checksums, so deletion is not offered. Check the file with its vendor.', 'durabl' );
			case DeletePolicy::REASON_REQUIRED_FILE:
				return __( 'The site needs this file, so deletion is not offered. Clean it or restore a clean copy.', 'durabl' );
			case DeletePolicy::REASON_MUST_USE:
				return __( 'A must-use plugin, loaded on every request. Delete it only if you did not add it and your host did not install it.', 'durabl' );
			case DeletePolicy::REASON_MUST_USE_INCLUDE:
				return __( 'A must-use plugin may load this file, and a missing one stops the whole site, so deletion is not offered. If you did not add it, remove it over FTP or SSH together with the plugin that loads it.', 'durabl' );
			case DeletePolicy::REASON_PRELOADED:
				return __( 'PHP runs this file before WordPress loads, so deletion is not offered: without it the whole site, wp-admin included, would stop. Clean it, or remove it over FTP or SSH together with the setting that loads it.', 'durabl' );
			case DeletePolicy::REASON_PRELOAD_UNKNOWN:
				return __( 'PHP may run this file before WordPress loads (a setting or wp-config.php loads a file here that could not be determined), so deletion is not offered. Clean it, or remove it over FTP or SSH once you know nothing loads it.', 'durabl' );
			case DeletePolicy::REASON_CONFIG_FILE:
				return __( 'This file holds PHP settings, so deletion is not offered. Remove the suspicious lines.', 'durabl' );
			default:
				return '';
		}
	}

	/**
	 * What to do instead of restoring a modified file whose release is not on WordPress.org:
	 * only `action_flags()` answers `can_diff` false, and only for such a file.
	 *
	 * @param array<string,mixed> $flags A finding's action flags, or its context.
	 */
	public static function for_restore( array $flags ): string {
		if ( false !== ( $flags['can_diff'] ?? null ) ) {
			return '';
		}

		return __( 'This release is not available from WordPress.org, so the original cannot be restored. Reinstall the plugin from its source.', 'durabl' );
	}

	/**
	 * Both sentences a finding's flags call for, with no description before them.
	 *
	 * @param array<string,mixed> $flags A finding's action flags, or its context.
	 */
	public static function for_flags( array $flags ): string {
		return Sentences::join( self::for_reason( (string) ( $flags['delete_reason'] ?? '' ) ), self::for_restore( $flags ) );
	}

	/** Appends the advice for a reason to a description. */
	public static function append( string $description, string $reason ): string {
		$advice = self::for_reason( $reason );
		return '' === $advice ? $description : Sentences::join( $description, $advice );
	}
}
