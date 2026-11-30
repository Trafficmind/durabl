<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\SpamCheck;
use Durabl\Plugin\Scanner\Checks\SpamvertisingCheck;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Which check a finding type is reported by, for re-deriving a check's totals in the live
 * scan status from the stored rows ({@see \Durabl\Plugin\Service\ScanRunRecount}).
 *
 * Only the types one check owns are here. The type several checks share (`config_issue`) is
 * attributed by the check stored with the finding ({@see CheckFinding::CONTEXT_CHECK}), and
 * the file-malware family (`malware` — written by the signature scan and the AI analysis
 * alike) is split by the finding itself, see {@see self::FILE_MALWARE_LOCAL_TYPES}.
 */
final class FindingChecks {

	/** @var array<string, string> Finding type → check id. */
	public const BY_TYPE = array(
		CheckFinding::TYPE_CORE_FILE          => ScanSettings::CHECK_CORE_FILE_HASH,
		CheckFinding::TYPE_PLUGIN_FILE        => ScanSettings::CHECK_PLUGIN_FILE_HASH,
		CheckFinding::TYPE_THEME_FILE         => ScanSettings::CHECK_THEME_FILE_HASH,
		CheckFinding::TYPE_SUSPICIOUS_CONTENT => ScanSettings::CHECK_DATABASE_CONTENT,
		CheckFinding::TYPE_BAD_POST_TITLE     => ScanSettings::CHECK_DATABASE_CONTENT,
		CheckFinding::TYPE_BLOCKLISTED_URL    => ScanSettings::CHECK_DATABASE_CONTENT,
		CheckFinding::TYPE_PUBLIC_FILE        => ScanSettings::CHECK_PUBLIC_CONFIG,
		CheckFinding::TYPE_SUSPECTED_FILE     => ScanSettings::CHECK_SUSPECTED_FILES,
		CheckFinding::TYPE_WEAK_PASSWORD      => ScanSettings::CHECK_WEAK_PASSWORDS,
		CheckFinding::TYPE_SUSPICIOUS_USER    => ScanSettings::CHECK_SUSPICIOUS_ADMINS,
		CheckFinding::TYPE_CORE_UPDATE        => ScanSettings::CHECK_OUTDATED_VERSIONS,
		CheckFinding::TYPE_PLUGIN_UPDATE      => ScanSettings::CHECK_OUTDATED_VERSIONS,
		CheckFinding::TYPE_THEME_UPDATE       => ScanSettings::CHECK_OUTDATED_VERSIONS,
		CheckFinding::TYPE_PHP_OUTDATED       => ScanSettings::CHECK_OUTDATED_VERSIONS,
		CheckFinding::TYPE_INACTIVE_PLUGIN    => ScanSettings::CHECK_OUTDATED_VERSIONS,
		CheckFinding::TYPE_INACTIVE_THEME     => ScanSettings::CHECK_OUTDATED_VERSIONS,
		CheckFinding::TYPE_VULNERABILITY      => ScanSettings::CHECK_KNOWN_VULNERABILITIES,
		CheckFinding::TYPE_DISK_SPACE         => ScanSettings::CHECK_DISK_SPACE,
		CheckFinding::TYPE_WAF_STATUS         => ScanSettings::CHECK_WAF_STATUS,
		CheckFinding::TYPE_DIRECTORY_LISTING  => ScanSettings::CHECK_SITE_HARDENING,
		CheckFinding::TYPE_VERSION_DISCLOSURE => ScanSettings::CHECK_SITE_HARDENING,
		CheckFinding::TYPE_SECURITY_HEADER    => ScanSettings::CHECK_SITE_HARDENING,
		CheckFinding::TYPE_SKIPPED_PATHS      => ScanSettings::CHECK_FILE_INDEX,
		SpamCheck::TYPE_LISTED                => ScanSettings::CHECK_SPAM_CHECK,
		SpamvertisingCheck::TYPE_LISTED       => ScanSettings::CHECK_SPAMVERTISING,
		SpamvertisingCheck::TYPE_INCONCLUSIVE => ScanSettings::CHECK_SPAMVERTISING,
	);

	/**
	 * What the signature scan reports besides `malware` itself, which it shares with the AI
	 * analysis: the rest of its own types.
	 *
	 * @var string[]
	 */
	public const FILE_MALWARE_LOCAL_TYPES = array(
		CheckFinding::TYPE_UNSCANNED_FILE,
		CheckFinding::TYPE_BLOCKLISTED_FILE_URL,
	);

	/**
	 * The AI analysis's own finding type besides `malware`: the preview's summary.
	 *
	 * @var string
	 */
	public const REMOTE_ONLY_TYPE = CheckFinding::TYPE_REMOTE_ANALYSIS_PREVIEW;

	/**
	 * Checks whose findings are only of `config_issue`, which several checks share: counted by
	 * the check stored with the finding ({@see CheckFinding::CONTEXT_CHECK}).
	 *
	 * @var string[]
	 */
	public const CONTEXT_ONLY_CHECKS = array(
		ScanSettings::CHECK_SERVER_STATE,
		ScanSettings::CHECK_SUSPICIOUS_OPTIONS,
	);

	/**
	 * Every check that writes `config_issue`. A row of it stored before the check was recorded
	 * with the finding could be any of theirs, so while a run holds one these checks' totals
	 * cannot be re-derived and are left as they are.
	 *
	 * @var string[]
	 */
	public const SHARED_TYPE_CHECKS = array(
		ScanSettings::CHECK_SERVER_STATE,
		ScanSettings::CHECK_SUSPICIOUS_OPTIONS,
		ScanSettings::CHECK_SITE_HARDENING,
		ScanSettings::CHECK_FILE_CONTENT_MALWARE,
		ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS,
		ScanSettings::CHECK_DATABASE_CONTENT,
		ScanSettings::CHECK_PUBLIC_CONFIG,
		ScanSettings::CHECK_SUSPECTED_FILES,
		ScanSettings::CHECK_KNOWN_VULNERABILITIES,
	);

	/**
	 * Every check whose totals are re-derived, so one that lost its last finding is
	 * brought to zero instead of keeping its old count.
	 *
	 * @return string[]
	 */
	public static function checks(): array {
		return array_values(
			array_unique(
				array_merge(
					array_values( self::BY_TYPE ),
					array( ScanSettings::CHECK_FILE_CONTENT_MALWARE, ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS ),
					self::CONTEXT_ONLY_CHECKS
				)
			)
		);
	}

	/**
	 * The types a check is known for by the type alone; every other type is attributed by
	 * the check stored with the finding.
	 *
	 * @return string[]
	 */
	public static function mapped_types(): array {
		return array_merge(
			array_keys( self::BY_TYPE ),
			array( CheckFinding::TYPE_MALWARE, self::REMOTE_ONLY_TYPE ),
			self::FILE_MALWARE_LOCAL_TYPES
		);
	}
}
