import { __ } from 'lib/i18n';
import { DataTable } from 'components/DataTable';
import { Flag } from 'components/Flag';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { SecurityEventActionBadge } from '../../../waf/common/ActionBadge';
import { CardFooterLink } from '../CardFooterLink';
import { useFirewallEvents } from './hooks/useFirewallEvents';
import styles from './styles.module.css';

// The full table's body height (five 48px rows), so an
// empty or loading card is as tall as a filled one and nothing jumps when rows
// arrive.
const EMPTY_HEIGHT = 240;

const COLUMNS = [
	{
		key: 'time',
		header: __( 'Time' ),
		className: styles.colFirst,
		track: 'minmax( 71px, max-content )',
		render: ( row ) => (
			<span className={ styles.nowrap }>{ row.time }</span>
		),
	},
	{
		key: 'action',
		header: __( 'Action' ),
		className: styles.col,
		track: 'minmax( 99px, max-content )',
		render: ( row ) => <SecurityEventActionBadge action={ row.action } />,
	},
	{
		key: 'rule',
		header: __( 'Rule' ),
		className: styles.ruleCell,
		track: 'minmax( 0, 1fr )',
		render: ( row ) => (
			<TruncatedLabel
				bare
				className={ styles.ruleText }
				text={ row.ruleText }
			/>
		),
	},
	{
		key: 'ip',
		header: __( 'IP address' ),
		className: styles.colLast,
		track: 'minmax( 156px, max-content )',
		render: ( row ) => (
			<span className={ styles.ip }>
				<Flag code={ row.country } size={ 22 } />
				<TruncatedLabel
					bare
					className={ styles.ipText }
					text={ row.ip }
				/>
			</span>
		),
	},
];

/**
 * Firewall Events (Dashboard design): the latest requests the WAF blocked or
 * challenged in the selected period, read again every 30 seconds. The shared
 * DataTable owns the card, its loading and unavailable states, and drops the
 * link while a failed read left nothing to show.
 * @param {Object} props
 * @param {string} props.period selected dashboard period, e.g. '24h'
 */
export const FirewallEvents = ( { period } ) => {
	const { rows, isLoading, unavailable, eventsUrl } = useFirewallEvents( {
		period,
	} );

	return (
		<DataTable
			// The Dashboard's row wrapper sizes the card, as for Crawl Control.
			basis="auto"
			bare
			variant="plain"
			cardClassName={ styles.card }
			title={ __( 'Live firewall events' ) }
			subtitle={ __( 'View recent requests blocked by the firewall' ) }
			columns={ COLUMNS }
			rows={ rows }
			getRowKey={ ( row ) => row.key }
			isLoading={ isLoading }
			unavailable={ unavailable }
			emptyLabel={ __( 'No requests were blocked during this period' ) }
			emptyHeight={ EMPTY_HEIGHT }
			headRowClassName={ styles.headRow }
			// Below the half-row width it sits at beside Top Attacks — scrolls on
			// phones only, as Crawl Control does.
			scrollMinWidth={ 520 }
			className={ styles.content }
			footer={
				eventsUrl && (
					<CardFooterLink href={ eventsUrl }>
						{ __( 'View all' ) }
					</CardFooterLink>
				)
			}
		/>
	);
};
