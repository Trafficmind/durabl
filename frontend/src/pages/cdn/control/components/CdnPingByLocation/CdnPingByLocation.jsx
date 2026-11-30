import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';

import {
	ClockIcon,
	GaugeIcon,
	GlobeIcon,
	RefreshCwLucideIcon,
	XIcon,
} from 'assets/icons';
import { Button } from 'components/Button';
import { Flag } from 'components/Flag';
import { NoData } from 'components/NoData';
import { Note } from 'components/Note';
import { PageCard } from 'components/PageCard';
import { SearchInput } from 'components/SearchInput';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { PingStates, PingTones } from './hooks/buildPingRows';
import { useCdnPingByLocation } from './hooks/useCdnPingByLocation';

import cdnStyles from '../../../cdn.module.css';
import styles from './styles.module.css';

const ROWS_HEIGHT = 254;
const PENDING_TEXT = '…';
const MISSING_TEXT = '—';
const EMPTY_TITLE = __( 'No visitor locations yet' );
const NO_MATCH_TITLE = __( 'No matching locations' );
const SLOWEST_LABEL = __( 'Slowest' );

const LOSS_TONE = {
	[ PingTones.FAIR ]: styles.lossFair,
	[ PingTones.SLOW ]: styles.lossSlow,
};

const AVERAGE_TONE = {
	[ PingTones.GOOD ]: styles.good,
	[ PingTones.FAIR ]: styles.fair,
	[ PingTones.SLOW ]: styles.slow,
};

const msText = ( ms ) =>
	/* translators: %d: round trip time in milliseconds. */
	sprintf( __( '%d ms' ), ms );

const placeholder = ( value ) =>
	value.state === PingStates.PENDING ? PENDING_TEXT : MISSING_TEXT;

const SummaryTile = ( { Icon, strokeWidth, tone, value, label } ) => (
	<div className={ styles.tile }>
		<span className={ classNames( styles.tileRing, tone ) }>
			<span className={ styles.tileDot }>
				<Icon
					size={ 18 }
					strokeWidth={ strokeWidth }
					aria-hidden="true"
				/>
			</span>
		</span>
		<span className={ styles.tileText }>
			<span className={ styles.tileValue }>{ value }</span>
			<TruncatedLabel
				bare
				className={ styles.tileLabel }
				text={ label }
			/>
		</span>
	</div>
);

const Row = ( { row } ) => (
	<li className={ styles.row }>
		<span className={ styles.location }>
			<Flag code={ row.code } size={ 22 } />
			<TruncatedLabel
				bare
				className={ styles.locationName }
				text={ row.name }
			/>
		</span>
		<span className={ styles.cell }>{ row.visitorsText }</span>
		<span className={ styles.cell }>
			{ row.loss ? (
				<span
					className={ classNames(
						LOSS_TONE[ row.loss.tone ] && styles.pill,
						LOSS_TONE[ row.loss.tone ]
					) }
				>
					{ sprintf(
						/* translators: %d: share of ping packets that got no reply. */
						__( '%d%%' ),
						row.loss.pct
					) }
				</span>
			) : (
				placeholder( { state: row.packetsState } )
			) }
		</span>
		<span className={ styles.cell }>
			{ row.replies ? (
				<span className={ styles.replies }>
					{ row.replies.map( ( reply, index ) =>
						reply === null ? (
							<XIcon
								key={ index }
								size={ 16 }
								strokeWidth={ 1.95 }
								className={ styles.replyLost }
								aria-label={ __( 'Lost' ) }
							/>
						) : (
							<span key={ index }>{ reply }</span>
						)
					) }
				</span>
			) : (
				placeholder( { state: row.packetsState } )
			) }
		</span>
		<span className={ styles.cell }>
			{ row.average.state === PingStates.MEASURED ? (
				<span
					className={ classNames(
						styles.average,
						AVERAGE_TONE[ row.average.tone ]
					) }
				>
					<span className={ styles.averageDot } aria-hidden="true" />
					{ msText( row.average.ms ) }
				</span>
			) : (
				placeholder( row.average )
			) }
		</span>
		<span className={ styles.cell }>
			{ row.withCdn.state === PingStates.MEASURED ? (
				<span className={ classNames( styles.pill, styles.cdn ) }>
					{ msText( row.withCdn.ms ) }
				</span>
			) : (
				placeholder( row.withCdn )
			) }
		</span>
	</li>
);

