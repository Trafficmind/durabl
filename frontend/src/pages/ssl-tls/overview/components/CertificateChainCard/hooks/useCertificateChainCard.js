import { useState } from '@wordpress/element';
import { __, formatDate } from 'lib/i18n';
import { useSslLabsQuery } from '../../../../hooks/useSslLabsApi';
import { splitChain } from '../../../sslHealth';

export const ChainRole = {
	LEAF: 'leaf',
	INTERMEDIATE: 'intermediate',
	ROOT: 'root',
};

const DATE_FORMAT = { day: 'numeric', month: 'short', year: 'numeric' };

const ROLE_LABELS = {
	[ ChainRole.LEAF ]: __( 'Your certificate' ),
	[ ChainRole.INTERMEDIATE ]: __( 'Intermediate' ),
	[ ChainRole.ROOT ]: __( 'Root' ),
};

const roleOf = ( cert, index ) =>
	( 0 === index && ChainRole.LEAF ) ||
	( cert.self_signed && ChainRole.ROOT ) ||
	ChainRole.INTERMEDIATE;

// The second line under the subject and its role (Figma 10696:235618):
// "RSA 2048 · SHA256withRSA" for the leaf, the issuer in place of the signature
// algorithm for the rest.
const metaOf = ( cert, role ) =>
	[
		cert.key_alg && `${ cert.key_alg } ${ cert.key_size }`,
		ChainRole.LEAF === role ? cert.sig_alg : cert.issuer,
	]
		.filter( Boolean )
		.join( ' · ' );

// Before the first report: the chain's three tiles, each subject a dash and no
// second line.
const NO_CHAIN = [ ChainRole.LEAF, ChainRole.INTERMEDIATE, ChainRole.ROOT ].map(
	( role ) => ( {
		id: role,
		role,
		roleLabel: ROLE_LABELS[ role ],
		subject: '—',
		meta: '',
		expires: '',
	} )
);

export const useCertificateChainCard = () => {
	const { data, isLoading, isError } = useSslLabsQuery();
	const [ expanded, setExpanded ] = useState( false );
	const report = data?.report;

	const reported = ( report?.chain ?? [] ).map( ( cert, index ) => {
		const role = roleOf( cert, index );

		return {
			id: `${ index }-${ cert.subject }`,
			role,
			roleLabel: ROLE_LABELS[ role ],
			subject: cert.subject,
			meta: metaOf( cert, role ),
			expires: cert.not_after
				? formatDate( cert.not_after, DATE_FORMAT )
				: '',
		};
	} );
	const chain = report ? reported : NO_CHAIN;

	const { head, hidden, tail } = splitChain( chain, expanded );

	return {
		hasReport: Boolean( report ),
		// A failed read with no report to fall back on; one with a report keeps
		// showing it.
		unavailable: isError && ! report,
		isLoading,
		// The first read in flight is not "never checked": the box waits, as
		// Current certificate's does, rather than drawing the empty chain.
		showsNoData: ! report && ( isLoading || isError ),
		chainOk: false !== report?.chain_ok,
		head,
		hiddenCount: hidden.length,
		tail,
		showFullChain: () => setExpanded( true ),
	};
};
