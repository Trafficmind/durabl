import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { canManageNetwork } from 'lib/networkScope';

import trafficmindCloud from 'assets/brand/TrafficmindCloud.svg';
import { BarChartPlaceholder } from 'components/ChartPlaceholder';
import { Flag } from 'components/Flag';
import { OthersIcon } from 'components/OthersIcon';
import { PageCard } from 'components/PageCard';
import { ProgressBar } from 'components/ProgressBar';
import { TruncatedLabel } from '../TruncatedLabel';

import styles from './styles.module.css';

// Each string in its own `__()` call, never `cond ? __( a ) : __( b )`: Terser
// folds that into `__( cond ? a : b )`, which no extractor can read, and the
// string silently drops out of the catalogue.
const LOADING_TITLE = __( 'Loading…' );
const DEFAULT_TITLE = __( 'Top Countries' );
const DEFAULT_SUBTITLE = __( 'Compare sessions and response times by country' );
const DEFAULT_TOTAL_LABEL = __( 'Total sessions' );
const EMPTY_TITLE = __( 'No country data yet' );
const EMPTY_DESCRIPTION = __(
	'Data will appear when your site receives traffic'
);
const LATENCY_SUBTITLE = __( 'Compare sessions and response times by country' );
const COUNTRY_LABEL = __( 'Country' );
const PING_LABEL = __( 'Latency' );
const CDN_LABEL = __( 'With CDN' );
const CDN_TITLE = __( 'Improve site delivery worldwide' );
/* translators: %d: the largest cut to a country's round trip, in percent. */
const CDN_CUT_TITLE = __( 'Up to %d%% lower latency worldwide' );
const CDN_SUBTITLE = __(
	'Serve content from the nearest Trafficmind edge location'
);

const CDN_ACTION = __( 'Enable CDN' );

// "Other" folds every remaining country, and the round trip is measured per
// country, so its ping columns hold a dash.
const OTHER_LATENCY = { ping: '—', slow: false, cdn: '—' };

const FULL_LIST_ROWS = 6;

// The action leads to a network-admin page, so it is offered only to someone
// who can open it. The title names the largest cut the edge makes once one was
// measured (the design's "up to 94%"), and stays general until then.
const CdnBanner = ( { href, reduction } ) => (
	<div className={ styles.cdnBanner }>
		<div className={ styles.cdnBannerLead }>
			<span className={ styles.cdnBannerIcon }>
				<img
					src={ trafficmindCloud }
					alt=""
					width={ 36 }
					height={ 20 }
				/>
			</span>
			<div className={ styles.cdnBannerText }>
				<strong>
					{ reduction > 0
						? sprintf( CDN_CUT_TITLE, reduction )
						: CDN_TITLE }
				</strong>
				<span>{ CDN_SUBTITLE }</span>
			</div>
		</div>
		{ canManageNetwork() && (
			<a className={ styles.cdnAction } href={ href }>
				{ CDN_ACTION }
			</a>
		) }
	</div>
);

const LatencyBar = ( { value, max } ) => (
	<span className={ styles.latencyTrack }>
		<span
			className={ styles.latencyFill }
			style={ {
				width: `${ Math.min(
					100,
					( value / Math.max( max, 1 ) ) * 100
				) }%`,
			} }
		/>
	</span>
);

const LatencyRow = ( {
	icon,
	name,
	value,
	valueText,
	max,
	latency,
	showPing,
	showCdn,
} ) => (
	<li className={ styles.latencyRow }>
		<span
			className={ classNames( styles.latencyCell, styles.latencyName ) }
		>
			{ icon }
			<TruncatedLabel bare className={ styles.nameText } text={ name } />
		</span>
		<span
			className={ classNames(
				styles.latencyCell,
				styles.latencyBarCell
			) }
		>
			<LatencyBar value={ value } max={ max } />
		</span>
		<span
			className={ classNames( styles.latencyCell, styles.latencyValue ) }
		>
			{ valueText }
		</span>
		{ showPing && (
			<span
				className={ classNames(
					styles.latencyCell,
					styles.latencyValue,
					latency.slow && styles.slow
				) }
			>
				{ latency.ping }
			</span>
		) }
		{ showCdn && (
			<span
				className={ classNames(
					styles.latencyCell,
					styles.latencyCdn
				) }
			>
				{ latency.cdn }
			</span>
		) }
	</li>
);

const LatencyTable = ( {
	rows,
	other,
	max,
	latency,
	valueLabel,
	cdnHighlight,
} ) => {
	const { showPing, showCdn } = latency;
	return (
		<ul
			className={ classNames(
				styles.latencyTable,
				! showPing && styles.noPing,
				! showCdn && styles.noCdn,
				! cdnHighlight && styles.plainCdn
			) }
		>
			<li
				className={ classNames(
					styles.latencyRow,
					styles.latencyHead
				) }
			>
				<span className={ styles.latencyCell }>{ COUNTRY_LABEL }</span>
				<span
					className={ classNames(
						styles.latencyCell,
						styles.latencyBarCell
					) }
				/>
				<span
					className={ classNames(
						styles.latencyCell,
						styles.latencyValue
					) }
				>
					{ valueLabel }
				</span>
				{ showPing && (
					<span
						className={ classNames(
							styles.latencyCell,
							styles.latencyValue
						) }
					>
						{ PING_LABEL }
					</span>
				) }
				{ showCdn && (
					<span
						className={ classNames(
							styles.latencyCell,
							styles.latencyCdn
						) }
					>
						{ CDN_LABEL }
					</span>
				) }
			</li>
			{ rows.map( ( row ) => (
				<LatencyRow
					key={ row.code }
					icon={ <Flag code={ row.code } size={ 22 } /> }
					name={ row.name }
					value={ row.value }
					valueText={ row.valueText }
					max={ max }
					latency={ latency.byCountry[ row.code ] ?? OTHER_LATENCY }
					showPing={ showPing }
					showCdn={ showCdn }
				/>
			) ) }
			{ other && (
				<LatencyRow
					icon={ <OthersIcon /> }
					name={ __( 'Other' ) }
					value={ other.value }
					valueText={ other.valueText }
					max={ max }
					latency={ OTHER_LATENCY }
					showPing={ showPing }
					showCdn={ showCdn }
				/>
			) }
		</ul>
	);
};

