import { useState, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import {
	useEventsByServiceQuery,
	useEventsBySourceQuery,
} from '../../../hooks/useEventsApi';
import { systemTypeLabel } from '../../../../../../lib/securityEventLabels';
import {
	dimensionTitle,
	groupByKey,
	sourceItemLabel,
} from './eventsBreakdownRows';

const ITEMS_OPTIONS = [
	{ value: '5', label: __( 'Show 5' ) },
	{ value: '10', label: __( 'Show 10' ) },
	{ value: '15', label: __( 'Show 15' ) },
];

/**
 * View-model for the Events "Activity Breakdown" grid — one BreakdownCard per
 * traffic dimension, led by "Threat Detection Summary" (service distribution,
 * from by-service) then the by-source dimensions. Each card is scaled to its
 * own top value; the Items select caps rows per card. Local sites return fewer
 * dimensions; a bound domain returns the full set (referers, user agents, …).
 * @param {Object} root0
 * @param {string} root0.period
 */
export const useEventsBreakdown = ( { period } ) => {
	const [ items, setItems ] = useState( '5' );
	const { data: serviceData = [], isError: serviceDown } =
		useEventsByServiceQuery( { period } );
	const { data: sourceData = [], isError: sourceDown } =
		useEventsBySourceQuery( { period } );

	const cards = useMemo( () => {
		const limit = parseInt( items, 10 ) || 5;

		// Threat Detection Summary — service (system_type) distribution.
		const threatCard = {
			key: 'threat',
			// Two reads, several cards: the service distribution is this card's
			// alone and the by-source dimensions are the others'. A shared union
			// made every card claim a failure that belonged to its neighbour.
			unavailable: serviceDown,
			title: __( 'Threat Detection Summary' ),
			isCountry: false,
			items: ( serviceData || [] )
				.map( ( row ) => ( {
					field: row.field,
					total: Number( row.total ) || 0,
				} ) )
				.sort( ( a, b ) => b.total - a.total )
				.slice( 0, limit )
				.map( ( s ) => ( {
					key: s.field,
					label: systemTypeLabel( s.field ),
					value: s.total,
					valueText: formatNumberShort( s.total ),
				} ) ),
		};

		// One card per by-source dimension.
		const sourceCards = groupByKey( sourceData, limit ).map( ( g ) => {
			const title = dimensionTitle( g.key );
			return {
				key: g.key,
				title,
				isCountry: g.key === 'country',
				unavailable: sourceDown,
				items: g.rows.map( ( r, i ) => ( {
					key: `${ g.key }-${ r.value }-${ i }`,
					label: sourceItemLabel( g.key, r, title ),
					value: r.total,
					valueText: formatNumberShort( r.total ),
					raw: r.value,
				} ) ),
			};
		} );

		return [ threatCard, ...sourceCards ];
	}, [ serviceData, sourceData, items, serviceDown, sourceDown ] );

	return {
		// Kept for the page's "nothing to show at all" decision; each card
		// carries its own verdict above.
		unavailable: serviceDown && sourceDown,
		cards,
		hasCards: cards.some( ( c ) => c.items.length > 0 ),
		items,
		setItems,
		itemsOptions: ITEMS_OPTIONS,
	};
};
