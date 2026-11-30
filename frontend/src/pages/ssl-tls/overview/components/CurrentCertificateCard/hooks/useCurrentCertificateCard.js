import { __, _n, formatDate, sprintf, toUtcDate } from 'lib/i18n';
import { useSslLabsQuery } from '../../../../hooks/useSslLabsApi';

const DAY_MONTH_YEAR = { day: 'numeric', month: 'short', year: 'numeric' };
const DAY_MS = 24 * 60 * 60 * 1000;
const EXPIRING_SOON_DAYS = 14;
const HOSTS_SHOWN = 3;

const timeOf = ( value ) => {
	if ( ! value ) {
		return null;
	}
	const time = toUtcDate( value ).getTime();

	return Number.isNaN( time ) ? null : time;
};

const daysUntil = ( value ) => {
	const time = timeOf( value );

	return null === time ? null : Math.ceil( ( time - Date.now() ) / DAY_MS );
};

const dateOf = ( value, options ) =>
	null === timeOf( value ) ? '' : formatDate( value, options );

// "SHA256withRSA" as the design's "SHA-256".
const signatureLabel = ( algorithm ) => {
	const match = /sha-?(\d{3})/i.exec( algorithm ?? '' );

	return match ? `SHA-${ match[ 1 ] }` : algorithm || '—';
};

// The first few names on the certificate, the rest as a count.
const hostsLabel = ( names = [] ) => {
	if ( names.length <= HOSTS_SHOWN ) {
		return names.join( ', ' );
	}
	const rest = names.length - HOSTS_SHOWN;

	return sprintf(
		/* translators: 1: comma-separated hostnames, 2: how many further hosts there are */
		_n( '%1$s and %2$d more', '%1$s and %2$d more', rest ),
		names.slice( 0, HOSTS_SHOWN ).join( ', ' ),
		rest
	);
};

// The share of the certificate's lifetime still ahead of it, 0–100.
const remainingPercent = ( validFrom, expiresAt ) => {
	const from = timeOf( validFrom );
	const to = timeOf( expiresAt );
	if ( null === from || null === to || to <= from ) {
		return null;
	}

	const percent = ( ( to - Date.now() ) / ( to - from ) ) * 100;

	return Math.min( 100, Math.max( 0, percent ) );
};

const STATUS_PILL = {
	valid: __( 'Valid' ),
	invalid: __( 'Invalid' ),
};

// SSL Labs reports the validation level only as EV or not; OV/DV come from the
// certificate's own policy, and an empty value means neither could be read.
const VALIDATION_LABELS = {
	EV: __( 'Extended (EV)' ),
	OV: __( 'Organization (OV)' ),
	DV: __( 'Domain (DV)' ),
};

// Before the first report: the card's own fields, each a dash.
const NO_DETAILS = { validation: '—', key: '—', signature: '—' };

const certificateDetails = ( labsCert ) => ( {
	validation: VALIDATION_LABELS[ labsCert.validation ] ?? '—',
	key: labsCert.key_alg
		? `${ labsCert.key_alg } ${ labsCert.key_size }`
		: '—',
	signature: signatureLabel( labsCert.sig_alg ),
} );

// Valid while the chain is trusted, the certificate is not revoked and has not expired.
const statusOf = ( checks, expired ) =>
	true === checks?.trusted && false !== checks?.not_revoked && ! expired
		? 'valid'
		: 'invalid';

export const useCurrentCertificateCard = () => {
	const { data: labs, isLoading, isError } = useSslLabsQuery();

	const report = labs?.report ?? null;
	const cert = report?.certificate ?? null;
	const remainingDays = daysUntil( cert?.not_after );
	const expired = null !== remainingDays && remainingDays < 0;
	const expires = dateOf( cert?.not_after, DAY_MONTH_YEAR );
	const status = cert ? statusOf( report.checks, expired ) : null;

	return {
		cert,
		isLoading,
		unavailable: isError,
		// Only a read with nothing to show yet swaps the fields for a message;
		// a settled read with no report keeps them, each a dash.
		showsNoData: ! cert && ( isLoading || isError ),
		statusKey: status,
		statusLabel: status ? STATUS_PILL[ status ] : '',
		issuer: cert?.issuer || '—',
		hosts: hostsLabel( cert?.alt_names ),
		remainingDays,
		expired,
		expiringSoon:
			null !== remainingDays && remainingDays <= EXPIRING_SOON_DAYS,
		remainingLabel:
			null !== remainingDays && remainingDays >= 0
				? sprintf(
						/* translators: %d: number of days */
						_n( '%d day left', '%d days left', remainingDays ),
						remainingDays
				  )
				: '—',
		validityLabel: expires
			? sprintf(
					/* translators: %s: expiry date */
					__( 'Expires %s' ),
					expires
			  )
			: '',
		remainingPercent: remainingPercent( cert?.not_before, cert?.not_after ),
		details: cert ? certificateDetails( cert ) : NO_DETAILS,
	};
};
