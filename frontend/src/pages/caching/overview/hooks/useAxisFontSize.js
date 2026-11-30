import { CHART } from '../tokens';
import { useIsMobile } from './useIsMobile';

/**
 * Responsive chart-axis font size (the JS half of the −2px mobile type scale;
 * recharts axis ticks are SVG props, so the CSS tokens can't drive them).
 */
export const useAxisFontSize = () =>
	useIsMobile() ? CHART.axisFontSizeMobile : CHART.axisFontSize;
