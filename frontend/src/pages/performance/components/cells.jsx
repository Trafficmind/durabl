import { __, _n, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import classNames from 'classnames';
import { ChevronRightIcon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { getScoreVariant, SOURCE_LABELS, STATUS_LABELS } from '../constants';
import { opensReport } from '../runs';
import { HISTORY_ANCHOR } from '../hooks/useRunHistoryDrawer';
import styles from '../performance.module.css';

const SCORE_VARIANT_CLASS = {
	good: styles.badgeSuccess,
	average: styles.badgeCaution,
	poor: styles.badgeCritical,
};

export const STATUS_VARIANT_CLASS = {
	success: styles.badgeSuccess,
	in_process: styles.badgeCaution,
	waiting: styles.badgeCaution,
	error: styles.badgeCritical,
};

export const TextCell = ( { children } ) => (
	<div className={ classNames( styles.cell, styles.cellMobi ) }>
		{ children }
	</div>
);

// A URL in the link colour, but not a link (Figma 12776:217517): the row opens
// the URL's run history, where each run opens its details.
export const UrlCell = ( { row } ) => (
	<TruncatedLabel
		bare
		as="div"
		className={ classNames( styles.cell, styles.urlText ) }
		text={ row.url }
	/>
);

export const StartedCell = ( { row } ) => (
	<TextCell>{ formatDateTimeStamp( row.created_time ) }</TextCell>
);

// The run history has no URL column, so a run's start is what opens its
// details, drawn as the URL's link is; a run with no report is plain text, at
// the link's size on every screen (no `.cellMobi`), so the rows read alike.
export const RunStartCell = ( { row, onSelect } ) => {
	const started = formatDateTimeStamp( row.created_time );

	return opensReport( row ) ? (
		<button
			type="button"
			onClick={ () => onSelect( row.id ) }
			className={ styles.urlLink }
			aria-label={ sprintf(
				/* translators: %s: when the run started. */
				__( 'Open the report of the run started %s' ),
				started
			) }
		>
			{ started }
		</button>
	) : (
		<div className={ styles.cell }>{ started }</div>
	);
};

// A URL's runs (Figma 12776:217517): the count on a button opening its run
// history. The count arrives with its own read; until then, or without it,
// the button reads "Runs".
export const HistoryCell = ( { url, count, onOpen } ) => {
	// Both translated up front, then chosen: a ternary between two calls
	// would leave both strings out of the catalogue.
	const unknown = __( 'Runs' );
	const counted = sprintf(
		/* translators: %d: how many times the URL was tested. */
		_n( '%d run', '%d runs', count ?? 0 ),
		count ?? 0
	);
	const label = null === count ? unknown : counted;

	return (
		// Named after its URL, for the drawer to hand the focus back to the
		// button (`useRunHistoryDrawer()`); `Button` takes no attribute of
		// a caller's. Laid out as if absent.
		<span
			className={ styles.historyAnchor }
			{ ...{ [ HISTORY_ANCHOR ]: url } }
		>
			<Button
				tone="neutral"
				look="outline"
				trailingIcon={ <ChevronRightIcon size={ 16 } /> }
				onClick={ onOpen }
				ariaLabel={ sprintf(
					/* translators: 1: the run count, e.g. "12 runs"; 2: the benchmarked URL. */
					__( '%1$s, run history of %2$s' ),
					label,
					url
				) }
			>
				{ label }
			</Button>
		</span>
	);
};

export const TriggerCell = ( { row } ) =>
	SOURCE_LABELS[ row.source ] ? (
		<Badge tone={ BadgeTones.SILVER }>
			{ SOURCE_LABELS[ row.source ] }
		</Badge>
	) : (
		<TextCell>—</TextCell>
	);

export const ScoreCell = ( { row } ) => {
	const score =
		row.status === 'success' && typeof row.score === 'number'
			? row.score
			: null;
	if ( score === null ) {
		return <TextCell>—</TextCell>;
	}
	const variant = getScoreVariant( score );

	return (
		<Badge className={ SCORE_VARIANT_CLASS[ variant ] }>{ score }</Badge>
	);
};

export const StatusCell = ( { row } ) => {
	const label = STATUS_LABELS[ row.status ] ?? row.status;

	return (
		<Badge className={ STATUS_VARIANT_CLASS[ row.status ] }>
			{ label }
		</Badge>
	);
};
