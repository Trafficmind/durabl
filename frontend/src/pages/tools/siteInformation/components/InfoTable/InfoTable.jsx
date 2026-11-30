import { DataTable } from 'components/DataTable';
import { useInfoTable } from './hooks/useInfoTable';

/**
 * A Site Information table: the shared DataTable's `framed` box nested in the
 * card, a page at a time with the shared pager under it.
 *
 * @param {Object}        props
 * @param {string}        props.ariaLabel      the table's accessible name
 * @param {Array<Object>} props.columns        DataTable columns
 * @param {Array<Object>} props.rows           every row, in the order shown
 * @param {Function}      props.getRowKey      `(row) => key`
 * @param {number}        [props.pageSize]     the smallest page (5 or 10); none: one page
 * @param {string}        [props.emptyLabel]
 * @param {number}        props.scrollMinWidth the width below which the table
 *                                             scrolls inside its frame
 */
export const InfoTable = ( {
	ariaLabel,
	columns,
	rows,
	getRowKey,
	pageSize,
	emptyLabel,
	scrollMinWidth,
} ) => {
	const { pageRows, pagination } = useInfoTable( rows, pageSize );

	return (
		<DataTable
			ariaLabel={ ariaLabel }
			variant="framed"
			frameless
			columns={ columns }
			rows={ pageRows }
			getRowKey={ getRowKey }
			emptyLabel={ emptyLabel }
			scrollMinWidth={ scrollMinWidth }
			emptyHeight={ 120 }
			pagination={ pagination }
		/>
	);
};
