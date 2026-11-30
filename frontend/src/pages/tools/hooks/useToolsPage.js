import { useState } from '@wordpress/element';
import { useTabbedPage } from 'hooks/useTabbedPage';
import {
	CURRENT_DETECTION_ID,
	TABS,
	TAB_HEADERS,
	TAB_LABELS,
} from '../constants';

// The header's floating tools and their element ids live with the panels
// (`panels/panelKeys.js`), which name themselves by them.
export { PANELS, panelId } from '../panels/panelKeys';
import { PANELS } from '../panels/panelKeys';

// A `?subpage=` naming one of the former tool tabs opens its panel instead —
// the admin bar's "site is locked" item still links to `visitor-lockout`.
const PANEL_SUBPAGES = {
	[ TABS.WHOIS_LOOKUP ]: PANELS.WHOIS,
	[ TABS.PASSWORD_TOOL ]: PANELS.PASSWORD,
	[ TABS.VISITOR_LOCKOUT ]: PANELS.MAINTENANCE,
};

// What brings a panel above every open one: each `raised` is handed out once,
// so the values stay distinct.
const nextRaised = ( panels ) =>
	Math.max( -1, ...panels.map( ( p ) => p.raised ) ) + 1;

// The Client IP landing (`openClientIpSettings`) is spent once Settings has
// opened on it: every later tab change drops it, or Settings would land on
// Detected IP again the next time it mounts.
const dropClientIpLanding = () => {
	if ( `#${ CURRENT_DETECTION_ID }` === window.location.hash ) {
		window.history.replaceState(
			window.history.state,
			'',
			window.location.pathname + window.location.search
		);
	}
};

// The Settings card that edits the maintenance page.
const MAINTENANCE_PAGE_ID = 'maintenance-page';

// The design's order (Tools-Settings board). Whois Lookup, Password Tool and
// Visitor Lockout left the tab bar for the header's buttons, each of which
// opens a floating panel; IP Detection is a card of Settings (`TAB_ALIASES`).
const TAB_ORDER = [
	TABS.SETTINGS,
	TABS.LIVE_TRAFFIC,
	TABS.AUDIT_LOG,
	TABS.SITE_INFORMATION,
	TABS.DATABASE,
	TABS.IMPORT_EXPORT,
];

/**
 * Business hook for the Tools page: which tabs this screen offers, the active
 * one and its header, and the hand-offs between tabs.
 */
export const useToolsPage = () => {
	// The page is registered in the network admin only (and on single-site), so it
	// offers every tab; a subsite has no Tools page at all — its Live Traffic rows
	// carry request URIs and match evidence, and every route behind the other tabs
	// is network-scoped too.
	const tabs = TAB_ORDER;
	// A `?subpage=` naming a tab this page does not have falls back to the first
	// one, Settings, which holds the All traffic tile the Dashboard checklist's
	// `#all-traffic` link (no subpage) lands on.
	const { activeTab, setActiveTab } = useTabbedPage( tabs );
	// Filters Live Traffic opens with when another tool sends the operator there
	// (Whois Lookup's "Show in Live Traffic"); `liveTrafficKey` remounts it with
	// them even while it is the open tab.
	const [ liveTrafficFilters, setLiveTrafficFilters ] = useState( null );
	const [ liveTrafficKey, setLiveTrafficKey ] = useState( 0 );

	// The open panels in the order they were opened, each with how many were
	// open before it (where it first appears) and `raised`, which grows each
	// time it is brought to the front. They are rendered in this stable order
	// and stacked by `raised` alone: moving a panel's node in the DOM would blur
	// the element focused inside it.
	const [ panels, setPanels ] = useState( () => {
		const subpage = new URLSearchParams( window.location.search ).get(
			'subpage'
		);
		const key = PANEL_SUBPAGES[ subpage ];
		return key ? [ { key, order: 0, raised: 0 } ] : [];
	} );

	const closePanel = ( key ) =>
		setPanels( ( prev ) => prev.filter( ( p ) => p.key !== key ) );
	const focusPanel = ( key ) =>
		setPanels( ( prev ) => {
			const panel = prev.find( ( p ) => p.key === key );
			return ! panel || panel.raised === nextRaised( prev ) - 1
				? prev
				: prev.map( ( p ) =>
						p === panel ? { ...p, raised: nextRaised( prev ) } : p
				  );
		} );
	// Each panel's place in the stack, 0 at the bottom.
	const layers = [ ...panels ]
		.sort( ( a, b ) => a.raised - b.raised )
		.map( ( p ) => p.key );

	// Settings, scrolled to one of its cards once it has rendered.
	const openSettingsAt = ( id ) => {
		dropClientIpLanding();
		setLiveTrafficFilters( null );
		setActiveTab( TABS.SETTINGS );
		window.setTimeout( () =>
			document
				.getElementById( id )
				?.scrollIntoView( { behavior: 'smooth', block: 'start' } )
		);
	};

	return {
		tabs: tabs.map( ( key ) => ( { key, label: TAB_LABELS[ key ] } ) ),
		activeTab,
		header: TAB_HEADERS[ activeTab ],
		liveTrafficFilters,
		liveTrafficKey,
		showInLiveTraffic: ( ip ) => {
			dropClientIpLanding();
			setLiveTrafficFilters( { ip } );
			setLiveTrafficKey( ( n ) => n + 1 );
			setActiveTab( TABS.LIVE_TRAFFIC );
		},
		panels: panels.map( ( panel ) => ( {
			key: panel.key,
			props: {
				order: panel.order,
				layer: layers.indexOf( panel.key ),
				onFocus: () => focusPanel( panel.key ),
				onClose: () => closePanel( panel.key ),
			},
		} ) ),
		// Whether a header button's panel is open (its `aria-expanded`).
		isPanelOpen: ( key ) => panels.some( ( p ) => p.key === key ),
		// A header button opens its panel on top, or closes it when open.
		togglePanel: ( key ) =>
			setPanels( ( prev ) =>
				prev.some( ( p ) => p.key === key )
					? prev.filter( ( p ) => p.key !== key )
					: [
							...prev,
							{
								key,
								order: prev.length,
								raised: nextRaised( prev ),
							},
					  ]
			),
		// The pencil in Maintenance Mode: Settings, scrolled to the card.
		editMaintenancePage: () => openSettingsAt( MAINTENANCE_PAGE_ID ),
		// Site Information's Client IP settings: Settings, landing on Detected
		// IP as the Dashboard checklist's link does — the hash is set before the
		// tab opens, so its `useScrollToHash` scrolls once the settings are read
		// and highlights the block.
		openClientIpSettings: () => {
			const url = new URL( window.location.href );
			url.hash = CURRENT_DETECTION_ID;
			window.history.replaceState( window.history.state, '', url );
			setLiveTrafficFilters( null );
			setActiveTab( TABS.SETTINGS );
		},
		openDatabase: () => {
			dropClientIpLanding();
			setActiveTab( TABS.DATABASE );
		},
		selectTab: ( key ) => {
			dropClientIpLanding();
			setLiveTrafficFilters( null );
			setActiveTab( key );
		},
	};
};
