import {
	cloneElement,
	createElement,
	isValidElement,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { tooltipPassesViewport } from './graphicUtils';

// The recharts tooltip's own content, rendered the way recharts renders it.
export const renderContent = ( content, props ) => {
	if ( isValidElement( content ) ) {
		return cloneElement( content, props );
	}
	return typeof content === 'function'
		? createElement( content, props )
		: null;
};

/**
 * Tooltip content that places itself beside the active point: on its right,
 * or on its left where on the right it would pass the viewport's right edge.
 * A tooltip allowed to leave its chart sideways (`allowEscapeViewBox.x`,
 * MiniChart's) was otherwise always drawn on the point's right, so on the last
 * KPI card of a row it ran off the screen and opened a horizontal scrollbar.
 *
 * It places itself rather than leaving it to recharts, for two reasons:
 * - recharts moves its wrapper with a CSS transform, and Chrome does not
 *   update the page's scrollable width when only a transform changes: the
 *   width from the last layout stayed, so the scrollbar opened (and the page
 *   scrolled) with the tooltip well inside the screen. Here the content sits
 *   in recharts' wrapper, left 0px wide so recharts never moves it (it keeps
 *   to the chart's corner), and is placed by `left`/`right`, which are layout.
 * - Any layout with the tooltip past the right edge, even one the browser
 *   never paints, grew that width too. So a tooltip with a new point or text
 *   is laid out on the left first, where an overflow past the left edge
 *   scrolls nothing, and once measured there, this layout effect moves it to
 *   the right where it fits, before the browser paints.
 *
 * Pass it as the `<Tooltip>`'s `content` element: recharts adds its own
 * props, `offset` and `position.y` among them. The tooltip goes in
 * `tooltipContent`, not `content`: recharts passes its own `content` prop —
 * this element — on to it, and a `content` of ours was overwritten by it, so
 * the probe rendered itself inside itself and was placed twice.
 *
 * @param {Object} props
 * @param {*}      props.tooltipContent the tooltip: an element or a render function
 * @param          props.content
 */
export const TooltipEdgeProbe = ( {
	tooltipContent,
	content, // eslint-disable-line no-unused-vars -- recharts' own, this element
	...tooltipProps
} ) => {
	const ref = useRef( null );
	const { active, coordinate, label, payload, position, offset } =
		tooltipProps;
	const chartX = coordinate?.x;
	// What the tooltip shows: its point and its text, which its width follows.
	// None while it is hidden.
	const shown =
		active && typeof chartX === 'number'
			? [ chartX, label, ...( payload ?? [] ).map( ( p ) => p?.value ) ]
					.map( String )
					.join( '|' )
			: undefined;
	const [ placed, setPlaced ] = useState( {
		shown: undefined,
		right: false,
	} );
	const right = placed.shown === shown && placed.right;

	useLayoutEffect( () => {
		const box = ref.current;
		// recharts' wrapper, at the chart's top left corner.
		const corner = box?.parentElement;
		if ( shown === undefined || ! box?.firstChild || ! corner ) {
			if ( placed.shown !== undefined ) {
				setPlaced( { shown: undefined, right: false } );
			}
			return;
		}
		const fitsRight = ! tooltipPassesViewport( {
			pointX: corner.getBoundingClientRect().left + chartX,
			offset,
			width: box.offsetWidth,
			viewportWidth: box.ownerDocument.documentElement.clientWidth,
		} );
		if ( placed.shown !== shown || placed.right !== fitsRight ) {
			setPlaced( { shown, right: fitsRight } );
		}
	}, [ shown, chartX, offset, placed ] );

	const x = chartX ?? 0;
	return (
		<div
			ref={ ref }
			style={ {
				position: 'absolute',
				// Where recharts would put it: the caller's pinned height, or
				// `offset` under the point.
				top:
					typeof position?.y === 'number'
						? position.y
						: ( coordinate?.y ?? 0 ) + offset,
				width: 'max-content',
				// `offset` right of the point, or ending `offset` left of it.
				...( right ? { left: x + offset } : { right: offset - x } ),
			} }
		>
			{ renderContent( tooltipContent, tooltipProps ) }
		</div>
	);
};
