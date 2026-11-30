import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import { ListFilterIcon } from 'assets/icons';
import MiniChart from 'components/MiniChart';
import { InfoToggle } from 'components/InfoToggle';
import { Badge } from 'components/Badge';
import { Note } from 'components/Note';
import { DataTable } from 'components/DataTable';
import { FiltersToggle } from 'components/FiltersToggle';
import { HeaderFilters } from '../../../common/HeaderFilters';
import radius from '../../../common/cardRadius.module.css';
import StatusBadge from '../StatusBadge';
import ContentSignalBadge from '../ContentSignalBadge';
import RobotsCoverageNote from '../RobotsCoverageNote';
import { useAvailabilityTable } from './hooks/useAvailabilityTable';
import s from './styles.module.css';

// Figma 9214:112020: an 84 × 36px sparkline, so a row is 16 + 36 + 16 = 68px.
const CHART_WIDTH = 84;
const CHART_HEIGHT = 36;

/**
 * Availability table (Figma 9214:111996): robots.txt hostnames with a request
 * sparkline, success/failure counts, HTTP status and content-signal
 * declaration — the read-only twin of the Crawlers table (no checkboxes/bulk
 * actions), 10 rows per page. Owns its own Filters button/panel (the
 * page-level one is hidden on this tab) and surfaces the Trafficmind-managed
 * robots.txt toggle in its header. Built on the shared DataTable.
 * @param {Object}   root0
 * @param {string}   root0.period
 * @param {boolean}  root0.policyEnabled    whether Trafficmind manages robots.txt
 * @param {boolean}  root0.policyUnknown    the policy has not been read (loading or failed)
 * @param {string}   root0.policyNote       edge configuration prerequisite
 * @param {boolean}  root0.physicalFile     a robots.txt file on the server keeps Durabl out
 * @param {boolean}  root0.notServed        WordPress serves no robots.txt here for Durabl to extend
 * @param {boolean}  root0.isPolicyToggling
 * @param {Function} root0.onPolicyToggle
 */
