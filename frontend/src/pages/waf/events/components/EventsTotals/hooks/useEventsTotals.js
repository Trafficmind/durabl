import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import { CircleCheckIcon, PuzzleIcon, BanIcon } from 'assets/icons';
import {
	useEventsTotalsQuery,
	useEventsSummaryByActionQuery,
	useRequestsOverTimeQuery,
} from '../../../hooks/useEventsApi';
import { totalFigures, totalsSeries } from './eventsTotalsCards';

// Figma 10994:264516: Allowed, Challenged, Blocked, each in its own tone.
const CARDS = [
	{
		key: 'allowed',
		label: __( 'Allowed' ),
		Icon: CircleCheckIcon,
		tone: 'accent',
	},
	{
		key: 'challenged',
		label: __( 'Challenged' ),
		Icon: PuzzleIcon,
		tone: 'caution',
	},
	{ key: 'blocked', label: __( 'Blocked' ), Icon: BanIcon, tone: 'critical' },
];

/**
 * The Events KPI row: allowed, challenged and blocked requests of the period,
 * each with its change against the previous window where the answer has one
 * and its sparkline over the period.
 *
 * @param {Object} root0
 * @param {string} root0.period Selected period key.
 * @return {{cards: Array<Object>, allowedUnknown: boolean}} Card props, and
 *         whether the local log cannot tell the allowed requests.
 */
export const useEventsTotals = ( { period } ) => {
	const { data, isError } = useEventsTotalsQuery( { period } );
	const { data: byAction = [] } = useEventsSummaryByActionQuery( { period } );
	const { data: requests = [] } = useRequestsOverTimeQuery( { period } );
	const unavailable = isError && ! data;

	return useMemo( () => {
		const series = totalsSeries( byAction, requests );
		const cards = CARDS.map( ( { key, label, Icon, tone } ) => {
			const { value, positive, rising } = totalFigures(
				data?.[ key ],
				formatNumberShort,
				unavailable
			);

			return {
				key,
				label,
				Icon,
				tone,
				value,
				// The arrow carries the direction, so the figure goes unsigned.
				change: positive?.replace( /^-/, '' ),
				rising,
				series: series[ key ],
			};
		} );

		return {
			cards,
			allowedUnknown: !! data && null === data.allowed?.total,
		};
	}, [ data, unavailable, byAction, requests ] );
};
