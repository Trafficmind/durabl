import { __, _n, sprintf } from 'lib/i18n';
import { CalendarFoldIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { DataTable } from 'components/DataTable';
import { Select } from 'components/Select';
import { TruncatedLabel } from 'components/TruncatedLabel';
import DrawerHead from './DrawerHead';
import { useRunHistory } from '../hooks/useRunHistory';
import styles from '../performance.module.css';

/**
 * Run history (Figma 12776:223519), the drawer's first view: the URL's runs
 * with their count, narrowed by period and status, Compare runs, and the runs
 * sorted and a page at a time.
 *
 * @param {Object}   props
 * @param {Object}   props.drawer     `useHistoryView()`'s drawer
 * @param {Function} props.headingRef the heading's ref (`DrawerHead`)
 * @param {Function} props.onUpdate   merges into the drawer's state
 * @param {Function} props.onSelect   opens a run's details, by id
 * @param {Function} props.onClose    closes the drawer
 */
export default function RunHistory( {
	drawer,
	headingRef,
	onUpdate,
	onSelect,
	onClose,
} ) {
	const {
		url,
		total,
		periodOptions,
		period,
		setPeriod,
		statusOptions,
		status,
		setStatus,
		canCompare,
		openCompare,
		columns,
		rows,
		getRowKey,
		onRowClick,
		isRowClickable,
		sort,
		onSort,
		isLoading,
		unavailable,
		emptyLabel,
		pagination,
	} = useRunHistory( drawer, onUpdate, onSelect );
	const count = sprintf(
		/* translators: %d: how many times the URL was tested. */
		_n( '%d run', '%d runs', total ?? 0 ),
		total ?? 0
	);

	return (
		<>
			<DrawerHead
				title={ __( 'Run history' ) }
				headingRef={ headingRef }
				subtitle={
					<>
						<TruncatedLabel
							bare
							className={ styles.drawerUrl }
							text={ url }
						/>
						{ /* The count is unknown until the URL's runs are read. */ }
						{ null !== total && (
							<span className={ styles.drawerCount }>
								<span aria-hidden="true">·</span>
								{ count }
							</span>
						) }
					</>
				}
				onClose={ onClose }
			/>

			<div className={ styles.drawerControls }>
				<div className={ styles.drawerFilters }>
					<Select
						size="lg"
						className={ styles.drawerFilter }
						trailingIcon={ <CalendarFoldIcon /> }
						options={ periodOptions }
						value={ period }
						onChange={ setPeriod }
						ariaLabel={ __( 'Period' ) }
					/>
					<Select
						size="lg"
						className={ styles.drawerFilter }
						options={ statusOptions }
						value={ status }
						onChange={ setStatus }
						ariaLabel={ __( 'Status' ) }
					/>
				</div>
				<Button
					tone="accent"
					look="main"
					size="lg"
					onClick={ openCompare }
					disabled={ ! canCompare }
				>
					{ __( 'Compare runs' ) }
				</Button>
			</div>

			{ /* A plain block: `PageCard` grows in a flex column, which would
			     put the pager at the panel's foot. */ }
			<div>
				<DataTable
					ariaLabel={ __( 'Run history' ) }
					frameless
					boxed
					rounded
					variant="relaxed"
					// The head's rule runs to the box's sides.
					rulesToEdges
					columns={ columns }
					rows={ rows }
					getRowKey={ getRowKey }
					onRowClick={ onRowClick }
					isRowClickable={ isRowClickable }
					sort={ sort }
					onSort={ onSort }
					// A narrow drawer scrolls the runs sideways rather than
					// squeezing a badge out of its column. `min-content`: each
					// column at its own widest value; `max-content` would count
					// the three equal shares at the widest of the three.
					scrollMinWidth="min-content"
					isLoading={ isLoading }
					unavailable={ unavailable }
					emptyLabel={ emptyLabel }
					emptyHeight={ 200 }
					pagination={ pagination }
				/>
			</div>
		</>
	);
}
