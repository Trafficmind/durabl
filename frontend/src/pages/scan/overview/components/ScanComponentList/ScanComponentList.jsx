import { __ } from 'lib/i18n';
import { ChevronRightIcon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { DataUnavailable } from 'components/DataUnavailable';
import { TablePagination, PER_PAGE_OPTIONS } from 'components/TablePagination';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { ScanIssueRow } from '../IssueRow';
import { CveCard } from '../IssueRow/CveCard';
import { IgnoreButton } from '../IgnoreButton';
import { useScanComponentList } from './hooks/useScanComponentList';
import styles from '../../../scan.module.css';

// The shared Badge's severity scale (the design's AFTER board).
const SEVERITY_TONE = {
	critical: BadgeTones.SEVERITY_CRITICAL,
	high: BadgeTones.SEVERITY_HIGH,
	medium: BadgeTones.SEVERITY_MEDIUM,
	low: BadgeTones.SEVERITY_LOW,
};

/**
 * The plugin or theme area of Scan Results (Figma 10951:93372, Pages Edits 4
 * p. 8): every installed component as "Name version", its severity counts and
 * "slug · status"; expanded, its CVE cards first, then its other findings as
 * nested finding rows, its update on the update finding's row; paged by the
 * shared footer ("10 items", "1–10 of N").
 *
 * @param {Object}   root0
 * @param {?Object}  root0.currentRun
 * @param {string}   root0.area       SCAN_AREA.PLUGINS or SCAN_AREA.THEMES.
 * @param {boolean}  root0.scanActive
 * @param {Function} root0.onAction   A finding row's action (view, repair…).
 * @param {Function} root0.onIgnore   Ignores one finding.
 */
export const ScanComponentList = ( {
	currentRun,
	area,
	scanActive,
	onAction,
	onIgnore,
} ) => {
	const {
		loading,
		unavailable,
		rows,
		pagination,
		columnLabel,
		updateDisabled,
		updateHint,
		toggle,
		handleUpdate,
	} = useScanComponentList( { currentRun, area, scanActive } );

	return (
		<>
			<div className={ styles.compList }>
				<div className={ styles.compHeadRow }>
					<span />
					<span>{ columnLabel }</span>
					<span>{ __( 'Actions' ) }</span>
				</div>

				{ unavailable && (
					<div className={ styles.srEmpty }>
						<DataUnavailable />
					</div>
				) }
				{ loading && (
					<div className={ styles.srEmpty }>{ __( 'Loading…' ) }</div>
				) }

				{ rows.map( ( row ) => (
					<div key={ row.key }>
						<div className={ styles.compRow }>
							<button
								type="button"
								className={ styles.compToggle }
								onClick={ () =>
									row.expandable && toggle( row.key )
								}
								aria-expanded={
									row.expandable ? row.expanded : undefined
								}
								disabled={ ! row.expandable }
							>
								<span
									className={ `${ styles.srChevron } ${
										row.expanded ? styles.srChevronOpen : ''
									}` }
								>
									{ row.expandable && (
										<ChevronRightIcon
											size={ 20 }
											strokeWidth={ 1.56 }
										/>
									) }
								</span>
								<span className={ styles.compName }>
									<span className={ styles.compTitleLine }>
										<TruncatedLabel
											bare
											className={ styles.compTitle }
											text={ row.title }
										/>
										{ row.severityCounts.length > 0 && (
											<span
												className={ styles.compCounts }
											>
												{ row.severityCounts.map(
													( badge ) => (
														<Badge
															key={
																badge.severity
															}
															tone={
																SEVERITY_TONE[
																	badge
																		.severity
																]
															}
															className={
																styles.compCount
															}
														>
															{ badge.label }
														</Badge>
													)
												) }
											</span>
										) }
									</span>
									<TruncatedLabel
										bare
										className={ styles.compVersion }
										text={
											<>
												{ row.meta }
												{ ! row.installed && (
													<span
														className={
															styles.compNote
														}
													>
														{ __(
															'No longer installed'
														) }
													</span>
												) }
											</>
										}
									/>
								</span>
							</button>
							{ row.groupMenu && (
								<div className={ styles.srActionsCol }>
									<IgnoreButton
										issue={ null }
										extraItems={ row.groupMenu }
									/>
								</div>
							) }
						</div>

						{ row.expanded && (
							<div className={ styles.compExpanded }>
								{ row.cves.length > 0 && (
									<div className={ styles.cveSection }>
										<span
											className={ styles.cveSectionTitle }
										>
											{ row.cveTitle }
										</span>
										<div className={ styles.cveList }>
											{ row.cves.map( ( vuln, i ) => (
												<CveCard
													key={
														vuln.uuid ||
														vuln.cve ||
														i
													}
													vuln={ vuln }
												/>
											) ) }
										</div>
									</div>
								) }
								{ row.issues.map( ( issue ) => (
									<ScanIssueRow
										key={ issue.id }
										issue={ issue }
										nested
										onIgnore={ onIgnore }
										onAction={ onAction }
										menuItems={
											issue.id === row.updateIssueId
												? row.updateMenu
												: undefined
										}
										trailing={
											issue.id === row.updateIssueId &&
											row.updateVersion ? (
												<span
													className={
														styles.updateHint
													}
													title={
														updateHint ?? undefined
													}
												>
													<Button
														onClick={ () =>
															handleUpdate(
																row.key
															)
														}
														disabled={
															updateDisabled
														}
														loading={ row.updating }
													>
														{ row.updateLabel }
													</Button>
												</span>
											) : null
										}
									/>
								) ) }
							</div>
						) }
					</div>
				) ) }
			</div>
			{ pagination && (
				<TablePagination
					className={ styles.srPager }
					perPageOptions={ PER_PAGE_OPTIONS }
					{ ...pagination }
				/>
			) }
		</>
	);
};
