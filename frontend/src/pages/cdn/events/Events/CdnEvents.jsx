import { __ } from 'lib/i18n';
import classNames from 'classnames';
import { HeaderSelect } from 'components/HeaderSelect';
import { SearchInput } from 'components/SearchInput';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { DataTable } from 'components/DataTable';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { ACTION_TYPE_OPTIONS } from '../constants';
import { useCdnEvents } from './hooks/useCdnEvents';

import cdnStyles from '../../cdn.module.css';
import s from './styles.module.css';

const columns = [
	{
		key: 'action',
		header: __( 'Action' ),
		track: 'minmax( 268px, 23fr )',
		className: s.colAction,
		truncate: true,
		render: ( row ) => (
			<TruncatedLabel text={ row.action } className={ s.cellLabel } />
		),
	},
	{
		key: 'path',
		header: __( 'File path' ),
		track: 'minmax( 0, 44fr )',
		className: s.colPath,
		truncate: true,
		render: ( row ) => (
			<TruncatedLabel
				text={ row.filePath }
				className={ s.cellLabel }
				tooltipClassName={ s.pathTooltip }
			/>
		),
	},
	{
		key: 'ip',
		header: __( 'IP' ),
		track: 'minmax( 0, 15fr )',
		truncate: true,
		render: ( row ) => row.ip,
	},
	{
		key: 'time',
		header: __( 'Time' ),
		track: 'minmax( 180px, 18fr )',
		truncate: true,
		render: ( row ) => row.time,
	},
];

const CdnEvents = ( { period } ) => {
	const {
		isError,
		rows,
		total,
		page,
		perPage,
		emptyText,
		search,
		setSearch,
		actionType,
		handleActionChange,
		handlePerPageChange,
		goPrev,
		goNext,
	} = useCdnEvents( period );

	return (
		<DataTable
			unavailable={ isError }
			variant="framed"
			cardClassName={ s.card }
			columns={ columns }
			rows={ rows }
			getRowKey={ ( row ) => row.id }
			emptyLabel={ emptyText }
			scrollMinWidth={ 900 }
			toolbar={
				<div className={ s.filters }>
					<SearchInput
						value={ search }
						onChange={ setSearch }
						placeholder={ __( 'Search…' ) }
						iconPosition="leading"
						className={ classNames(
							s.search,
							cdnStyles.searchInput
						) }
					/>
					<HeaderSelect
						hug
						align="left"
						options={ ACTION_TYPE_OPTIONS }
						value={ actionType }
						onChange={ handleActionChange }
					/>
				</div>
			}
			pagination={ {
				rangeStart: ( page - 1 ) * perPage + 1,
				rangeEnd: Math.min( page * perPage, total ),
				total,
				canGoPrev: page > 1,
				canGoNext: page * perPage < total,
				onPrev: goPrev,
				onNext: goNext,
				perPageOptions: PER_PAGE_OPTIONS,
				perPage,
				onPerPageChange: handlePerPageChange,
				show: total > PER_PAGE_OPTIONS[ 0 ].value,
			} }
		/>
	);
};

export default CdnEvents;
