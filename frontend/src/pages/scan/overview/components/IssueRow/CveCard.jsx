import { __, formatDate, sprintf, toUtcDate } from 'lib/i18n';
import { ChevronDownIcon } from 'assets/icons';
import { ScanSeverityBadge } from '../../../common/ScanSeverityBadge';
import { useCveCard } from './hooks/useCveCard';
import { isUrl } from './helpers';
import styles from '../../../scan.module.css';

// The date part of the shared timestamp: "Jan 15, 2026" in the UI language.
const KEV_DATE = {
	month: 'short',
	day: 'numeric',
	year: 'numeric',
	timeZone: 'UTC',
};

/**
 * A single "Affected CVE" card (Figma 115:6354): severity badge, CVE id + meta
 * pills (CVSS / Fixed in / CWE), and a 2-line-clamped description with a
 * Show more / Show less toggle — shown only when the text actually overflows.
 * @param root0
 * @param root0.vuln
 */
export const CveCard = ( { vuln } ) => {
	const { expanded, overflowing, descRef, toggle } = useCveCard(
		vuln.description
	);
	const toggleLabel = {
		more: __( 'Show more' ),
		less: __( 'Show less' ),
	};
	const title = vuln.cve || vuln.name || __( 'Vulnerability' );
	const subtitle = vuln.cve && vuln.name ? vuln.name : null;
	// A calendar date ("2026-01-15"), which `Date` reads as UTC midnight: printed
	// in UTC, so a reader west of it does not see the day before.
	const kevAt = vuln.kev_date ? toUtcDate( vuln.kev_date ) : null;
	const kevLabel =
		kevAt && ! Number.isNaN( kevAt.getTime() )
			? sprintf(
					/* translators: %s: date the CVE entered the CISA KEV catalog, e.g. "Jan 15, 2026" */
					__( 'CISA KEV · %s' ),
					formatDate( vuln.kev_date, KEV_DATE )
			  )
			: __( 'CISA KEV' );

	return (
		<div className={ styles.cveCard }>
			<ScanSeverityBadge severity={ vuln.severity } />

			<div className={ styles.cveBody }>
				<div className={ styles.cveHeadRow }>
					<span className={ styles.cveTitle }>
						{ isUrl( vuln.source_link ) ? (
							<a
								href={ vuln.source_link }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ title }
							</a>
						) : (
							title
						) }
					</span>
					{ subtitle && (
						<span className={ styles.cveSubtitle }>
							{ subtitle }
						</span>
					) }
					<div className={ styles.cveMetaList }>
						{ vuln.cvss_score !== null &&
							vuln.cvss_score !== undefined && (
								<span className={ styles.cveMeta }>
									CVSS { vuln.cvss_score }
								</span>
							) }
						{ vuln.fixed_in && ! vuln.unfixed && (
							<span className={ styles.cveMeta }>
								{ __( 'Fixed in' ) } { vuln.fixed_in }
							</span>
						) }
						{ vuln.unfixed && (
							<span className={ styles.cveMeta }>
								{ __( 'Unfixed' ) }
							</span>
						) }
						{ vuln.kev && (
							<span
								className={ `${ styles.cveMeta } ${ styles.cveMetaKev }` }
							>
								{ kevLabel }
							</span>
						) }
						{ Array.isArray( vuln.cwe ) && vuln.cwe.length > 0 && (
							<span className={ styles.cveMeta }>
								{ vuln.cwe.join( ', ' ) }
							</span>
						) }
					</div>
				</div>

				{ vuln.description && (
					<div className={ styles.cveDescBlock }>
						<p
							ref={ descRef }
							className={ `${ styles.cveDesc } ${
								expanded ? styles.cveDescOpen : ''
							}` }
						>
							{ vuln.description }
						</p>
						{ ( overflowing || expanded ) && (
							<button
								type="button"
								className={ styles.cveShowMore }
								onClick={ toggle }
							>
								<span>
									{
										toggleLabel[
											expanded ? 'less' : 'more'
										]
									}
								</span>
								<ChevronDownIcon
									size={ 20 }
									strokeWidth={ 1.56 }
									className={
										expanded ? styles.cveChevronOpen : ''
									}
								/>
							</button>
						) }
					</div>
				) }
			</div>
		</div>
	);
};
