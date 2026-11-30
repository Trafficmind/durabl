import { __ } from 'lib/i18n';
import { Badge, BadgeTones } from 'components/Badge';
import { getReasonPhrase } from 'lib/httpStatus';

/**
 * The robots.txt availability of a crawler's last fetch. The model: no fetch
 * yet (empty or `no_data`) is "No Data"; `trafficmind_managed` is "Trafficmind
 * Managed"; an HTTP status code reads as every surface names one
 * (`lib/httpStatus` → `getReasonPhrase()`, `301 Moved Permanently`,
 * `445 Client Error`), its tone by its class — 2xx success, 3xx accent, 4xx
 * caution, anything else critical.
 *
 * @param {Object}        props
 * @param {string|number} props.status the fetch's status
 */
const StatusBadge = ( { status } ) => {
	if ( ! status || status === 'no_data' ) {
		return <Badge tone={ BadgeTones.SILVER }>{ __( 'No Data' ) }</Badge>;
	}

	if ( status === 'trafficmind_managed' ) {
		return (
			<Badge tone={ BadgeTones.ACCENT }>
				{ __( 'Trafficmind Managed' ) }
			</Badge>
		);
	}

	const code = parseInt( status, 10 );

	let tone;
	switch ( Math.floor( code / 100 ) ) {
		case 2:
			tone = BadgeTones.SUCCESS;
			break;
		case 3:
			tone = BadgeTones.ACCENT;
			break;
		case 4:
			tone = BadgeTones.CAUTION;
			break;
		default:
			tone = BadgeTones.CRITICAL;
	}

	return <Badge tone={ tone }>{ getReasonPhrase( status ) }</Badge>;
};

export default StatusBadge;
