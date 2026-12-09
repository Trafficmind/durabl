<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * What a finding by a catalogue signature says about that signature as it leaves the plugin.
 *
 * The matched text is the scan's own result and is shown to every site (wordpress.org
 * guideline 5: what the free scan finds is not locked). The signature's description is
 * Deep File Inspection's ({@see FeaturesState::FILE_INSPECTION}) and the plugin stores none
 * ({@see MalwareSignaturesProvider}), so `long_message` is rebuilt here, whatever the stored
 * row holds: the description {@see SignatureDescriptions} keeps while the capability is held,
 * then the advice on what to do with the file (why it cannot be deleted, why it cannot be
 * restored), rebuilt from the finding's flags so the row with no Delete or Repair button still
 * says why. A site without the capability gets `context.details_locked` in place of the
 * description.
 *
 * Applied **on output**, so a grant shows the descriptions with no new scan; the stored row of
 * such a finding keeps no text at all ({@see self::stored_message()}). A finding is
 * a catalogue signature's when its context names a `signature_id`; the remote (AI) verdicts,
 * the blocklist findings and every other type carry none and are never touched. A pattern the
 * administrator wrote (Scan settings → Advanced) is theirs, not the catalogue's: its finding
 * keeps the text it was stored with.
 */
final class SignatureDetailsGate {

	/**
	 * Whether the signature is one the administrator added: both marks `user_signatures()` gives
	 * it, so a catalogue row cannot pass as one by naming only a source.
	 */
	private static function is_users_own( string $id, string $source ): bool {
		return LocalSignatureScanner::USER_SOURCE === $source && 0 === strpos( $id, LocalSignatureScanner::USER_ID_PREFIX );
	}

	/**
	 * Whether the finding is a catalogue signature's.
	 *
	 * @param array<string,mixed>|null $context
	 */
	public static function is_catalogue_finding( ?array $context ): bool {
		$id = null === $context ? '' : (string) ( $context['signature_id'] ?? '' );

		return '' !== $id && ! self::is_users_own( $id, (string) ( $context['signature_src'] ?? '' ) );
	}

	/**
	 * The `long_message` a finding is stored with: none for a catalogue signature's finding,
	 * whatever the writer passed, and the message as given for every other finding.
	 *
	 * The text of a catalogue finding is rebuilt on output ({@see self::apply()}), so nothing
	 * shown is lost, and no stored row can hold the signature's description: not one built
	 * from a catalogue an earlier build cached, and not one copied from another stored row.
	 * Every writer of `scan_issues` and `scan_incremental_findings` passes its message through
	 * here.
	 *
	 * @param array<string,mixed>|null $context
	 */
	public static function stored_message( ?string $long_message, ?array $context ): ?string {
		return self::is_catalogue_finding( $context ) ? null : $long_message;
	}

	/**
	 * The finding's `long_message` and `context` as they leave the plugin.
	 *
	 * @param string|null              $long_message
	 * @param array<string,mixed>|null $context
	 * @return array{0:string|null,1:array<string,mixed>|null} `[ long_message, context ]`.
	 */
	public static function apply( $long_message, ?array $context ): array {
		if ( null === $context || ! self::is_catalogue_finding( $context ) ) {
			return array( $long_message, $context );
		}

		if ( ! AccessGate::feature( FeaturesState::FILE_INSPECTION ) ) {
			$context['details_locked'] = true;
		}

		$text = Sentences::join(
			SignatureDescriptions::for_id( (string) $context['signature_id'] ),
			DeleteAdvice::for_flags( $context )
		);

		return array( '' === $text ? null : $text, $context );
	}
}
