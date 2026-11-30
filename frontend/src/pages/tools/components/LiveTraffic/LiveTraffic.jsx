import { __ } from 'lib/i18n';

import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { DataTable } from 'components/DataTable';
import { FiltersToggle } from 'components/FiltersToggle';
import { SearchInput } from 'components/SearchInput';
import { Note } from 'components/Note';
import { RefreshCwIcon } from 'assets/icons';
import { GROUP_BY_OPTIONS } from '../../constants';
import { LogDetails } from '../LogDetails';
import { FiltersPanel } from './FiltersPanel';
import { useLiveTraffic } from '../../hooks/useLiveTraffic';

import s from './styles.module.css';

// A grouped row is never tinted.
const NO_ROW = () => false;

const LiveTraffic = ( { initialFilters } ) => {
	const {
		loggingOnEdge,
		edgeLogUrl,
		unavailable,
		rows,
		loading,
		isGrouped,
		columns,
		emptyLabel,
		pagination,
		groupBy,
		filters,
		search,
		expandedId,
		toggleExpanded,
		isRowTinted,
		applyFilters,
		handleSearch,
		handleGroupChange,
		viewRecentRequests,
		triggerRefresh,
	} = useLiveTraffic( { initialFilters } );

	return (
		<DataTable
			title={ __( 'Live Traffic' ) }
			subtitle={ __( 'View incoming requests as they arrive' ) }
			cardClassName={ s.card }
			className={ s.content }
			unavailable={ unavailable }
			headerActions={
				<div className={ s.actions }>
					<SearchInput
						className={ s.search }
						value={ search }
						onChange={ handleSearch }
						placeholder={ __( 'Search path or IP' ) }
						iconPosition="leading"
					/>
					<Select
						options={ GROUP_BY_OPTIONS }
						value={ groupBy }
						onChange={ handleGroupChange }
						ariaLabel={ __( 'Grouping' ) }
						align="right"
						fit
					/>
					<FiltersToggle panelWidth={ 560 }>
						{ ( close ) => (
							<FiltersPanel
								applied={ filters }
								onApply={ applyFilters }
								onClose={ close }
							/>
						) }
					</FiltersToggle>
					<Button
						variant="secondary"
						icon={
							<RefreshCwIcon size={ 16 } strokeWidth={ 4 / 3 } />
						}
						onClick={ () => triggerRefresh() }
					>
						{ __( 'Refresh' ) }
					</Button>
				</div>
			}
			toolbar={
				loggingOnEdge && (
					<div className={ s.edgeNotice }>
						{ /* A standing state, not a fault: an info note, with
						     the way to the edge's own log. */ }
						<Note fill>
							<span>
								{ __(
									'This site is served through the Trafficmind edge, which now records its requests. The rows below were recorded before the switch, apart from sign-ins blocked by shared brute-force intelligence, which are still recorded here.'
								) }
								{ edgeLogUrl && (
									<>
										{ ' ' }
										<a
											className={ s.edgeLink }
											href={ edgeLogUrl }
										>
											{ __( 'View edge requests' ) }
										</a>
									</>
								) }
							</span>
						</Note>
					</div>
				)
			}
			// The log's read failing is reported by the page's own
			// `PageErrorBanner`, above the header.
			columns={ columns }
			rows={ rows }
			getRowKey={ ( row, idx ) =>
				isGrouped
					? `${ row.group_by }:${ row.group_value }:${ idx }`
					: row.id
			}
			isLoading={ loading }
			emptyLabel={ emptyLabel }
			scrollMinWidth={ 1050 }
			headRowClassName={ s.headRow }
			renderExpanded={
				isGrouped
					? undefined
					: ( row ) => (
							<div className={ s.expandedWrap }>
								<LogDetails
									seed={ row }
									onViewRecentRequests={ viewRecentRequests }
								/>
							</div>
					  )
			}
			isRowExpanded={
				isGrouped ? undefined : ( row ) => expandedId === row.id
			}
			// Given in both views: it also takes the scroll box to the card's
			// sides, where the head's rule runs.
			isRowActive={ isGrouped ? NO_ROW : isRowTinted }
			onRowClick={ isGrouped ? undefined : toggleExpanded }
			pagination={ pagination }
			// No rule between the rows (Figma), so the pager keeps the card's
			// gap above its rule, which stops at the card's padding.
			pagerInset
		/>
	);
};

export default LiveTraffic;
