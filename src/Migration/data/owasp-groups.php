<?php
// Rule group metadata derived from the OWASP CRS 4.0 (Apache-2.0); see src/Waf/OWASP/LICENSE.
// IMPORTANT: This file is seeded once by Migration0001CreateOwaspTables.
// To update existing installs, create a new migration using INSERT ... ON DUPLICATE KEY UPDATE.
defined( 'ABSPATH' ) || exit;

return array(
	array(
		'id'          => 911,
		'description' => 'Method Enforcement',
	),
	array(
		'id'          => 913,
		'description' => 'Scanner Detection',
	),
	array(
		'id'          => 920,
		'description' => 'Protocol Enforcement',
	),
	array(
		'id'          => 921,
		'description' => 'Protocol Attack',
	),
	array(
		'id'          => 922,
		'description' => 'Multipart Attack',
	),
	array(
		'id'          => 930,
		'description' => 'LFI Attack',
	),
	array(
		'id'          => 931,
		'description' => 'Remote File Inclusion',
	),
	array(
		'id'          => 932,
		'description' => 'Remote Command Execution',
	),
	array(
		'id'          => 933,
		'description' => 'PHP Injection',
	),
	array(
		'id'          => 934,
		'description' => 'Generic Attack',
	),
	array(
		'id'          => 941,
		'description' => 'XSS Filter',
	),
	array(
		'id'          => 942,
		'description' => 'SQL Injection',
	),
	array(
		'id'          => 943,
		'description' => 'Session Fixation',
	),
	array(
		'id'          => 944,
		'description' => 'Java Rules',
	),
);
