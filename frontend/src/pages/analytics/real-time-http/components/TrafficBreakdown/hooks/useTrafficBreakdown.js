import { useState, useMemo } from '@wordpress/element';
import { token } from 'lib/colors';
import { __ } from 'lib/i18n';
import { getCountryName } from 'lib/countries';
import {
	browserLabel,
	cacheStatusLabel,
	deviceTypeLabel,
	groupClientRows,
	operatingSystemLabel,
} from 'lib/mappings';
import { getReasonPhrase } from 'lib/httpStatus';
import { METRIC_CONFIG, TRAFFIC_METRICS } from '../../../../constants';
import { useVolumeBySourceApi } from '../../../hooks/useRealTimeHttpApi';

// Dimension group → the volume-by-source keys shown in that group, in order.
// cache_status / data_center are edge-only (populated when a domain is bound;
// empty on the local request-log fallback). source_asn is populated either way:
// by the edge when bound, otherwise from the `asn` column the request path
// stamps on every logged request.
const CATEGORY_SOURCES = {
	network: [ 'country', 'data_center', 'host' ],
	requests: [ 'http_version', 'edge_status_code', 'cache_status' ],
	visitors: [ 'source_browser', 'source_os', 'source_device_type' ],
	traffic: [ 'path', 'referer_host', 'source_ip' ],
	metadata: [ 'x_requested_with', 'source_asn' ],
};

// First select: the dimension group.
const CATEGORY_OPTIONS = [
	{ value: 'network', label: __( 'Network' ) },
	{ value: 'requests', label: __( 'Requests' ) },
	{ value: 'visitors', label: __( 'Visitors' ) },
	{ value: 'traffic', label: __( 'Traffic' ) },
	{ value: 'metadata', label: __( 'Request Metadata' ) },
];

// Second select: how many rows each card shows (API caps at top 15).
const ITEMS_OPTIONS = [
	{ value: 5, label: __( 'Show 5' ) },
	{ value: 10, label: __( 'Show 10' ) },
	{ value: 15, label: __( 'Show 15' ) },
];

// Card heading per source key.
const SOURCE_TITLES = {
	country: __( 'Countries' ),
	data_center: __( 'Data centers' ),
	host: __( 'Hosts' ),
	http_version: __( 'HTTP versions' ),
	edge_status_code: __( 'Edge status codes' ),
	cache_status: __( 'Cache statuses' ),
	source_browser: __( 'Source browsers' ),
	source_os: __( 'Source operating systems' ),
	source_device_type: __( 'Source device types' ),
	path: __( 'Paths' ),
	referer_host: __( 'Referers' ),
	source_ip: __( 'Source IPs' ),
	x_requested_with: __( 'X-Requested-With headers' ),
	source_asn: __( 'Source ASNs' ),
};

// Status-dot colours: 1xx–3xx success, 4xx client error, 5xx server error.
const GREEN = token( 'bg-success' );
const ORANGE = token( 'bg-caution' );
const RED = token( 'bg-critical' );

const statusDotColor = ( code ) => {
	const n = parseInt( code, 10 );
	if ( ! Number.isFinite( n ) ) {
		return ORANGE;
	}
	if ( n >= 500 ) {
		return RED;
	}
	if ( n >= 400 ) {
		return ORANGE;
	}
	return GREEN;
};

// Backend labels arrive as raw tokens (`chrome`, `macos`, `desktop`, `401`,
// `cache_hit`, …); each dimension names them by its own vocabulary. Literal
// dimensions (paths, IPs, hosts…) are shown as they are.
const LABEL_BY_SOURCE = {
	edge_status_code: getReasonPhrase,
	source_browser: browserLabel,
	source_os: operatingSystemLabel,
	source_device_type: deviceTypeLabel,
	cache_status: cacheStatusLabel,
};

// The client dimensions: their unknown values (empty, `unknown`, `others` in
// any case) are summed into one "Unknown" row (`lib/mappings` →
// `clientKeyOf()`), so a card never lists two rows with the same label.
const CLIENT_SOURCES = [ 'source_browser', 'source_os', 'source_device_type' ];