const AvailabilityTable = ( {
	period,
	policyEnabled,
	policyUnknown,
	policyNote,
	physicalFile,
	notServed,
	isPolicyToggling,
	onPolicyToggle,
} ) => {
	const {
		coverage,
		unavailable,
		items,
		rangeStart,
		rangeEnd,
		totalCount,
		showPagination,
		canGoPrev,
		canGoNext,
		goPrev,
		goNext,
		filters,
		setFilters,
		perPage,
		setPerPage,
		perPageOptions,
		isLoading,
		emptyHeight,
	} = useAvailabilityTable( { period } );

	const columns = [
		{
			key: 'hostname',
			header: __( 'Hostname' ),
			className: s.colHostname,
			truncate: true,
			render: ( item ) => <span title={ item.path }>{ item.path }</span>,
		},
		{
			key: 'requests',
			header: __( 'Requests' ),
			className: s.colRequests,
			render: ( item ) => (
				<>
					<MiniChart
						data={ item.requestsHistory }
						period={ period }
						width={ CHART_WIDTH }
						height={ CHART_HEIGHT }
					/>
					<div className={ s.requestCounts }>
						<span>
							{ sprintf(
								/* translators: %s: formatted request count */
								__( 'Successful %s' ),
								formatNumberShort( item.successful )
							) }
						</span>
						<span className={ s.unsuccessful }>
							{ sprintf(
								/* translators: %s: formatted request count */
								__( 'Unsuccessful %s' ),
								formatNumberShort( item.unsuccessful )
							) }
						</span>
					</div>
				</>
			),
		},
		{
			key: 'status',
			header: __( 'Status' ),
			className: s.colStatus,
			render: ( item ) => <StatusBadge status={ item.status } />,
		},
		{
			key: 'signals',
			header: __( 'Content Signals' ),
			className: s.colSignals,
			// "Not Set" is a claim about the policy; with the policy unread
			// the cell stays empty rather than making it. A local row is read
			// from the site's own robots.txt snapshot instead.
			render: ( item ) => {
				if ( coverage.isLocal ) {
					return item.contentSignal === 'unknown' ? (
						<Badge>{ __( 'Unknown' ) }</Badge>
					) : (
						<ContentSignalBadge
							policyEnabled={ item.contentSignal === 'declared' }
						/>
					);
				}
				return policyUnknown ? null : (
					<ContentSignalBadge policyEnabled={ policyEnabled } />
				);
			},
		},
	];

	return (
		<DataTable
			isLoading={ isLoading }
			boxed
			// 16px corners on the card and its table box (Figma).
			cardClassName={ radius.card }
			className={ classNames( radius.boxedContent, s.content ) }
			// 68px rows with no rule between them, a 500-weight head (Figma).
			variant="relaxed"
			// The head's rule runs to the box's sides.
			rulesToEdges
			unavailable={ unavailable }
			title={ __( 'Availability' ) }
			subtitle={ __(
				'Track requests for robots.txt and the response status'
			) }
			headingClassName={ s.titleBlock }
			headClassName={ s.head }
			// No rule under the title (Figma).
			divided={ false }
			toolbar={
				coverage.isLocal && <RobotsCoverageNote coverage={ coverage } />
			}
			emptyLabel={ coverage.emptyLabel }
			// The managed-robots.txt switch is a setting read from its own query,
			// not an action on this list — it stays when the list could not be
			// read. The filters act on the rows, so they go with them.
			persistentActions={
				<div className={ s.policy }>
					<InfoToggle
						active={ !! policyEnabled }
						unknown={ policyUnknown }
						disabled={ isPolicyToggling }
						// Grey at once on the click: the switch keeps its
						// position until the save is confirmed, so nothing else
						// shows that the click was taken.
						disabledLookDelayed={ false }
						onToggle={ onPolicyToggle }
						label={ __( 'Durabl managed' ) }
						tooltip={ __(
							'Automatically manages your robots.txt file for AI crawlers'
						) }
						toggleLabel={ __(
							'Toggle Trafficmind managed robots.txt'
						) }
					/>
				</div>
			}
			// The switch's prerequisite note, a line of its own under the title
			// row, so it runs the card's full width.
			headContent={
				( policyNote || physicalFile || notServed ) && (
					<>
						{ policyNote && (
							<p className={ s.policyNote }>{ policyNote }</p>
						) }
						{ physicalFile && (
							<Note tone="caution" fill>
								{ __(
									'A robots.txt file on the server is served instead of the one WordPress builds, so Durabl cannot change it. Remove the file to let Durabl manage robots.txt.'
								) }
							</Note>
						) }
						{ notServed && ! physicalFile && (
							<Note tone="caution" fill>
								{ __(
									'WordPress serves robots.txt only with pretty permalinks and a site address at the domain root, so Durabl cannot add its rules here. Choose a permalink structure other than Plain in Settings → Permalinks, or manage robots.txt at the domain root.'
								) }
							</Note>
						) }
					</>
				)
			}
			headerActions={
				<FiltersToggle
					// Figma's Filters field: a 16px list-filter glyph, 10px in
					// from the edge.
					icon={ <ListFilterIcon /> }
					className={ s.filters }
				>
					{ ( close ) => (
						<HeaderFilters
							period={ period }
							applied={ filters }
							onApply={ setFilters }
							onClose={ close }
						/>
					) }
				</FiltersToggle>
			}
			columns={ columns }
			rows={ items }
			getRowKey={ ( item ) => item.key }
			// No floor on wider screens, where the columns shrink as designed.
			// On phones `s.content` sets one, so the request counts and status
			// badges keep their columns and the box scrolls sideways — an
			// empty table's head too, while DataTable keeps the empty message
			// in view.
			scrollMinWidth="var( --availability-table-min-width, 0px )"
			emptyHeight={ emptyHeight }
			pagination={ {
				rangeStart,
				rangeEnd,
				total: totalCount,
				canGoPrev,
				canGoNext,
				onPrev: goPrev,
				onNext: goNext,
				show: showPagination,
				perPageOptions,
				perPage,
				onPerPageChange: setPerPage,
			} }
		/>
	);
};

export default AvailabilityTable;
