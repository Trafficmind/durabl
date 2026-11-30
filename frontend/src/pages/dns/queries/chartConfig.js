import { token } from 'lib/colors';

// Figma "Durabl" chart palette (Background *-Main variables), assigned to
// series by index so the Traffic analytics lines and their legend dots agree.
// Mint has no chart slot, so it reads the background role directly.
export const CHART_COLORS = [
	token( 'chart-1' ),
	token( 'chart-8' ),
	token( 'chart-3' ),
	token( 'bg-mint' ),
	token( 'chart-6' ),
];

export const CHART_AXIS = {
	gridColor: token( 'border-neutral-low' ),
	XAxisFontSize: 12,
	YAxisFontSize: 12,
	showXAxisLine: false,
	dxYAxis: -4,
};

export const evenAxisTicks = ( points, tickCount ) => {
	if ( ! Array.isArray( points ) || points.length < 2 || tickCount < 2 ) {
		return null;
	}
	const intervals = points.length - 1;
	const segments = Math.min( tickCount - 1, intervals );
	const ticks = [];
	for ( let i = 0; i <= segments; i++ ) {
		ticks.push( points[ Math.round( ( i * intervals ) / segments ) ].name );
	}
	return [ ...new Set( ticks ) ];
};