const mergedRows = ( source, rows ) =>
	CLIENT_SOURCES.includes( source )
		? groupClientRows( rows, ( row ) => row.label ).map(
				( { key, rows: group } ) => ( {
					label: key,
					total: group.reduce(
						( sum, row ) => sum + ( row.total ?? 0 ),
						0
					),
				} )
		  )
		: rows;

// Shape one API row ({ label, total }) into a BreakdownCard item, adding the
// per-dimension icon descriptor the component renders (flag / status dot /
// browser logo).
const decorate = ( source, row ) => {
	const value = row.total ?? 0;
	const raw = row.label ?? '';

	if ( source === 'country' ) {
		return {
			value,
			label: getCountryName( raw ) || raw,
			flagCode: raw,
		};
	}
	if ( source === 'edge_status_code' ) {
		return {
			value,
			label: LABEL_BY_SOURCE[ source ]( raw ),
			dotColor: statusDotColor( raw ),
		};
	}
	if ( source === 'source_browser' ) {
		return {
			value,
			label: LABEL_BY_SOURCE[ source ]( raw ),
			browser: true,
			iconKey: String( raw ).toLowerCase(),
		};
	}
	if (
		source === 'source_os' ||
		source === 'source_device_type' ||
		source === 'cache_status'
	) {
		return { value, label: LABEL_BY_SOURCE[ source ]( raw ) };
	}
	// ASN rows carry the bare number as the label and the owning organization
	// beside it; the number alone identifies nothing to a reader. `0` is the
	// edge's "not resolved" value.
	if ( source === 'source_asn' ) {
		if ( raw === '' || raw === '0' ) {
			return { value, label: __( 'Unknown' ) };
		}
		return {
			value,
			label: row.organization
				? `AS${ raw } · ${ row.organization }`
				: `AS${ raw }`,
		};
	}
	return { value, label: raw };
};

/**
 * Traffic Breakdown view-model. Groups the volume-by-source dimensions into the
 * five selectable categories and shapes the top-N rows per card.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  root0.metric
 * @param {boolean} root0.isInitialized
 */
export const useTrafficBreakdown = ( {
	period,
	metric = TRAFFIC_METRICS.REQUESTS,
	isInitialized,
} ) => {
	const [ category, setCategory ] = useState( 'network' );
	const [ itemsCount, setItemsCount ] = useState( 5 );

	const { data, unavailable, hasData } = useVolumeBySourceApi( {
		period,
		metric,
		isInitialized,
	} );
	const metricConfig =
		METRIC_CONFIG[ metric ] ?? METRIC_CONFIG[ TRAFFIC_METRICS.REQUESTS ];

	const cards = useMemo(
		() =>
			( CATEGORY_SOURCES[ category ] ?? [] ).map( ( source ) => {
				const rows = Array.isArray( data[ source ] )
					? data[ source ]
					: [];
				const items = [ ...mergedRows( source, rows ) ]
					.sort( ( a, b ) => ( b.total ?? 0 ) - ( a.total ?? 0 ) )
					.slice( 0, itemsCount )
					.map( ( row ) => {
						const item = decorate( source, row );
						return {
							...item,
							valueText: metricConfig.formatDisplayValue(
								item.value
							),
						};
					} );

				return {
					key: source,
					title: SOURCE_TITLES[ source ] ?? source,
					items,
				};
			} ),
		[ data, category, itemsCount, metricConfig ]
	);

	return {
		unavailable,
		category,
		setCategory,
		categoryOptions: CATEGORY_OPTIONS,
		itemsCount,
		setItemsCount,
		itemsOptions: ITEMS_OPTIONS,
		title:
			metricConfig.breakdownTitle ??
			METRIC_CONFIG[ TRAFFIC_METRICS.REQUESTS ].breakdownTitle,
		cards,
		// From the answer, never from the chosen slice: a slice with no rows must
		// not hide the control that picked it (PageCard `hasData`).
		hasData,
	};
};
