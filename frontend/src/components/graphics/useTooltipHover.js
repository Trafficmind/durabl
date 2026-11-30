import { useCallback, useState } from '@wordpress/element';

/**
 * Hides a chart's tooltip once the pointer leaves the chart.
 *
 * recharts 3 applies a mouse move on the next animation frame and its mouse
 * leave does not cancel that frame, so a fast exit lets the pending move run
 * after the leave and switch the tooltip back on, where it stays. The chart's
 * own enter, move and leave events decide instead: spread `chartProps` on the
 * chart and `tooltipProps` on its `<Tooltip>` (before a caller's own props, so
 * an explicit `active` still wins).
 *
 * A move counts as an enter: a chart that replaces its placeholder under a
 * pointer already resting there gets no mouse enter, and its tooltip would
 * stay off until the pointer left and came back. recharts calls these
 * handlers on the next animation frame in the order the events came, so the
 * leave after the last move still switches the tooltip off.
 *
 * @return {{chartProps: Object, tooltipProps: Object}} props for the chart and its tooltip
 */
export const useTooltipHover = () => {
	const [ hovered, setHovered ] = useState( false );
	const onMouseEnter = useCallback( () => setHovered( true ), [] );
	const onMouseLeave = useCallback( () => setHovered( false ), [] );

	return {
		chartProps: { onMouseEnter, onMouseMove: onMouseEnter, onMouseLeave },
		tooltipProps: hovered ? {} : { active: false },
	};
};