const Row = ( { icon, name, valueText, value, max } ) => (
	<li className={ styles.row }>
		<span className={ styles.name }>
			{ icon }
			<TruncatedLabel bare className={ styles.nameText } text={ name } />
		</span>
		<ProgressBar value={ value } max={ max } className={ styles.bar } />
		<span className={ styles.value }>{ valueText }</span>
	</li>
);

/**
 * "Top Countries": the five busiest countries plus everything else as
 * "Other", each on a bar scaled to the busiest, over the total of all
 * countries (Dashboard, and the right half of every CountryTrafficSection).
 * Shape the rows with `buildTopCountries()`.
 *
 * @param {Object}  props
 * @param {string}  [props.title]
 * @param {string}  [props.subtitle]
 * @param {string}  [props.totalLabel]       footer label; the footer is left out
 *                                           when `totalText` is null (a ranking of
 *                                           averages has no meaningful sum)
 * @param {string}  [props.className]        card classname (e.g. a fixed height)
 * @param {Array}   props.rows               `{ code, name, value, valueText }[]`, busiest first
 * @param {Object}  [props.other]            `{ value, valueText }` for the remaining countries
 * @param {string}  props.totalText          sum over every country
 * @param {number}  props.max                bar denominator (the busiest country)
 * @param {boolean} [props.unavailable]
 * @param {boolean} [props.isLoading]        first read in flight: the empty box
 *                                           says "Loading…", not "No country data"
 * @param {string}  [props.emptyTitle]       replaces the empty copy, e.g. while the
 *                                           Country detection consent is off
 * @param {string}  [props.emptyDescription]
 * @param {Object}  [props.latency]          `buildCountryLatency()` output: draws
 *                                           the rows as a headed table (the
 *                                           Dashboard design), its `showPing` and
 *                                           `showCdn` adding the Ping and With
 *                                           CDN columns, and drops the total
 *                                           footer; "Other" keeps its row
 * @param {string}  [props.valueLabel]       value column header beside the ping,
 *                                           naming the metric the rows count
 * @param {string}  [props.cdnHref]          CDN page link; set, it adds the CDN
 *                                           offer under the rows
 * @param {boolean} [props.cdnHighlight]     draws the With CDN column as the
 *                                           offer's highlighted block; off, it
 *                                           reads as a plain value column
 */
export const TopCountries = ( {
	title = DEFAULT_TITLE,
	subtitle = DEFAULT_SUBTITLE,
	totalLabel = DEFAULT_TOTAL_LABEL,
	className,
	rows = [],
	other,
	totalText,
	max,
	unavailable,
	isLoading = false,
	emptyTitle = EMPTY_TITLE,
	emptyDescription = EMPTY_DESCRIPTION,
	latency = null,
	valueLabel,
	cdnHref = null,
	cdnHighlight = true,
} ) => (
	<PageCard
		className={ className }
		title={ title }
		subtitle={ latency ? LATENCY_SUBTITLE : subtitle }
		contentClassName={ classNames(
			styles.content,
			latency && styles.latencyContent
		) }
	>
		{ rows.length === 0 ? (
			// Same box while loading and when empty — only the text differs.
			<BarChartPlaceholder
				unavailable={ ! isLoading && unavailable }
				title={ isLoading ? LOADING_TITLE : emptyTitle }
				description={ isLoading ? undefined : emptyDescription }
				height="100%"
			/>
		) : (
			<>
				{ latency ? (
					<LatencyTable
						rows={ rows }
						other={ other }
						max={ max }
						latency={ latency }
						valueLabel={ valueLabel }
						cdnHighlight={ cdnHighlight }
					/>
				) : (
					<ul
						className={ classNames(
							styles.list,
							rows.length + ( other ? 1 : 0 ) < FULL_LIST_ROWS &&
								styles.listTop
						) }
					>
						{ rows.map( ( row ) => (
							<Row
								key={ row.code }
								icon={ <Flag code={ row.code } size={ 22 } /> }
								name={ row.name }
								value={ row.value }
								valueText={ row.valueText }
								max={ max }
							/>
						) ) }
						{ other && (
							<Row
								icon={ <OthersIcon /> }
								name={ __( 'Other' ) }
								value={ other.value }
								valueText={ other.valueText }
								max={ max }
							/>
						) }
					</ul>
				) }
				{ cdnHref && (
					<CdnBanner
						href={ cdnHref }
						reduction={ latency?.reduction ?? 0 }
					/>
				) }
				{ totalText != null && ! latency && (
					<div className={ styles.total }>
						<span>{ totalLabel }</span>
						<span>{ totalText }</span>
					</div>
				) }
			</>
		) }
	</PageCard>
);
