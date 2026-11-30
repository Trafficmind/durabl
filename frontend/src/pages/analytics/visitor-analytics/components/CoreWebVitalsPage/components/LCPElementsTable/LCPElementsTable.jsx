import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { DataTable } from 'components/DataTable';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useLCPElementsTable } from './hooks/useLCPElementsTable';
import s from './styles.module.css';

/**
 * LCP Elements table (Figma 10531:229650) — Element / LCP (rating-coloured) / Count
 * in a bordered box, the page-size picker and the pager under it.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const LCPElementsTable = ( { period, isInitialized } ) => {
	const { rows, isLoading, unavailable, pagination } = useLCPElementsTable( {
		period,
		isInitialized,
	} );

	const columns = [
		{
			key: 'element',
			header: __( 'Element' ),
			className: s.colElement,
			track: 'minmax( 0, 14fr )',
			truncate: true,
			render: ( row ) => row.element,
		},
		{
			key: 'lcp',
			header: __( 'LCP' ),
			className: s.colLcp,
			track: 'minmax( 0, 9fr )',
			truncate: true,
			// A node, so the table leaves it as is: the label fills the cell
			// itself, the box the hover text measures.
			render: ( row ) => (
				<TruncatedLabel
					bare
					className={ classNames( s.lcpValue, s[ row.tone ] ) }
					text={ row.lcpText }
				/>
			),
		},
		{
			key: 'count',
			header: __( 'Count' ),
			className: s.colCount,
			track: 'minmax( 0, 9fr )',
			truncate: true,
			render: ( row ) => row.counts,
		},
	];

	return (
		<DataTable
			variant="plain"
			boxed
			divided={ false }
			unavailable={ unavailable }
			title={ __( 'LCP elements' ) }
			subtitle={ __( 'Inspect elements most frequently flagged as LCP' ) }
			columns={ columns }
			rows={ rows }
			getRowKey={ ( row, i ) => i }
			isLoading={ isLoading }
			emptyHeight={ 205 }
			pagination={ pagination }
		/>
	);
};
