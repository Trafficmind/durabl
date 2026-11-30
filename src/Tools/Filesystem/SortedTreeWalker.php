<?php

namespace Durabl\Plugin\Tools\Filesystem;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Deterministic, resumable depth-first file walk.
 *
 * Entries are byte-sorted and paths compared segment by segment
 * (compare_paths()), so the yield order is total and stable: a caller can store
 * the last yielded path as a cursor and resume after it in a later request.
 *
 * Resume prunes instead of re-walking. A directory whose whole subtree sorts
 * before the cursor is never entered, and inside the directories on the
 * cursor's own branch, entries whose name sorts before the cursor's segment are
 * dropped by name, before any stat. The cost of a resumed step is therefore the
 * part of the tree still ahead of the cursor, not the whole tree again (which
 * is what the CDN inventory's skip-after-walk resume pays).
 *
 * `incomplete` is raised — never cleared — when a root is missing or a directory
 * cannot be listed, read or searched. A caller must not treat an incomplete walk as
 * proof that an unseen path is gone. A symlink that loops back into its own branch is
 * skipped without raising it: the directory it points to is being walked by its real
 * path, so no file is left unseen, and the same alias paths are skipped on every walk.
 *
 * A walk can also be paused: `should_stop` is asked after every *handled* entry —
 * a file yielded or filtered out, a directory walked to its end — and the entry it
 * stops on comes back in `stopped_at`. Everything ordering before that path is
 * handled, so it is a cursor like any other and the next walk resumes strictly
 * after it. The check sits below the filters on purpose: a filtered-out file never
 * reaches the caller, so a caller-side deadline cannot end a pass through a subtree
 * that yields nothing (a media library under an image-less policy). A pause is not
 * an incomplete walk and never raises `incomplete`.
 *
 * Nothing here reads file contents. Symlinked directories are followed only
 * when the `follow_dir` policy accepts their real path.
 */
class SortedTreeWalker {

	/**
	 * Yields absolute file paths (forward slashes) strictly after $resume_after.
	 *
	 * @param string[]                     $roots        Absolute directories to walk.
	 * @param string|null                  $resume_after Last path yielded by a previous walk, or null.
	 * @param callable(string):bool        $dir_filter   Whether to descend into a directory (absolute path).
	 * @param callable(string):bool        $file_filter  Whether to yield a file (absolute path).
	 * @param bool                         $incomplete   Set true when any part of the tree could not be read.
	 * @param callable(string,string):bool $follow_dir   Symlink policy: (absolute path, real path) → follow.
	 * @param callable():bool              $should_stop  Asked after every handled entry; true pauses the walk.
	 * @param string|null                  $stopped_at   The entry the walk paused on, or null when the tree was exhausted.
	 * @return \Generator<int,string>
	 */
	public function walk( array $roots, ?string $resume_after, callable $dir_filter, callable $file_filter, bool &$incomplete, ?callable $follow_dir = null, ?callable $should_stop = null, ?string &$stopped_at = null ): \Generator {
		$resume_after = ( null === $resume_after || '' === $resume_after ) ? null : self::normalize( $resume_after );
		$roots        = array_map( array( self::class, 'normalize' ), $roots );
		usort( $roots, array( self::class, 'compare_paths' ) );

		foreach ( $roots as $root ) {
			$resume = $this->resume_within( $root, $resume_after );
			if ( false === $resume ) {
				continue;
			}
			if ( ! is_dir( $root ) || ! is_readable( $root ) ) {
				$incomplete = true;
				continue;
			}
			yield from $this->walk_dir( $root, $resume, $dir_filter, $file_filter, $follow_dir, $incomplete, array(), $should_stop, $stopped_at );
			if ( null !== $stopped_at ) {
				return;
			}
		}
	}

	/**
	 * Segment-wise path order: the order in which walk() yields.
	 */
	public static function compare_paths( string $a, string $b ): int {
		$a_segments = explode( '/', $a );
		$b_segments = explode( '/', $b );
		$count      = min( count( $a_segments ), count( $b_segments ) );

		for ( $index = 0; $index < $count; $index++ ) {
			$comparison = strcmp( $a_segments[ $index ], $b_segments[ $index ] );
			if ( 0 !== $comparison ) {
				return $comparison;
			}
		}

		return count( $a_segments ) <=> count( $b_segments );
	}

	/** Forward slashes, no trailing slash (except the filesystem root). */
	public static function normalize( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		$trim = rtrim( $path, '/' );
		return '' === $trim ? '/' : $trim;
	}

	/**
	 * Walks one directory, pruning what sorts at or before $resume.
	 *
	 * @param callable(string):bool               $dir_filter  As in {@see self::walk()}.
	 * @param callable(string):bool               $file_filter As in {@see self::walk()}.
	 * @param (callable(string,string):bool)|null $follow_dir  As in {@see self::walk()}.
	 * @param array<string,true>                  $ancestors   Real paths of the directories on this branch.
	 * @param (callable():bool)|null              $should_stop As in {@see self::walk()}.
	 * @return \Generator<int,string>
	 */
	private function walk_dir( string $dir, ?string $resume, callable $dir_filter, callable $file_filter, ?callable $follow_dir, bool &$incomplete, array $ancestors, ?callable $should_stop = null, ?string &$stopped_at = null ): \Generator {
		$real = realpath( $dir );
		if ( false === $real ) {
			$incomplete = true;
			return;
		}
		$real = self::normalize( $real );
		if ( isset( $ancestors[ $real ] ) ) {
			// A symlink points back into its own branch: skip it. Its files are walked by
			// their real path, so the walk stays complete.
			return;
		}
		$ancestors[ $real ] = true;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- The directory may vanish mid-walk; the walk needs direct listing.
		$entries = @scandir( $dir, SCANDIR_SORT_NONE );
		// A directory that lists but cannot be searched (read bit without the
		// execute bit) hides whether its entries are files: `dir/.` does not resolve
		// then. Its children would be skipped unseen, so the walk is incomplete.
		if ( false === $entries || ! file_exists( rtrim( $dir, '/' ) . '/.' ) ) {
			$incomplete = true;
			return;
		}
		sort( $entries, SORT_STRING );

		// The cursor's next segment below this directory, when the cursor lies inside it.
		$segment = null;
		$rest    = null;
		if ( null !== $resume ) {
			$tail    = (string) substr( $resume, strlen( rtrim( $dir, '/' ) ) + 1 );
			$parts   = explode( '/', $tail, 2 );
			$segment = $parts[0];
			$rest    = $parts[1] ?? null;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			$child_resume = null;
			if ( null !== $segment ) {
				$order = strcmp( $entry, $segment );
				if ( $order < 0 ) {
					// Sorts before the cursor, subtree included — already walked.
					continue;
				}
				if ( 0 === $order ) {
					if ( null === $rest ) {
						// The cursor itself: yielded by the previous walk.
						continue;
					}
					$child_resume = $resume;
				}
			}

			$path = rtrim( $dir, '/' ) . '/' . $entry;
			if ( is_dir( $path ) ) {
				if ( ! $dir_filter( $path ) ) {
					continue;
				}
				if ( is_link( $path ) && null !== $follow_dir ) {
					$target = realpath( $path );
					if ( false === $target || ! $follow_dir( $path, self::normalize( $target ) ) ) {
						continue;
					}
				}
				if ( ! is_readable( $path ) ) {
					$incomplete = true;
					continue;
				}
				yield from $this->walk_dir( $path, $child_resume, $dir_filter, $file_filter, $follow_dir, $incomplete, $ancestors, $should_stop, $stopped_at );
				if ( null !== $stopped_at ) {
					return;
				}
			} elseif ( null === $child_resume && is_file( $path ) && $file_filter( $path ) ) {
				yield $path;
			}

			// The entry is done, so everything ordering before it is: it is a valid cursor.
			if ( null !== $should_stop && $should_stop() ) {
				$stopped_at = $path;
				return;
			}
		}
	}

	/**
	 * How a root relates to the cursor: false when the whole root sorts before it
	 * (skip), the cursor when it lies inside the root, null when the root is
	 * entirely ahead of it.
	 *
	 * @return string|false|null
	 */
	private function resume_within( string $root, ?string $resume_after ) {
		if ( null === $resume_after ) {
			return null;
		}
		$prefix = rtrim( $root, '/' ) . '/';
		if ( Str::starts_with( $resume_after, $prefix ) ) {
			return $resume_after;
		}
		return self::compare_paths( $root, $resume_after ) < 0 ? false : null;
	}
}
