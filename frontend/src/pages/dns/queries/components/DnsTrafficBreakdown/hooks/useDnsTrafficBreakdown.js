import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/format';

const TOP_N = 2;

const toItems = ( rawData ) =>
	( Array.isArray( rawData ) ? rawData : [] ).map( ( item ) => {
		const nameKey = Object.keys( item ).find(
			( key ) =>
				typeof item[ key ] === 'string' &&
				! [ 'count', 'value', 'period', 'total' ].includes( key )
		);
		return {
			name: nameKey ? item[ nameKey ] : 'Unknown', // data value, not UI text
			value: Number( item.count ?? item.value ?? 0 ),
		};
	} );

export const buildSection = ( key, label, rawItems ) => {
	const items = toItems( rawItems );
	const total = items.reduce( ( sum, item ) => sum + item.value, 0 );
	// `RankedBarList` rows; it draws each bar against the largest entry, which
	// the sort puts first.
	const top = [ ...items ]
		.sort( ( a, b ) => b.value - a.value )
		.slice( 0, TOP_N )
		.map( ( item ) => ( {
			label: item.name,
			value: item.value,
			valueText: formatNumberShort( item.value ),
		} ) );

	return { key, label, total: formatNumberShort( total ), items: top };
};

/**
 * Shapes the three DNS "Traffic Breakdown" categories — transport protocol,
 * IP version and response code — into KPI-card sections (total + top entries).
 * Reads the live `/dns/analytics` fields
 *
 * @param {Object} root0
 * @param {Array}  root0.transportProtocol `analyticsData.transport_protocol`
 * @param {Array}  root0.ipVersion         `analyticsData.ip_version_counts`
 * @param {Array}  root0.responseCode      `analyticsData.response_code`
 */
export const useDnsTrafficBreakdown = ( {
	transportProtocol = [],
	ipVersion = [],
	responseCode = [],
} ) =>
	useMemo( () => {
		const source = {
			transport_protocol: transportProtocol,
			ip_version: ipVersion,
			response_code: responseCode,
		};

		return [
			buildSection(
				'transport',
				__( 'Transport protocol' ),
				source.transport_protocol
			),
			buildSection( 'ip', __( 'IP version' ), source.ip_version ),
			buildSection(
				'response',
				__( 'Response code' ),
				source.response_code
			),
		];
	}, [ transportProtocol, ipVersion, responseCode ] );
