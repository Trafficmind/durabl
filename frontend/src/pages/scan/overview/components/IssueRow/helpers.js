export const isUrl = ( v ) =>
	typeof v === 'string' && /^https?:\/\//i.test( v );
