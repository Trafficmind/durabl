import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { formatTimeOfDay } from 'lib/dates';
import { canManageNetwork } from 'lib/networkScope';
import { useBlockIpMutation } from '../../../hooks/useBlockIpApi';
import { useWhoisLookupMutation } from './useWhoisLookupApi';
import {
	normalizeWhoisQuery,
	whoisQueryKind,
	whoisValueText,
} from '../whoisQuery';

// The six fields the panel shows for each kind of record, in the board's
// order (Tools design, Whois Lookup). A field the record lacks is left out.
const FIELDS = {
	ip: [
		[ 'country', __( 'Country' ) ],
		[ 'asn', __( 'ASN' ) ],
		[ 'cidr', __( 'Network' ) ],
		[ 'reverse_dns', __( 'Reverse DNS' ) ],
		[ 'abuse_contact', __( 'Abuse contact' ) ],
		[ 'status', __( 'Status' ) ],
	],
	domain: [
		[ 'registrar', __( 'Registrar' ) ],
		[ 'name_servers', __( 'Name servers' ) ],
		[ 'registered', __( 'Registered' ) ],
		[ 'expires', __( 'Expires' ) ],
		[ 'dnssec', __( 'DNSSEC' ) ],
		[ 'status', __( 'Status' ) ],
	],
};

// The line under the holder. Looked up, never chosen by a ternary between two
// `__()` calls, which the minifier folds into one the extractor cannot read.
const META = {
	registry: ( registry, time ) =>
		sprintf(
			/* translators: 1: the registry that answered, 2: a time, e.g. "09:12". */
			__( '%1$s · checked %2$s' ),
			registry,
			time
		),
	time: ( time ) =>
		sprintf(
			/* translators: %s: a time, e.g. "09:12". */
			__( 'Checked %s' ),
			time
		),
};

// What names the holder above the fields: the organisation for an address,
// the registrant for a domain, falling back to the query itself.
const HOLDER_KEYS = [ 'organization', 'network_name', 'registrant' ];

/**
 * The record as the panel shows it.
 *
 * @param {Object} record the lookup's answer
 * @return {Object} `{ holder, meta, fields, raw }`
 */
const summarize = ( record ) => {
	const text = {};
	record.sections.forEach( ( section ) =>
		section.rows.forEach( ( row ) => {
			text[ row.key ] = whoisValueText( row.key, row.value );
		} )
	);
	const checked = formatTimeOfDay( record.checked_at );
	const holderKey = HOLDER_KEYS.find( ( key ) => text[ key ] );

	return {
		holder: holderKey ? text[ holderKey ] : record.query,
		meta: text.registry
			? META.registry( text.registry, checked )
			: META.time( checked ),
		fields: ( FIELDS[ record.kind ] ?? FIELDS.ip )
			.filter( ( [ key ] ) => text[ key ] )
			.map( ( [ key, label ] ) => ( {
				key,
				label,
				text: text[ key ],
			} ) ),
		raw: record.raw,
	};
};

/**
 * Business hook for the Whois Lookup panel: the query, its check, the record
 * the lookup returned — its holder, the registry and the six fields the panel
 * shows — and the things to do with it.
 *
 * @param {Object}   root0
 * @param {Function} root0.onShowInLiveTraffic `( ip ) => void`, opens Live
 *                                             Traffic filtered to the address
 */
export const useWhoisLookupPanel = ( { onShowInLiveTraffic } ) => {
	// A refused lookup focuses the field (a click on Look up leaves it).
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const [ value, setValue ] = useState( '' );
	const [ invalid, setInvalid ] = useState( false );
	// The server found the query unreadable (`whois_invalid_query`, e.g. `a:b`,
	// which passes the client's IPv6 test): the field turns red until edited,
	// and the shared error toast says why.
	const [ refused, setRefused ] = useState( false );
	const [ showRaw, setShowRaw ] = useState( false );
	const lookup = useWhoisLookupMutation();
	const block = useBlockIpMutation();
	const record = lookup.data ?? null;

	const handleSubmit = ( event ) => {
		event.preventDefault();
		const query = normalizeWhoisQuery( value );
		if ( ! whoisQueryKind( query ) ) {
			setInvalid( true );
			focusInvalid();
			return;
		}
		setInvalid( false );
		setRefused( false );
		setValue( query );
		lookup.mutate( query, {
			onError: ( error ) => {
				const unreadable = 'whois_invalid_query' === error?.code;
				setRefused( unreadable );
				if ( unreadable ) {
					focusInvalid();
				}
			},
		} );
	};

	const isIp = record?.kind === 'ip';

	return {
		formRef,
		value,
		setValue: ( next ) => {
			setValue( next );
			setInvalid( false );
			setRefused( false );
		},
		// The client's check failed: the field is red and says why.
		invalid,
		// The field is red: the client's check or the server's refused it.
		fieldInvalid: invalid || refused,
		looking: lookup.isPending,
		handleSubmit,
		record: record && summarize( record ),
		showRaw,
		toggleRaw: () => setShowRaw( ( shown ) => ! shown ),
		// Both act on an address; a domain record offers neither.
		canShowInLiveTraffic: isIp,
		handleShowInLiveTraffic: () => onShowInLiveTraffic( record.query ),
		// An access rule is the network's, as on Live Traffic.
		canBlockIp: isIp && canManageNetwork(),
		blocking: block.isPending,
		handleBlockIp: () => block.mutate( record.query ),
	};
};
