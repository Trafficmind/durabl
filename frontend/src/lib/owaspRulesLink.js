export const OWASP_GROUP_PARAM = 'owasp_group';
export const OWASP_RULES_ANCHOR = 'owasp-rules';

const OPEN_GROUP_EVENT = 'durabl:open-owasp-group';
const GROUP_CHANGE_EVENT = 'durabl:owasp-group-change';

let activeGroup = null;

export const owaspRulesUrl = ( wafUrl, groupId ) => {
	const separator = wafUrl.includes( '?' ) ? '&' : '?';
	const group =
		groupId === null || groupId === undefined || '' === groupId
			? ''
			: `&${ OWASP_GROUP_PARAM }=${ encodeURIComponent( groupId ) }`;
	return `${ wafUrl }${ separator }subpage=waf-rules${ group }#${ OWASP_RULES_ANCHOR }`;
};

export const owaspGroupFromUrl = ( search = window.location.search ) =>
	new URLSearchParams( search ).get( OWASP_GROUP_PARAM ) || null;

export const dropOwaspGroupFromUrl = () => {
	const url = new URL( window.location.href );
	if ( ! url.searchParams.has( OWASP_GROUP_PARAM ) ) {
		return;
	}
	url.searchParams.delete( OWASP_GROUP_PARAM );
	window.history.replaceState(
		window.history.state,
		'',
		url.pathname + url.search + url.hash
	);
};

export const dropOwaspRulesAnchor = () => {
	if ( window.location.hash !== `#${ OWASP_RULES_ANCHOR }` ) {
		return;
	}
	window.history.replaceState(
		window.history.state,
		'',
		window.location.pathname + window.location.search
	);
};

const isCurrentPage = ( target ) => {
	const here = new URL( window.location.href );
	return (
		target.pathname === here.pathname &&
		target.searchParams.get( 'page' ) === here.searchParams.get( 'page' )
	);
};

export const openOwaspGroup = ( wafUrl, groupId ) => {
	const href = owaspRulesUrl( wafUrl, groupId );
	const target = new URL( href, window.location.href );
	if ( ! isCurrentPage( target ) ) {
		window.location.assign( href );
		return;
	}
	window.history.replaceState(
		window.history.state,
		'',
		target.pathname + target.search + target.hash
	);
	window.dispatchEvent(
		new window.CustomEvent( OPEN_GROUP_EVENT, {
			detail: { groupId: groupId ?? null },
		} )
	);
};

export const onOwaspGroupRequest = ( listener ) => {
	const handle = ( event ) => listener( event.detail.groupId );
	window.addEventListener( OPEN_GROUP_EVENT, handle );
	return () => window.removeEventListener( OPEN_GROUP_EVENT, handle );
};

export const currentOwaspGroup = () => activeGroup;

export const announceOwaspGroup = ( groupId ) => {
	const next =
		groupId === null || groupId === undefined ? null : String( groupId );
	if ( next === activeGroup ) {
		return;
	}
	activeGroup = next;
	window.dispatchEvent(
		new window.CustomEvent( GROUP_CHANGE_EVENT, {
			detail: { groupId: next },
		} )
	);
};

export const onOwaspGroupChange = ( listener ) => {
	const handle = ( event ) => listener( event.detail.groupId );
	window.addEventListener( GROUP_CHANGE_EVENT, handle );
	return () => window.removeEventListener( GROUP_CHANGE_EVENT, handle );
};
