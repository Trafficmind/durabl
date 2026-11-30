import { __, sprintf } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { Toggle } from 'components/Toggle';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { SearchInput } from 'components/SearchInput';
import { DataTable } from 'components/DataTable';
import { CATEGORY_TYPES } from '../../constants';
import { useCategoriesPanel } from './hooks/useCategoriesPanel';

import s from './styles.module.css';

const TYPE_OPTIONS = [
	{ value: '', label: __( 'All types' ) },
	...CATEGORY_TYPES,
];

/**
 * Categories section of the Settings tab (Figma): a bulk "Disable" switch over
 * the selected rows, search + type filters, and the category table in its own
 * bordered box with a checkbox column (the Crawl Control Crawlers table's
 * design). All state + row mapping lives in useCategoriesPanel.
 */
const CategoriesPanel = () => {
	const {
		unavailable,
		keepControls,
		search,
		setSearch,
		type,
		setType,
		items,
		isLoading,
		emptyLabel,
		totalCount,
		rangeStart,
		rangeEnd,
		showPagination,
		canGoPrev,
		canGoNext,
		goPrev,
		goNext,
		updatingIds,
		toggleCategory,
		selectedCount,
		isSelected,
		toggleSelect,
		allSelected,
		toggleSelectAll,
		bulkActive,
		isBulkUpdating,
		handleBulkToggle,
	} = useCategoriesPanel();

	const columns = [
		{
			key: 'name',
			header: __( 'Category' ),
			className: s.colName,
			truncate: true,
			render: ( item ) => <span title={ item.name }>{ item.name }</span>,
		},
		{
			key: 'type',
			header: __( 'Type' ),
			className: s.colType,
			render: ( item ) => ( item.type || '' ).toUpperCase(),
		},
		{
			key: 'description',
			header: __( 'Description' ),
			className: s.colDescription,
			render: ( item ) => (
				<TruncatedLabel
					text={ item.description }
					className={ s.descriptionLabel }
					offsetX={ 1 }
				/>
			),
		},
		{
			key: 'status',
			header: __( 'Status' ),
			className: s.colStatus,
			render: ( item ) => (
				<Toggle
					active={ item.enabled }
					disabled={ updatingIds.includes( item.id ) }
					onClick={ () => toggleCategory( item.id, ! item.enabled ) }
					label={ sprintf(
						/* translators: %s: category name */
						__( 'Toggle %s' ),
						item.name
					) }
				/>
			),
		},
		{
			key: 'count',
			header: __( 'Count' ),
			className: s.colCount,
			truncate: true,
			render: ( item ) => String( item.count ),
		},
	];

	return (
		<DataTable
			unavailable={ unavailable }
			keepControls={ keepControls }
			className={ s.panel }
			title={ __( 'Categories' ) }
			subtitle={ __( 'Choose provider categories for blocklist checks' ) }
			// No rule under the title: the bordered table box follows it.
			divided={ false }
			headerActions={
				<div className={ s.actions }>
					{ selectedCount > 0 && (
						<>
							<div className={ s.bulkControl }>
								<span className={ s.bulkLabel }>
									{ __( 'Disable' ) }
								</span>
								<Toggle
									active={ bulkActive }
									disabled={ isBulkUpdating }
									onClick={ handleBulkToggle }
									label={ __(
										'Disable selected categories'
									) }
								/>
							</div>
							<span className={ s.divider } />
						</>
					) }
					<div className={ s.search }>
						<SearchInput
							iconPosition="leading"
							value={ search }
							onChange={ setSearch }
							placeholder={ __( 'Search…' ) }
						/>
					</div>
					<HeaderSelect
						className={ s.typeSelect }
						options={ TYPE_OPTIONS }
						value={ type }
						onChange={ setType }
					/>
				</div>
			}
			// The head and rows sit in a bordered box of their own (Figma),
			// their rules running to its sides.
			boxed
			rulesToEdges
			headRowClassName={ s.headRow }
			columns={ columns }
			rows={ items }
			getRowKey={ ( item ) => item.id }
			isLoading={ isLoading }
			emptyLabel={ emptyLabel }
			selection={ {
				isSelected,
				onToggle: toggleSelect,
				allSelected,
				onToggleAll: toggleSelectAll,
				rowLabel: __( 'Select category' ),
				allLabel: __( 'Select all categories' ),
			} }
			onRowClick={ toggleSelect }
			pagination={ {
				rangeStart,
				rangeEnd,
				total: totalCount,
				canGoPrev,
				canGoNext,
				onPrev: goPrev,
				onNext: goNext,
				show: showPagination,
			} }
			emptyHeight={ 209 }
		/>
	);
};

export default CategoriesPanel;
