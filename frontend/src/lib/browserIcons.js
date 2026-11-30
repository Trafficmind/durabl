import chromeIcon from 'assets/brand/Chrome.svg';
import safariIcon from 'assets/brand/Safari.svg';
import firefoxIcon from 'assets/brand/FireFox.svg';
import edgeIcon from 'assets/brand/Edge.svg';
import operaIcon from 'assets/brand/Opera.svg';
import globeIcon from 'assets/icons/globe.svg';
import { makeIconResolver } from './iconResolver';

// Lowercase browser token (as the backend emits it) → brand icon URL. The
// single source of truth shared by every analytics browser breakdown; anything
// without a brand icon (in-app, unknown, …) falls back to the globe.
const BROWSER_ICONS = {
	chrome: chromeIcon,
	safari: safariIcon,
	firefox: firefoxIcon,
	edge: edgeIcon,
	opera: operaIcon,
};

/**
 * Resolve a browser name/token (case-insensitive) to its brand icon URL — so
 * "Mobile Safari" → Safari — falling back to the globe.
 */
export const getBrowserIconUrl = makeIconResolver( BROWSER_ICONS, globeIcon );
