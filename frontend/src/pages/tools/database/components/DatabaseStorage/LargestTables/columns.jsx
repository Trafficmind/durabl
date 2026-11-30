import { __ } from 'lib/i18n';
import { ProgressBar } from 'components/ProgressBar';
import s from './styles.module.css';

/**
 * The Largest tables columns (Figma 10462:80530): the name and the share bar
 * sized by their content, the four figures sharing the rest, right-aligned.
 */
export const COLUMNS = [
	{
		key: 'name',
		header: __( 'Table' ),
		track: 'minmax( 0, max-content )',
		truncate: true,
		render: ( row ) => <span title={ row.name }>{ row.name }</span>,
	},
	{
		key: 'share',
		header: __( 'Share' ),
		track: 'max-content',
		cellClassName: s.shareCell,
		render: ( row ) => (
			<ProgressBar percent={ row.share } className={ s.track } />
		),
	},
	{
		key: 'rows',
		header: __( 'Rows' ),
		className: s.end,
		render: ( row ) => row.rowCount,
	},
	{
		key: 'data',
		header: __( 'Data' ),
		className: s.end,
		render: ( row ) => row.data,
	},
	{
		key: 'index',
		header: __( 'Index' ),
		className: s.end,
		render: ( row ) => row.index,
	},
	{
		key: 'total',
		header: __( 'Total' ),
		className: s.end,
		render: ( row ) => row.total,
	},
];
