import { __, sprintf } from 'lib/i18n';

/** How many hosts a notice names before it stops listing them. */
const LISTED_HOSTS = 3;

/**
 * The hosts of one notice as a readable list — bounded, because Origin
 * protection's warning about the network's hosts not served through Trafficmind
 * must not put a hundred names in one sentence.
 *
 * @param {string[]} hosts
 * @return {string} e.g. `a.example.com, b.example.com and 4 more`
 */
export const listHosts = ( hosts ) => {
	const names = ( Array.isArray( hosts ) ? hosts : [] ).map( String );

	if ( names.length <= LISTED_HOSTS ) {
		return names.join( ', ' );
	}

	return sprintf(
		/* translators: 1: comma-separated hostnames, 2: how many further hosts there are */
		__( '%1$s and %2$d more' ),
		names.slice( 0, LISTED_HOSTS ).join( ', ' ),
		names.length - LISTED_HOSTS
	);
};
