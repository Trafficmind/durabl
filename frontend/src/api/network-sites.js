import { http } from './http';

const R = '/network-sites';

// One page of the network's blogs: hosts from this install's own `wp_blogs`,
// DNS statuses from the panel's registry, joined server-side by `blog_id`.
export const getNetworkSites = ( { page = 1, perPage = 10 } = {} ) =>
	http.get( R, { page, per_page: perPage } );

export const getNetworkSitesSettings = () => http.get( `${ R }/settings` );
