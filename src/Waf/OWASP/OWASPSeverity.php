<?php
namespace Durabl\Plugin\Waf\OWASP;

defined( 'ABSPATH' ) || exit;

class OWASPSeverity {
	const CRITICAL = 'CRITICAL';
	const WARNING  = 'WARNING';
	const NOTICE   = 'NOTICE';

	const SCORES = array(
		self::CRITICAL => 5,
		self::WARNING  => 3,
		self::NOTICE   => 2,
	);

	public static function score( string $severity ): int {
		return self::SCORES[ $severity ] ?? 0;
	}
}
