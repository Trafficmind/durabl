<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;

defined( 'ABSPATH' ) || exit;

/**
 * What a finding by a malware signature shows of that signature: the matched text and
 * the signature's description. Both are part of Deep File Inspection
 * ({@see FeaturesState::FILE_INSPECTION}); a site without it gets the finding, its
 * severity and its actions, and `context.details_locked` in place of the two. What to do
 * with the file (why it cannot be deleted, why it cannot be restored) is not the
 * signature's and stays: it is rebuilt from the finding's flags, so the row that has no
 * Delete or Repair button still says why.
 *
 * Applied **on output only**: the stored finding keeps both, so they appear the moment the
 * capability is granted, with no new scan. A finding is a signature's when its context
 * names a `signature_id`; the remote (AI) verdicts, the blocklist findings and every other
 * type carry none and are never touched. A pattern the administrator wrote (Scan settings →
 * Advanced) is theirs, not the catalogue's: no plan check covers it, so its findings are
 * never withheld.
 */
final class SignatureDetailsGate {

	/**
	 * Whether this finding's signature details are withheld from the caller.
	 *
	 * @param array<string,mixed>|null $context
	 */
	public static function withholds( ?array $context ): bool {
		$id = null === $context ? '' : (string) ( $context['signature_id'] ?? '' );
		if ( '' === $id || self::is_users_own( $id, (string) ( $context['signature_src'] ?? '' ) ) ) {
			return false;
		}

		return ! AccessGate::feature( FeaturesState::FILE_INSPECTION );
	}

	/**
	 * Whether the signature is one the administrator added: both marks `user_signatures()` gives
	 * it, so a catalogue row cannot pass as one by naming only a source.
	 */
	private static function is_users_own( string $id, string $source ): bool {
		return LocalSignatureScanner::USER_SOURCE === $source && 0 === strpos( $id, LocalSignatureScanner::USER_ID_PREFIX );
	}

	/**
	 * The finding's `long_message` and `context` as they leave the plugin.
	 *
	 * @param string|null              $long_message
	 * @param array<string,mixed>|null $context
	 * @return array{0:string|null,1:array<string,mixed>|null} `[ long_message, context ]`.
	 */
	public static function apply( $long_message, ?array $context ): array {
		if ( ! self::withholds( $context ) ) {
			return array( $long_message, $context );
		}

		unset( $context['matched_text'] );
		$context['details_locked'] = true;

		$advice = DeleteAdvice::for_flags( $context );

		return array( '' === $advice ? null : $advice, $context );
	}
}
