import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { formatBytes } from 'lib/format';
import { useConnectionTestMutation } from '../../../hooks/useSiteInformationApi';
import { utcStamp } from '../../../siteInfo';

const TRANSPORTS = [
	{ value: 'auto', label: __( 'Automatic' ) },
	{ value: 'curl', label: __( 'cURL' ) },
	{ value: 'streams', label: __( 'PHP sockets' ) },
];

const TRANSPORT_NAME = {
	curl: __( 'cURL' ),
	streams: __( 'PHP sockets' ),
};

const RESULT_TITLE = {
	ok: __( 'Connected' ),
	unexpected: __( 'Connected, but the request failed' ),
	failed: __( 'Durabl could not connect to the configured service' ),
};

// `ok` is a 2xx; an answer outside it reached the server but not the expected route.
const resultState = ( result ) => {
	if ( result.ok ) {
		return 'ok';
	}
	return result.error !== undefined ? 'failed' : 'unexpected';
};

const duration = ( result ) =>
	sprintf(
		/* translators: %d: milliseconds. */
		__( '%d ms' ),
		result.duration_ms
	);

// The answer's facts on one line: the status, the time, the size, the TLS
// version; a request that never got an answer has its error and time alone.
const resultFacts = ( result ) => {
	if ( result.error !== undefined ) {
		return [ result.error, duration( result ) ];
	}
	return [
		sprintf(
			/* translators: 1: HTTP status code, 2: its text, e.g. 200 OK. */
			__( 'HTTP %1$d %2$s' ),
			result.status,
			result.status_text
		),
		duration( result ),
		sprintf(
			/* translators: %s: a size, e.g. 4.2 KB. */
			__( '%s received' ),
			formatBytes( result.bytes )
		),
		// Plain HTTP, or a transport that keeps no log: no TLS version to name.
		...( result.tls ? [ result.tls ] : [] ),
	];
};

// Each sentence translated on its own (frontend CLAUDE.md → i18n).
const testedText = ( testedAt, transport ) => {
	const when = utcStamp( testedAt, { seconds: false } );
	const name = TRANSPORT_NAME[ transport ];
	const texts = {
		named: sprintf(
			/* translators: 1: a date and time, 2: a transport, e.g. cURL. */
			__( 'Tested %1$s using %2$s' ),
			when,
			name ?? ''
		),
		plain: sprintf(
			/* translators: %s: a date and time. */
			__( 'Tested %s' ),
			when
		),
	};
	return texts[ name ? 'named' : 'plain' ];
};

/**
 * Business hook for the outbound request test: the target and transport
 * choices, the request and its result line.
 *
 * @param {Array<{key: string, url: string}>} targets the addresses the server offers
 */
export const useOutboundTest = ( targets ) => {
	const tester = useConnectionTestMutation();
	// Null until the user picks one: the first address the server offers.
	const [ chosenTarget, setTarget ] = useState( null );
	const [ transport, setTransport ] = useState( 'auto' );
	const [ testedAt, setTestedAt ] = useState( null );

	const options = targets.map( ( option ) => ( {
		value: option.key,
		label: option.url,
	} ) );
	const target = chosenTarget ?? options[ 0 ]?.value ?? null;
	const result = tester.data;

	return {
		targets: options,
		target,
		setTarget,
		transports: TRANSPORTS,
		transport,
		setTransport,
		testing: tester.isPending,
		handleTest: () =>
			target &&
			tester.mutate(
				{ target, transport },
				{ onSuccess: () => setTestedAt( new Date().toISOString() ) }
			),
		result: result && {
			ok: result.ok,
			title: RESULT_TITLE[ resultState( result ) ],
			facts: resultFacts( result ).join( ' · ' ),
			tested: testedAt
				? testedText( testedAt, result.transport_used )
				: null,
		},
	};
};
