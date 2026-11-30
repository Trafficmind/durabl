import { __ } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { Flag } from 'components/Flag';
import { BreakdownCard } from 'components/BreakdownCard';
import { NoData } from 'components/NoData';
import { useEventsBreakdown } from './hooks/useEventsBreakdown';
import { PageCard } from 'components/PageCard';

import s from './styles.module.css';

/**
 * Events "Activity Breakdown" — a grid of per-dimension breakdown cards led by
 * Threat Detection Summary (service distribution). Top-N per card is controlled
 * by the Items select. Pure render; data lives in useEventsBreakdown.
 * @param {Object} props
 * @param {string} props.period page-level selected period.
 */
export const EventsBreakdown = ( { period } ) => {
	const { cards, hasCards, items, setItems, itemsOptions, unavailable } =
		useEventsBreakdown( { period } );

	return (
		<PageCard
			unavailable={ unavailable }
			hasData={ hasCards }
			divided={ false }
			title={ __( 'Activity breakdown' ) }
			subtitle={ __( 'Compare requests across key traffic categories' ) }
			actions={
				<HeaderSelect
					className={ s.itemsSelect }
					compact
					options={ itemsOptions }
					value={ items }
					onChange={ setItems }
				/>
			}
		>
			{ hasCards ? (
				<div className={ s.grid }>
					{ cards.map( ( card ) => (
						<BreakdownCard
							key={ card.key }
							className={ s.card }
							nested
							// Spread over the card only when the list is full; a
							// shorter one stays at the top.
							spread={
								card.key !== 'threat' &&
								card.items.length >= parseInt( items, 10 )
							}
							title={ card.title }
							unavailable={ card.unavailable }
							items={
								card.isCountry
									? card.items.map( ( it ) => ( {
											...it,
											icon: (
												<Flag
													code={ it.raw }
													size={ 22 }
												/>
											),
									  } ) )
									: card.items
							}
						/>
					) ) }
				</div>
			) : (
				<NoData height={ 120 } unavailable={ unavailable } />
			) }
		</PageCard>
	);
};
