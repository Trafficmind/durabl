import { __ } from 'lib/i18n';
import { getCountryName } from 'lib/countries';
import {
	browserLabel,
	clientKeyOf,
	deviceTypeLabel,
	operatingSystemLabel,
} from 'lib/mappings';
import { getReasonPhrase } from 'lib/httpStatus';
import {
	mitigationKeyOf,
	systemTypeLabel,
} from '../../../../../../lib/securityEventLabels';
import { TRAFFIC_ANALYTICS_SOURCES as SOURCES } from '../../../../constants';

// The All and Action sources' fixed series: their rows are not keyed by
// `source_action`, so their keys are the row fields themselves.
const OUTCOME_LABELS = {
	[ SOURCES.ALL ]: {
		total_pass: __( 'Passed' ),
		total_block: __( 'Blocked' ),
	},
	[ SOURCES.ACTION ]: {
		block: __( 'Blocked' ),
		challenge: __( 'Challenged' ),
	},
};

// The sources whose values have a vocabulary of their own.
const LABEL_BY_SOURCE = {
	[ SOURCES.SYSTEM_TYPE ]: systemTypeLabel,
	[ SOURCES.STATUS ]: getReasonPhrase,
	[ SOURCES.SOURCE_BROWSER ]: browserLabel,
	[ SOURCES.SOURCE_OPERATING_SYSTEM ]: operatingSystemLabel,
	[ SOURCES.SOURCE_DEVICE_TYPE ]: deviceTypeLabel,
};

// The client sources: their unknown values make one "Unknown" series.
const CLIENT_SOURCES = [
	SOURCES.SOURCE_BROWSER,
	SOURCES.SOURCE_OPERATING_SYSTEM,
	SOURCES.SOURCE_DEVICE_TYPE,
];

/**
 * The series a breakdown row adds to: its value, as a string (the report
 * gap-fills a status code as `200` and answers it as `'200'`, which must stay
 * one series). The Mitigation service source puts every type served without a
 * mitigation (the origin, the cache results) into one "Not Mitigated" series;
 * a client source (browser, operating system, device type) puts an empty value
 * and `unknown`/`others` in any case into one "Unknown" series
 * (`lib/mappings` → `clientKeyOf()`).
 *
 * @param {string} source the selected source
 * @param {*}      value  the row's `source_action`
 * @return {string} the series key, `''` for an empty value of another source
 */
export const seriesKeyOf = ( source, value ) => {
	if ( CLIENT_SOURCES.includes( source ) ) {
		return clientKeyOf( value );
	}
	const key = String( value ?? '' );
	return source === SOURCES.SYSTEM_TYPE ? mitigationKeyOf( key ) : key;
};

/**
 * What a series is called, by the source it belongs to: the All and Action
 * sources' outcomes, a country's name, a value of a source with a vocabulary
 * of its own (system types, status codes, clients), and any other value (a
 * host, path, address, protocol) as it is. An empty value is "Unknown".
 *
 * @param {string} source the selected source
 * @param {string} key    the series key (`seriesKeyOf()`, or a fixed series)
 * @return {string} the label
 */
export const seriesLabelOf = ( source, key ) => {
	const outcome = OUTCOME_LABELS[ source ]?.[ key ];
	if ( outcome ) {
		return outcome;
	}
	const label = LABEL_BY_SOURCE[ source ];
	if ( label ) {
		return label( key );
	}
	if ( ! key ) {
		return __( 'Unknown' );
	}
	if ( source === SOURCES.COUNTRY_CODE && /^[A-Za-z]{2}$/.test( key ) ) {
		return getCountryName( key );
	}
	return key;
};
