import { DataTable } from 'components/DataTable';
import { __ } from 'lib/i18n';
import RunHistoryDrawer from './RunHistoryDrawer';
import TrackedUrlsCard from './TrackedUrlsCard';
import ObservatoryForm from './ObservatoryForm';
import { useBenchmarkingList } from '../hooks/useBenchmarkingList';

function BenchmarkingTable( { onSelect, view } ) {
	const {
		columns,
		rows,
		getRowKey,
		onRowClick,
		sort,
		onSort,
		drawer,
		updateDrawer,
		closeDrawer,
		isLoading,
		unavailable,
		keepControls,
		pagination,
	} = useBenchmarkingList( view );

	return (
		<>
			<DataTable
				title={ __( 'Performance tests' ) }
				subtitle={ __(
					'Run a performance test or review previous results'
				) }
				divided={ false }
				unavailable={ unavailable }
				keepControls={ keepControls }
				toolbar={ <ObservatoryForm /> }
				boxed
				variant="relaxed"
				rowsDivided
				// The head's and the rows' rules run to the box's sides.
				rulesToEdges
				// A phone scrolls the six columns inside the box rather than
				// squeezing the badges over each other.
				scrollMinWidth={ 760 }
				columns={ columns }
				rows={ rows }
				getRowKey={ getRowKey }
				onRowClick={ onRowClick }
				sort={ sort }
				onSort={ onSort }
				isLoading={ isLoading }
				pagination={ pagination }
			/>
			{ /* Keyed by URL: another URL's drawer starts on its own runs. */ }
			{ drawer && (
				<RunHistoryDrawer
					key={ drawer.url }
					drawer={ drawer }
					onUpdate={ updateDrawer }
					onSelect={ onSelect }
					onClose={ closeDrawer }
				/>
			) }
			<TrackedUrlsCard />
		</>
	);
}

export default BenchmarkingTable;
