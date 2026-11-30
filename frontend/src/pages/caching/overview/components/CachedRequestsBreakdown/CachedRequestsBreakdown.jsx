import { __ } from 'lib/i18n';

import { BreakdownCard } from 'components/BreakdownCard';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { HeaderSelect } from 'components/HeaderSelect';
import { Flag } from 'components/Flag';
import { COLORS } from '../../tokens';
import { StatusDot } from 'components/StatusDot';
import { useCachedRequestsBreakdown } from './hooks/useCachedRequestsBreakdown';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

// Status dot colour by HTTP class: 1xx caution, 2xx/3xx success, 4xx/5xx critical.
const statusColor = ( code ) => {
	const n = parseInt( code, 10 );
	if ( ! n || n < 200 ) {
		return COLORS.caution;
	}
	if ( n < 400 ) {
		return COLORS.success;
	}
	return COLORS.critical;
};

// Attach the per-column leading icon (flag / status dot) to each row.
const withIcons = ( col ) =>
	col.items.map( ( item ) => {
		if ( col.iconType === 'flag' ) {
			return { ...item, icon: <Flag code={ item.raw } size={ 22 } /> };
		}
		if ( col.iconType === 'status' ) {
			return {
				...item,
				icon: <StatusDot color={ statusColor( item.raw ) } />,
			};
		}
		return item;
	} );

export const CachedRequestsBreakdown = ( { period, viewMode } ) => {
	const {
		unavailable,
		hasData,
		group,
		setGroup,
		groupOptions,
		items,
		setItems,
		itemsOptions,
		columns,
	} = useCachedRequestsBreakdown( period, viewMode );

	return (
		<PageCard
			unavailable={ unavailable }
			hasData={ hasData }
			divided={ false }
			className={ styles.block }
			title={ __( 'Cached requests breakdown' ) }
			subtitle={ __(
				'Compare cached requests by content and delivery type'
			) }
			actionsClassName={ styles.actions }
			contentClassName={ styles.columns }
			headClassName={ styles.header }
			actions={
				<>
					<HeaderSwitcher
						flush
						tabs={ groupOptions }
						activeKey={ group }
						onSelect={ setGroup }
						label={ __( 'Breakdown grouping' ) }
					/>
					<HeaderSelect
						hug
						className={ styles.itemsSelect }
						options={ itemsOptions }
						value={ items }
						onChange={ setItems }
					/>
				</>
			}
		>
			{ columns.map( ( col ) => (
				<BreakdownCard
					unavailable={ unavailable }
					key={ col.title }
					title={ col.title }
					items={ withIcons( col ) }
					className={ styles.card }
				/>
			) ) }
		</PageCard>
	);
};
