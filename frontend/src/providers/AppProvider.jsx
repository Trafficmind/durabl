import { CHART_ACCENT, token } from 'lib/colors';

// Legacy theme-key lookup kept for the chart components that take a
// `getThemeColor` prop. The ten series keys map onto the ten distinct chart
// slots, because `AreaChartGraphic`'s default palette lists all ten and needs
// ten different colours; prefer `lib/colors` directly in new code.
const THEME_COLORS = {
	primary: CHART_ACCENT,
	success: token( 'chart-2' ),
	danger: token( 'chart-3' ),
	warning: token( 'chart-4' ),
	pink: token( 'chart-5' ),
	teal: token( 'chart-6' ),
	orange: token( 'chart-7' ),
	purple: token( 'chart-8' ),
	info: token( 'chart-9' ),
	indigo: token( 'chart-10' ),
	white: token( 'bg-card' ),
};

export const useAppContext = () => ( {
	getThemeColor: ( key ) => THEME_COLORS[ key ] || THEME_COLORS.primary,
} );
