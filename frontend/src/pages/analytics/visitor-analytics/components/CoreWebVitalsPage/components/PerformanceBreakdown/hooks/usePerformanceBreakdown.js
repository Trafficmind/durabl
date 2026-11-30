import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { getCountryName } from 'lib/countries';
import {
	browserLabel,
	groupClientRows,
	operatingSystemLabel,
} from 'lib/mappings';
import {
	useINPTabsApi,
	useCLSTabsApi,
} from '../../../../../hooks/useVisitorAnalyticsApi';
import { CWV_ITEMS_OPTIONS } from '../../../constants';

const calculatePercentages = ( data ) => {
	if ( ! data ) {
		return { good: 0, needsImprovement: 0, poor: 0 };
	}

	const totals = data.reduce(
		( acc, item ) => ( {
			good: acc.good + ( item.good || 0 ),
			needsImprovement:
				acc.needsImprovement + ( item.needsImprovement || 0 ),
			poor: acc.poor + ( item.poor || 0 ),
		} ),
		{ good: 0, needsImprovement: 0, poor: 0 }
	);

	const total = totals.good + totals.needsImprovement + totals.poor;
	if ( total === 0 ) {
		return { good: 0, needsImprovement: 0, poor: 0 };
	}

	return {
		good: Math.round( ( totals.good / total ) * 100 ),
		needsImprovement: Math.round(
			( totals.needsImprovement / total ) * 100
		),
		poor: Math.round( ( totals.poor / total ) * 100 ),
	};
};

// Breakdown dimensions per card. `country` keys are ISO codes → resolved names.
const INP_TABS = [
	{ key: 'browser', label: __( 'Browser' ) },
	{ key: 'operating_system', label: __( 'Operating system' ) },
	{ key: 'country', label: __( 'Country' ) },
];

const CLS_TABS = [
	{ key: 'url', label: __( 'URL' ) },
	{ key: 'browser', label: __( 'Browser' ) },
	{ key: 'operating_system', label: __( 'Operating system' ) },
	{ key: 'country', label: __( 'Country' ) },
];

const AXIS_INTERVALS = 6;

// A row is its name alone, no flag or logo (Figma 3337:16906).
const labelFor = ( dimension, key ) => {
	if ( dimension === 'country' ) {
		return { label: getCountryName( key ) };
	}
	if ( dimension === 'browser' ) {
		return { label: browserLabel( key ) };
	}
	if ( dimension === 'operating_system' ) {
		return { label: operatingSystemLabel( key ) };
	}
	return { label: key };
};

// The client dimensions: their unknown values (empty, `unknown`, `others` in
// any case) are one "Unknown" row (`lib/mappings` → `clientKeyOf()`), its
// session counts the sums of theirs.
const CLIENT_DIMENSIONS = [ 'browser', 'operating_system' ];

const sumOf = ( rows, field ) =>
	rows.reduce( ( sum, row ) => sum + ( row[ field ] || 0 ), 0 );

const mergedRows = ( data, dimension ) =>
	CLIENT_DIMENSIONS.includes( dimension )
		? groupClientRows( data, ( row ) => row.key ).map(
				( { key, rows } ) => ( {
					key,
					good: sumOf( rows, 'good' ),
					needsImprovement: sumOf( rows, 'needsImprovement' ),
					poor: sumOf( rows, 'poor' ),
				} )
		  )
		: data ?? [];

// Shape a metric's per-dimension rows into label + stacked-count segments and
// derive the shared count axis (max row total rounded to a nice value).
const buildCard = ( data, dimension ) => {
	const rows = mergedRows( data, dimension ).map( ( row ) => {
		const good = row.good || 0;
		const needsImprovement = row.needsImprovement || 0;
		const poor = row.poor || 0;
		return {
			...labelFor( dimension, row.key ),
			good,
			needsImprovement,
			poor,
			total: good + needsImprovement + poor,
		};
	} );

	// Axis tops out at the largest row total from the backend — never rounded
	// up — so no bar can exceed the axis and the biggest one fills the track.
	const maxTotal = rows.reduce(
		( max, row ) => Math.max( max, row.total ),
		0
	);
	const axisMax = maxTotal > 0 ? maxTotal : AXIS_INTERVALS;
	const axisTicks = Array.from( { length: AXIS_INTERVALS + 1 }, ( _, i ) =>
		Math.round( ( axisMax / AXIS_INTERVALS ) * i )
	);

	return {
		rows,
		axisMax,
		axisTicks,
		percentages: calculatePercentages( data ),
	};
};

/**
 * Performance Breakdown (Figma 135:9765) — INP (left) and CLS (right) session
 * counts broken down by dimension. Owns the shared items selector plus each
 * card's active dimension, and shapes the stacked-count rows + shared axis from
 * the real `core-web-vitals-inp` / `core-web-vitals-cls` endpoints.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const usePerformanceBreakdown = ( { period, isInitialized } ) => {
	const [ items, setItems ] = useState( '5' );
	const [ inpKey, setInpKey ] = useState( 'browser' );
	const [ clsKey, setClsKey ] = useState( 'url' );

	const { data: inpData, unavailable: inpDown } = useINPTabsApi( {
		period,
		items,
		type: inpKey,
		isInitialized,
	} );

	const { data: clsData, unavailable: clsDown } = useCLSTabsApi( {
		period,
		items,
		type: clsKey,
		isInitialized,
	} );

	return {
		items,
		setItems,
		itemsOptions: CWV_ITEMS_OPTIONS,
		inp: {
			unavailable: inpDown,
			tabs: INP_TABS,
			activeKey: inpKey,
			setKey: setInpKey,
			...buildCard( inpData, inpKey ),
		},
		cls: {
			unavailable: clsDown,
			tabs: CLS_TABS,
			activeKey: clsKey,
			setKey: setClsKey,
			...buildCard( clsData, clsKey ),
		},
	};
};
