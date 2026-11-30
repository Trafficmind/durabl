import { __ } from 'lib/i18n';
import { DataTable } from 'components/DataTable';
import { COLUMNS } from './columns';
import { useLargestTables } from './hooks/useLargestTables';

const rowKey = ( row ) => row.name;

/**
 * Tools → Database's Largest tables (Figma 10462:80520): every listed table,
 * largest first, in DataTable's `framed` box under the title, with the shared
 * pager.
 */
export const LargestTables = () => {
	const { rows, isLoading, unavailable, pagination } = useLargestTables();

	return (
		<DataTable
			title={ __( 'Largest tables' ) }
			ariaLabel={ __( 'Largest database tables' ) }
			variant="framed"
			divided={ false }
			columns={ COLUMNS }
			rows={ rows }
			getRowKey={ rowKey }
			isLoading={ isLoading }
			unavailable={ unavailable }
			emptyHeight={ 160 }
			scrollMinWidth={ 900 }
			pagination={ pagination }
		/>
	);
};