export const CdnPingByLocation = () => {
	const {
		host,
		checkedLabel,
		search,
		setSearch,
		rows,
		hasRows,
		summary,
		latencyNote,
		handleRunAgain,
		runAgainLoading,
		runAgainDisabled,
		isLoading,
		unavailable,
		countryConsent,
	} = useCdnPingByLocation();

	return (
		<PageCard
			className={ styles.card }
			contentClassName={ styles.content }
			title={ __( 'Latency by visitor location' ) }
			subtitle={
				<>
					<span>{ host }</span>
					{ checkedLabel && (
						<>
							<span aria-hidden="true">·</span>
							<span>{ checkedLabel }</span>
						</>
					) }
				</>
			}
			headClassName={ styles.cardHead }
			titleContainerClassName={ styles.titleContainer }
			subtitleClassName={ styles.subtitle }
			unavailable={ unavailable }
			hasData={ hasRows }
			actions={
				<div className={ styles.actions }>
					<SearchInput
						iconPosition="leading"
						className={ classNames(
							styles.search,
							cdnStyles.searchInput
						) }
						value={ search }
						onChange={ setSearch }
						debounce={ 0 }
					/>
					<Button
						// Figma 10815:82099: the set's s, accent main, with
						// lucide's refresh-cw at 16px on a 1.3px line (1.95 of
						// its 24 units).
						icon={
							<RefreshCwLucideIcon
								size={ 16 }
								strokeWidth={ 1.95 }
							/>
						}
						onClick={ handleRunAgain }
						disabled={ runAgainDisabled }
						loading={ runAgainLoading }
					>
						{ __( 'Run again' ) }
					</Button>
				</div>
			}
		>
			{ latencyNote && <Note>{ latencyNote }</Note> }
			<div className={ styles.summary }>
				<SummaryTile
					Icon={ GlobeIcon }
					strokeWidth={ 1.62 }
					tone={ styles.ringCaution }
					value={
						summary.measured === 0
							? MISSING_TEXT
							: sprintf(
									/* translators: 1: slow locations, 2: locations measured. */
									__( '%1$d of %2$d' ),
									summary.slow,
									summary.measured
							  )
					}
					label={ __( 'Highest-latency locations' ) }
				/>
				<SummaryTile
					Icon={ ClockIcon }
					strokeWidth={ 2.16 }
					tone={ styles.ringCaution }
					value={
						summary.averageMs === null
							? MISSING_TEXT
							: msText( summary.averageMs )
					}
					label={ __( 'Average ping' ) }
				/>
				<SummaryTile
					Icon={ GaugeIcon }
					strokeWidth={ 2.16 }
					tone={ styles.ringCritical }
					value={
						summary.slowestMs === null
							? MISSING_TEXT
							: msText( summary.slowestMs )
					}
					label={
						summary.slowestName
							? sprintf(
									/* translators: %s: country with the slowest round trip. */
									__( 'Slowest · %s' ),
									summary.slowestName
							  )
							: SLOWEST_LABEL
					}
				/>
			</div>

			<div className={ styles.table }>
				<div className={ classNames( styles.row, styles.head ) }>
					<span>{ __( 'Location' ) }</span>
					<span>{ __( 'Visitors' ) }</span>
					<span>{ __( 'Lost' ) }</span>
					<span>{ __( 'Reply times, ms' ) }</span>
					<span>{ __( 'Average' ) }</span>
					<span>{ __( 'With CDN' ) }</span>
				</div>
				{ rows.length > 0 && (
					// Out of the Tab order: the browser makes a scroller with no
					// control in it a Tab stop, and this list holds only text.
					<ul className={ styles.rows } tabIndex={ -1 }>
						{ rows.map( ( row ) => (
							<Row key={ row.code } row={ row } />
						) ) }
					</ul>
				) }
				{ rows.length === 0 && hasRows && (
					<NoData height={ ROWS_HEIGHT } label={ NO_MATCH_TITLE } />
				) }
				{ ! hasRows && (
					<NoData
						height={ ROWS_HEIGHT }
						isLoading={ isLoading }
						unavailable={ unavailable }
						label={ countryConsent?.title ?? EMPTY_TITLE }
					/>
				) }
			</div>
		</PageCard>
	);
};
