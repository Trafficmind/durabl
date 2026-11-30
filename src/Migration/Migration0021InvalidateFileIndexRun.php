<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Repository\ScanFileEntriesRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Withdraws the "file index complete" marker a walk set before the index carried SHA-256.
 *
 * A scan in progress survives a plugin update. When its file-index walk finished before
 * Migration0019, every row it wrote holds an MD5 and `sha256 = ''`, while
 * {@see ScanFileEntriesRepository::OPTION_COMPLETE_RUN} still names that run. The hash
 * checks that run afterwards would compare those empty digests with SHA-256 manifests
 * and store every plugin and theme file as `modified`, in a run whose malware engines
 * read no content at all (both select `sha256 != ''`). Without the marker the run takes
 * the hash checks' existing "index incomplete" exit: no file verdict, no file finding,
 * no status written. The next run's walk hashes every file again, writes its own marker,
 * and resets each row whose SHA-256 changed from `''` for re-verification and rescanning.
 *
 * The marker names a single run, so clearing it while no scan is active changes nothing.
 * The option is network-scoped, hence {@see NetworkOptions}.
 */
class Migration0021InvalidateFileIndexRun implements MigrationInterface {

	public static function up(): void {
		NetworkOptions::delete( ScanFileEntriesRepository::OPTION_COMPLETE_RUN );

		// delete_site_option() answers false both for an absent option and for a failed
		// delete; only a read-back tells them apart.
		if ( false !== NetworkOptions::get( ScanFileEntriesRepository::OPTION_COMPLETE_RUN, false ) ) {
			throw new \RuntimeException( 'Durabl: failed to withdraw the file index completion marker.' );
		}
	}

	/**
	 * Nothing to restore: the marker cannot be reinstated for a run it no longer
	 * describes, and the next completed walk writes its own.
	 */
	public static function down(): void {}
}
