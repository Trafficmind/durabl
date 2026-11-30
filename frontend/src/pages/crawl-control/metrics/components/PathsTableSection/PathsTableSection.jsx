import { __ } from 'lib/i18n';

import { DataTable } from 'components/DataTable';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import radius from '../../../common/cardRadius.module.css';
import { usePathsTableSection } from './hooks/usePathsTableSection';

import s from './styles.module.css';

const MODE_TABS = [
	{ key: 'paths', label: __( 'Paths' ) },
	{ key: 'patterns', label: __( 'Patterns' ) },
];

const PathsTableSection = ( { filters, period } ) => {
	const {
		unavailable,
		isPaths,
		setModeToPaths,
		setModeToPatterns,
		statusFilter,
		setStatusFilter,
		statusOptions,
		items,
		rangeStart,
		rangeEnd,
		totalCount,
		showPagination,
		perPage,
		setPerPage,
		perPageOptions,
		canGoPrev,
		canGoNext,
		goPrev,
		goNext,
	} = usePathsTableSection( { filters, period } );

	const columns = [
		{
			key: 'path',
			header: __( 'Path' ),
			className: s.colPath,
			track: 'minmax( max-content, 207px )',
			render: ( item ) => (
				<a
					href={ item.href }
					target="_blank"
					rel="noopener noreferrer"
					title={ item.path }
					className={ s.pathLink }
				>
					{ item.path }
				</a>
			),
		},
		{
			key: 'host',
			header: __( 'Host' ),
			className: s.colHost,
			track: 'minmax( max-content, 1fr )',
			render: ( item ) => <span title={ item.host }>{ item.host }</span>,
		},
		{
			key: 'contentType',
			header: __( 'Content type' ),
			className: s.colContentType,
			track: 'minmax( max-content, 1fr )',
			render: ( item ) => item.contentType,
		},
		{
			key: 'bytes',
			header: __( 'Bytes transferred' ),
			className: s.colBytes,
			track: 'minmax( max-content, 140px )',
			render: ( item ) => item.bytesTransferred,
		},
		{
			key: 'allowed',
			header: __( 'Allowed requests' ),
			className: s.colAllowed,
			track: 'minmax( max-content, 1fr )',
			render: ( item ) => item.allowedRequests,
		},
		{
			key: 'referral',
			header: __( 'Referral traffic' ),
			className: s.colReferral,
			track: 'minmax( max-content, 1fr )',
			render: ( item ) => item.referralTraffic,
		},
	];

	return (
		<DataTable
			unavailable={ unavailable }
			title={ __( 'Crawled paths' ) }
			subtitle={ __(
				'See which paths and URL patterns AI crawlers request most'
			) }
			headingClassName={ s.titleBlock }
			headClassName={ s.head }
			// No rule under the title (Figma).
			divided={ false }
			persistentActions={
				<div className={ s.actions }>
					<HeaderSwitcher
						tabs={ statusOptions.map( ( { value, label } ) => ( {
							key: value,
							label,
						} ) ) }
						activeKey={ statusFilter }
						onSelect={ setStatusFilter }
						label={ __( 'Status code' ) }
					/>
					<HeaderSwitcher
						tabs={ MODE_TABS }
						activeKey={ isPaths ? 'paths' : 'patterns' }
						onSelect={ ( key ) =>
							key === 'paths'
								? setModeToPaths()
								: setModeToPatterns()
						}
						label={ __( 'Group by' ) }
					/>
				</div>
			}
			boxed
			// 16px corners on the card and its table box (Figma).
			cardClassName={ radius.card }
			className={ radius.boxedContent }
			// 16px above and below the head and every row, no rule between
			// rows, a 500-weight head (Figma).
			variant="relaxed"
			// No rule under the head either, so the head is 48px (Figma).
			headDivided={ false }
			columns={ columns }
			rows={ items }
			getRowKey={ ( item ) => item.key }
			// Every column is at least as wide as its widest head or value
			// (its `track`), so the table is never narrower than that and the
			// box scrolls sideways when the card is — an empty table's head
			// too, while DataTable keeps the empty message in view.
			scrollMinWidth="max-content"
			emptyHeight={ 205 }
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

export default PathsTableSection;
