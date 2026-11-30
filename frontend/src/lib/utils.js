import { valueLabel } from 'lib/mappings';
import { __ } from 'lib/i18n';

// Re-export domain utilities so existing `lib/utils` imports keep working.
// Prefer importing directly from the domain module in new code.
export * from './format';
export * from './colors';
export * from './dates';

//===============================
// Breakpoints
//===============================
export const breakpoints = {
	xs: 0,
	sm: 576,
	md: 768,
	lg: 992,
	xl: 1200,
	xxl: 1540,
};

//===============================
// DNS
//===============================
export const dnsProxyRecordTypes = [ 'A', 'CNAME' ];

// Nameservers ship as `{ id, name, group }` objects; legacy mock data used
// bare strings. Accept either shape.
export function getNameserverName( ns ) {
	return typeof ns === 'string' ? ns : ns?.name ?? '';
}

// The label of a value a generic chart or list reads without knowing its
// dimension (`lib/mappings` → `valueLabel`, whose doc comment holds the
// model): a mapped key's label, a status code's phrase, free text as it is.
export function getNameFromMapping( name ) {
	if ( ! name && name !== 0 ) {
		return __( 'Unknown' );
	}

	return valueLabel( name );
}
