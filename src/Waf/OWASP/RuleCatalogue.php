<?php
namespace Durabl\Plugin\Waf\OWASP;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the local engine runs a catalogue rule, read from the generated catalogue
 * (`resources/owasp-crs/meta.php`): a CRS rule the plugin does not run — multipart part
 * headers the engine cannot see, a limit the edge leaves unset, an attack on another platform
 * (`tools/crs-convert/platform-rules.php`) — is `inactive`, with the reason.
 * The WAF Rules screen marks such a rule "Edge only": its switch is still stored and still
 * reaches the edge, but nothing runs it on this server.
 */
final class RuleCatalogue {

	const META_FILE = 'resources/owasp-crs/meta.php';

	/** @var array<int, array{local: string, reason: string}>|null */
	private static $status;

	/**
	 * The local status of a rule; a rule the catalogue does not list is inactive.
	 *
	 * @return array{local: string, reason: string}
	 */
	public static function local( int $id ): array {
		if ( null === self::$status ) {
			self::$status = array();
			foreach ( require dirname( __DIR__, 3 ) . '/' . self::META_FILE as $rule_id => $rule ) {
				self::$status[ (int) $rule_id ] = array(
					'local'  => (string) $rule['local'],
					'reason' => (string) $rule['reason'],
				);
			}
		}

		return self::$status[ $id ] ?? array(
			'local'  => 'inactive',
			'reason' => 'not_in_release',
		);
	}
}
