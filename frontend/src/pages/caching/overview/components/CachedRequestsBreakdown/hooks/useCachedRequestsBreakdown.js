import { useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatBytes, formatNumberShort } from 'lib/utils';
import { clientKeyOf, deviceTypeLabel } from 'lib/mappings';
import { getCountryName } from 'lib/countries';
import { getReasonPhrase } from 'lib/httpStatus';
import { useCachePerformanceQuery } from '../../../hooks/useCacheOverviewApi';
import { dataAnswered, dataUnavailable } from '../../../hooks/dataUnavailable';
import { shortContentType } from '../../../contentTypes';

const asIs = ( raw ) => raw || __( 'Unknown' );

// Two toggle groups, three breakdown columns each. `dataKey` indexes the
// performance payload; `format` renders each row label; `keyOf`, where set,
// is the key the column's rows are summed under (the device type is a client
// dimension, so its unknown values are one "Unknown" row: `clientKeyOf()`).
const GROUPS = {
	contentStructure: {
		label: __( 'Content & Structure' ),
		columns: [
			{
				title: __( 'Content types' ),
				dataKey: 'content_type',
				format: ( raw ) => shortContentType( raw ),
			},
			{ title: __( 'Paths' ), dataKey: 'path', format: asIs },
			{ title: __( 'Hosts' ), dataKey: 'host', format: asIs },
		],
	},
	trafficDelivery: {
		label: __( 'Traffic & Delivery' ),
		columns: [
			{
				title: __( 'Countries' ),
				dataKey: 'country',
				format: ( raw ) => getCountryName( raw ) || asIs( raw ),
				iconType: 'flag',
			},
			{
				title: __( 'Source device types' ),
				dataKey: 'device_type',
				format: deviceTypeLabel,
				keyOf: clientKeyOf,
			},
			{
				title: __( 'Edge status codes' ),
				dataKey: 'edge_status',
				format: getReasonPhrase,
				iconType: 'status',
			},
		],
	},
};

const ITEMS_OPTIONS = [ 5, 10, 15, 20 ].map( ( n ) => ( {
	value: n,
	label: `${ __( 'Show' ) } ${ n }`,
} ) );

const asKey = ( label ) => label ?? '';

const topItems = (
	rows,
	format,
	limit,
	metric,
	formatValue,
	keyOf = asKey
) => {
	const counts = {};
	( rows || [] ).forEach( ( item ) => {
		const key = keyOf( item.label );
		counts[ key ] = ( counts[ key ] || 0 ) + ( item[ metric ] || 0 );
	} );
	return Object.entries( counts )
		.sort( ( a, b ) => b[ 1 ] - a[ 1 ] )
		.slice( 0, limit )
		.map( ( [ label, value ], i ) => ( {
			key: `${ label }-${ i }`,
			raw: label,
			label: format( label ),
			value,
			valueText: formatValue( value ),
		} ) );
};

export const useCachedRequestsBreakdown = ( period, viewMode = 'requests' ) => {
	const [ group, setGroup ] = useState( 'contentStructure' );
	const [ items, setItems ] = useState( 5 );
	const query = useCachePerformanceQuery( { period } );
	const payload = query.data?.data;

	const columns = useMemo( () => {
		const isTransfer = viewMode === 'transfer';
		const metric = isTransfer ? 'size' : 'count';
		const formatValue = isTransfer ? formatBytes : formatNumberShort;
		return GROUPS[ group ].columns.map( ( col ) => ( {
			title: col.title,
			iconType: col.iconType,
			items: topItems(
				payload?.[ col.dataKey ],
				col.format,
				items,
				metric,
				formatValue,
				col.keyOf
			),
		} ) );
	}, [ payload, group, items, viewMode ] );

	return {
		unavailable: dataUnavailable( query ),
		group,
		setGroup,
		groupOptions: Object.entries( GROUPS ).map( ( [ key, cfg ] ) => ( {
			key,
			label: cfg.label,
		} ) ),
		items,
		setItems,
		itemsOptions: ITEMS_OPTIONS,
		columns,
		hasData: dataAnswered( query ),
		isLoading: query.isLoading,
	};
};
