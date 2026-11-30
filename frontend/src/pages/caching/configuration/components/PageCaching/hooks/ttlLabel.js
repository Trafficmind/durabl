import { _n } from 'lib/i18n';

const UNITS = [
	{ seconds: 86400, label: ( count ) => _n( 'day', 'days', count ) },
	{ seconds: 3600, label: ( count ) => _n( 'hour', 'hours', count ) },
	{ seconds: 60, label: ( count ) => _n( 'minute', 'minutes', count ) },
	{ seconds: 1, label: ( count ) => _n( 'second', 'seconds', count ) },
];

export const ttlLabel = ( seconds ) => {
	const value = Number( seconds ) || 0;
	if ( value <= 0 ) {
		return '';
	}
	const unit = UNITS.find( ( candidate ) => value % candidate.seconds === 0 );
	const count = value / unit.seconds;
	return `${ count } ${ unit.label( count ) }`;
};
