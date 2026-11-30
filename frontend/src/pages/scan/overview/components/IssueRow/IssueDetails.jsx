import { Fragment } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { CveCard } from './CveCard';
import { DetailActionButton } from './DetailActionButton';
import { LockedDetailsValue } from './LockedDetailsValue';
import { useIssueDetails } from './hooks/useIssueDetails';
import { isUrl } from './helpers';
import styles from '../../../scan.module.css';

export const IssueDetails = ( { issue, onAction } ) => {
	const {
		fields,
		actions,
		hasCard,
		vulnerabilities,
		spamCheckIPs,
		blacklistListings,
	} = useIssueDetails( issue );

	return (
		<div className={ styles[ 'issue-details' ] }>
			{ vulnerabilities.length > 0 && (
				<div className={ styles.cveSection }>
					<span className={ styles.cveSectionTitle }>
						{ sprintf(
							/* translators: %d: number of affected CVEs */
							_n(
								'Affected CVE (%d)',
								'Affected CVEs (%d)',
								vulnerabilities.length
							),
							vulnerabilities.length
						) }
					</span>
					<div className={ styles.cveList }>
						{ vulnerabilities.map( ( v, i ) => (
							<CveCard key={ v.uuid || v.cve || i } vuln={ v } />
						) ) }
					</div>
				</div>
			) }
			{ blacklistListings.length > 0 && (
				<div className={ styles[ 'listing-list' ] }>
					{ blacklistListings.map( ( listing, i ) => {
						const itemCls = `${ styles[ 'listing-item' ] } ${
							listing.listed
								? styles[ 'listing-item--listed' ]
								: styles[ 'listing-item--clean' ]
						}`;
						return (
							// eslint-disable-next-line react/no-array-index-key
							<div key={ i } className={ itemCls }>
								<div className={ styles[ 'listing-head' ] }>
									<span
										className={ styles[ 'listing-source' ] }
									>
										{ listing.source }
									</span>
									<span
										className={ `${
											styles[ 'listing-status' ]
										} ${
											listing.listed
												? styles[
														'listing-status--listed'
												  ]
												: styles[
														'listing-status--clean'
												  ]
										}` }
									>
										{ listing.listed
											? __( 'Listed' )
											: __( 'Clean' ) }
									</span>
									{ listing.list && (
										<span
											className={
												styles[ 'listing-list-chip' ]
											}
										>
											{ listing.list }
										</span>
									) }
									{ listing.category && (
										<span
											className={
												styles[ 'listing-category' ]
											}
										>
											{ listing.category }
										</span>
									) }
									{ typeof listing.score === 'number' &&
										listing.score > 0 && (
											<span
												className={
													styles[ 'listing-score' ]
												}
											>
												{ sprintf(
													/* translators: %s: numeric reputation score */
													__( 'Score %s' ),
													listing.score.toFixed( 2 )
												) }
											</span>
										) }
								</div>
								{ listing.listed && listing.description && (
									<p className={ styles[ 'listing-desc' ] }>
										{ listing.description }
									</p>
								) }
								{ ( isUrl( listing.source_link ) ||
									( listing.listed &&
										listing.added_at ) ) && (
									<div className={ styles[ 'listing-meta' ] }>
										{ isUrl( listing.source_link ) && (
											<a
												href={ listing.source_link }
												target="_blank"
												rel="noopener noreferrer"
												className={
													styles[ 'listing-link' ]
												}
												onClick={ ( e ) =>
													e.stopPropagation()
												}
											>
												{ __( 'View on source' ) }
											</a>
										) }
										{ listing.listed &&
											listing.added_at && (
												<span
													className={
														styles[
															'listing-added'
														]
													}
												>
													{ sprintf(
														/* translators: %s: a date and time, e.g. "May 20, 2026, 08:00". */
														__( 'Listed since %s' ),
														formatDateTimeStamp(
															listing.added_at,
															{ seconds: false }
														)
													) }
												</span>
											) }
									</div>
								) }
							</div>
						);
					} ) }
				</div>
			) }
			{ spamCheckIPs.length > 0 && (
				<div className={ styles[ 'ip-list' ] }>
					{ spamCheckIPs.map( ( item, i ) => (
						// eslint-disable-next-line react/no-array-index-key
						<div key={ i } className={ styles[ 'ip-item' ] }>
							<div className={ styles[ 'ip-address' ] }>
								{ item.value }
							</div>
							<div className={ styles[ 'ip-status' ] }>
								{ item.blacklisted ? (
									<span className={ styles.blacklisted }>
										{ __( 'Blacklisted' ) }
									</span>
								) : (
									<span
										className={
											styles[ 'not-blacklisted' ]
										}
									>
										{ __( 'Clean' ) }
									</span>
								) }
							</div>
							{ item.blacklisted && item.details && (
								<div className={ styles[ 'ip-details' ] }>
									{ item.details.map( ( detail, di ) => (
										// eslint-disable-next-line react/no-array-index-key
										<div
											key={ di }
											className={ styles[ 'ip-detail' ] }
										>
											<strong>{ detail.source }</strong>
											{ detail.category &&
												` — ${ detail.category }` }
										</div>
									) ) }
								</div>
							) }
						</div>
					) ) }
				</div>
			) }
			{ hasCard && (
				<div className={ styles.srDetailCard }>
					{ fields.length > 0 && (
						<div className={ styles.srDetailFields }>
							{ fields.map( ( field, i ) => (
								<div
									// eslint-disable-next-line react/no-array-index-key
									key={ i }
									className={ styles[ 'issue-details-row' ] }
								>
									<span
										className={
											styles[ 'issue-details-label' ]
										}
									>
										{ field.label }
									</span>
									<span
										className={
											styles[ 'issue-details-value' ]
										}
									>
										{ field.href ? (
											<a
												href={ field.href }
												target="_blank"
												rel="noreferrer"
												className={
													styles[
														'issue-details-link'
													]
												}
												onClick={ ( e ) =>
													e.stopPropagation()
												}
											>
												{ field.value }
											</a>
										) : field.locked ? (
											<LockedDetailsValue
												text={ field.value }
											/>
										) : (
											field.value
										) }
									</span>
								</div>
							) ) }
						</div>
					) }
					{ actions.length > 0 && (
						<div className={ styles[ 'issue-details-actions' ] }>
							{ actions.map( ( action ) => (
								<Fragment key={ action.id }>
									{ action.separated && (
										<span
											className={ styles.srActionDivider }
										/>
									) }
									<DetailActionButton
										action={ action }
										onClick={ () =>
											onAction( action.id, issue )
										}
									/>
								</Fragment>
							) ) }
						</div>
					) }
				</div>
			) }
		</div>
	);
};
