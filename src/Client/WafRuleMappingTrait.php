<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Shared id/action translation for the WAF rule connections that mirror a
 * panel rule 1:1 (Access Rules, Custom Rules, Rate Limits) — not a general
 * `AbstractConnection` concern, only this trio speaks this contract.
 */
trait WafRuleMappingTrait {

	/** Panel dashed UUID → plugin 32-hex id. */
	protected function normalize_id( string $id ): string {
		return strtolower( str_replace( '-', '', $id ) );
	}

	/**
	 * Plugin 32-hex id → dashed 8-4-4-4-12 UUID (the edge/panel key format the
	 * activity-stats query matches against). A value that isn't a clean 32-hex
	 * string is returned unchanged.
	 */
	protected function to_dashed( string $hex ): string {
		$hex = strtolower( (string) preg_replace( '/[^0-9a-f]/', '', $hex ) );
		if ( 32 !== strlen( $hex ) ) {
			return $hex;
		}

		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}

	/**
	 * Panel enforcement key → local UI action: `nginx_ban` → `block`. Returns
	 * null for anything else (`challenge`, `allow`, or an unrecognised value) so
	 * each caller applies its own fallback.
	 */
	protected function map_ban_action_from_remote( string $action ): ?string {
		return 'nginx_ban' === $action ? 'block' : null;
	}

	/**
	 * Log one warning for a panel response whose rows carry an action outside the
	 * plugin contract (`nginx_ban`, `challenge`, `allow`). Such a row is still
	 * shown with its raw action; the warning is what makes the panel regression
	 * visible.
	 *
	 * @param array<int, mixed> $rows  Panel rows of one response.
	 * @param string            $field The row's action field.
	 */
	protected function warn_on_unknown_actions( array $rows, string $field ): void {
		$actions = array_unique( array_map( 'strval', array_column( $rows, $field ) ) );
		$unknown = array_diff( $actions, array( 'nginx_ban', 'challenge', 'allow' ) );

		if ( array() !== $unknown ) {
			Logger::log_warning(
				'Trafficmind returned a WAF rule action outside the plugin contract',
				array(
					'class'  => static::class,
					'action' => implode( ', ', $unknown ),
				)
			);
		}
	}

	/**
	 * Local UI action → panel action (write direction), e.g. `block` →
	 * `nginx_ban`. Returns null for anything else so each caller applies its
	 * own fallback (a filter query falls back to the raw value; a write body
	 * falls back to `nginx_ban`). Rate Limits has no `allow` threshold action,
	 * but its own REST `enum` never lets that value reach here, so sharing the
	 * full table is harmless.
	 */
	protected function map_action_to_remote( string $action ): ?string {
		return array(
			'block'     => 'nginx_ban',
			'challenge' => 'challenge',
			'allow'     => 'allow',
		)[ $action ] ?? null;
	}
}
