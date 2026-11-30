import { __ } from 'lib/i18n';
import {
	ALL_CATEGORIES,
	CATEGORIES,
	SEARCH_MAX_LENGTH,
	recordKey,
} from 'lib/auditLog';
import { CalendarFoldIcon, DownloadIcon, SettingsGearIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { DataTable } from 'components/DataTable';
import { IconButton } from 'components/IconButton';
import { SearchInput } from 'components/SearchInput';
import { Select } from 'components/Select';
import { boardStroke } from '../../../lib/iconStroke';
import { EventRecord } from '../EventRecord';
import { eventColumns } from './columns';
import { CATEGORY_LABEL } from '../../display';
import { useRecentEvents } from './hooks/useRecentEvents';
import s from './styles.module.css';

const CATEGORY_OPTIONS = [
	{ value: ALL_CATEGORIES, label: __( 'All categories' ) },
	...CATEGORIES.map( ( key ) => ( {
		value: key,
		label: CATEGORY_LABEL[ key ],
	} ) ),
];

const EMPTY_TEXT = __( 'No events match these filters' );

// The board draws every icon at a 1.3px line. These two are not 24-unit
// icons: `calendar-fold` is drawn on a 20-unit box and the gear on 18.
const ICON = 16;
const CALENDAR_STROKE = boardStroke( ICON, 20 );
const GEAR_STROKE = boardStroke( ICON, 18 );

/**
 * Tools → Audit Log's Recent events (Figma "Tools-Audit Log"): one card with
 * the section header and its controls, the events table with the open
 * record under its row, and the pager.
 *
 * @param {Object}   props
 * @param {Function} props.onOpenSettings opens the audit log settings
 */
export const RecentEvents = ( { onOpenSettings } ) => {
	const {
		search,
		setSearch,
		range,
		rangeOptions,
		setRange,
		category,
		setCategory,
		rows,
		openId,
		toggleRecord,
		isLoading,
		unavailable,
		isRowOpen,
		pagination,
		canExport,
		exporting,
		handleExport,
	} = useRecentEvents();

	return (
		<DataTable
			title={ __( 'Recent events' ) }
			subtitle={ __( 'Review security-related actions on this site' ) }
			cardClassName={ s.card }
			className={ s.content }
			headRowClassName={ s.headRow }
			unavailable={ unavailable }
			headerActions={
				<div className={ s.actions }>
					<SearchInput
						className={ s.search }
						value={ search }
						onChange={ setSearch }
						placeholder={ __( 'Search' ) }
						iconPosition="leading"
						maxLength={ SEARCH_MAX_LENGTH }
					/>
					<Select
						options={ rangeOptions }
						value={ range }
						onChange={ setRange }
						ariaLabel={ __( 'Time range' ) }
						trailingIcon={
							<CalendarFoldIcon
								size={ ICON }
								strokeWidth={ CALENDAR_STROKE }
							/>
						}
						align="right"
						fit
					/>
					<Select
						options={ CATEGORY_OPTIONS }
						value={ category }
						onChange={ setCategory }
						ariaLabel={ __( 'Event category' ) }
						align="right"
						fit
					/>
					<span className={ s.divider } aria-hidden="true" />
					<Button
						variant="secondary"
						icon={
							<DownloadIcon
								width={ ICON }
								height={ ICON }
								strokeWidth={ boardStroke( ICON ) }
							/>
						}
						disabled={ ! canExport }
						loading={ exporting }
						onClick={ handleExport }
					>
						{ __( 'Export log' ) }
					</Button>
					<span className={ s.divider } aria-hidden="true" />
					<IconButton
						outlined
						label={ __( 'Audit log settings' ) }
						onClick={ onOpenSettings }
					>
						<SettingsGearIcon
							size={ ICON }
							strokeWidth={ GEAR_STROKE }
						/>
					</IconButton>
				</div>
			}
			// The events read failing is reported by the page's own
			// `PageErrorBanner`, above the header.
			columns={ eventColumns( { openId, onToggle: toggleRecord } ) }
			rows={ rows }
			getRowKey={ recordKey }
			isLoading={ isLoading }
			emptyLabel={ EMPTY_TEXT }
			scrollMinWidth={ 1100 }
			renderExpanded={ ( record ) => (
				<div className={ s.expandedWrap }>
					<EventRecord record={ record } />
				</div>
			) }
			isRowExpanded={ isRowOpen }
			onRowClick={ ( record ) => toggleRecord( recordKey( record ) ) }
			isRowActive={ isRowOpen }
			pagination={ pagination }
			// No rule between the rows (Figma), so the pager keeps the card's
			// gap above its rule, which stops at the card's padding.
			pagerInset
		/>
	);
};
