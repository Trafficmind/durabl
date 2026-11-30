import { useState, useMemo, useRef, useLayoutEffect } from '@wordpress/element';
import {
	ComposableMap,
	Geographies,
	Geography,
	Marker,
} from 'react-simple-maps';
import { __ } from 'lib/i18n';

import { MapIcon } from 'assets/icons';
import { CHART_HIGHLIGHT, token, withAlpha } from 'lib/utils';
import { DataUnavailable } from 'components/DataUnavailable';
import { ISO_TO_NAME } from './isoToName';

import topology from 'world-atlas/countries-110m.json';

import styles from './styles.module.css';

const MAP_W = 900;
const MAP_H = 600;
const MAP_SCALE = 220;
// The hover tooltip sits this far beside the cursor and this far above it.
const TOOLTIP_GAP = 12;
const TOOLTIP_RISE = 40;
// Closest the tooltip comes to the window's edge.
const VIEWPORT_MARGIN = 8;

export const MapChart = ( {
	// Renamed on destructure: the body resolves it against the page signal
	// below, so the raw prop must not shadow the resolved value.
	unavailable: unavailableProp,
	// The card's own sentence for a failed read; the shared one when absent.
	unavailableText,
	metricConfig = null,
	maxValue,
	getThemeColor,
	color,
	chartData,
	markers = [],
	className,
	style,
	formatDisplayValue,
	// A d3-geo projection name, or a factory for one d3-geo does not ship
	// (`geoMiller`).
	projection = 'geoEquirectangular',
	viewBoxH = MAP_H,
	scale = MAP_SCALE,
	center = [ 0, 10 ],
	preserveAspectRatio,
	isEmpty,
	// Replace the empty state's own copy (a report that is empty for another
	// reason than a quiet site — see `useCountryReportsConsent`).
	emptyTitle,
	emptyDescription,
} ) => {
	const [ tooltip, setTooltip ] = useState( null );
	const tooltipRef = useRef( null );
	const [ tooltipLeft, setTooltipLeft ] = useState( null );

	// The tooltip is `position: fixed` beside the cursor, so over the eastern
	// countries of a map that runs to the window's right edge it went past
	// that edge. When it does not fit there, it moves to the cursor's left.
	// Measured in a layout effect, so the move lands before the browser paints.
	// The width a fixed element's `left` resolves against excludes the page
	// scrollbar, hence `clientWidth` and not `innerWidth`.
	useLayoutEffect( () => {
		if ( ! tooltip || ! tooltipRef.current ) {
			return;
		}
		const { width } = tooltipRef.current.getBoundingClientRect();
		const right = tooltip.x + TOOLTIP_GAP;
		const fits =
			right + width <=
			document.documentElement.clientWidth - VIEWPORT_MARGIN;
		setTooltipLeft(
			fits
				? right
				: Math.max( VIEWPORT_MARGIN, tooltip.x - TOOLTIP_GAP - width )
		);
	}, [ tooltip ] );

	// react-simple-maps applies `projectionConfig` only to a projection it
	// builds from a d3-geo name and uses a projection object as given, so a
	// factory's projection is scaled, centred and placed in the viewBox here.
	const [ centerLon, centerLat ] = center;
	const mapProjection = useMemo(
		() =>
			typeof projection === 'function'
				? projection()
						.scale( scale )
						.center( [ centerLon, centerLat ] )
						.translate( [ MAP_W / 2, viewBoxH / 2 ] )
				: projection,
		[ projection, scale, centerLon, centerLat, viewBoxH ]
	);

	const dataMap = useMemo( () => {
		const m = {};
		( chartData || [] ).forEach( ( { name, value } ) => {
			m[ name ] = value;
		} );
		return m;
	}, [ chartData ] );
	const hasMapData =
		( chartData || [] ).some( ( { value } ) => Number( value ) > 0 ) ||
		markers.some( ( { value } ) => Number( value ) > 0 );
	const showEmptyState = isEmpty ?? ! hasMapData;
	// This map's own read only — see `NoData` for why there is no page-wide
	// fallback.
	const unavailable = !! unavailableProp;

	const primaryColor = color || getThemeColor( 'primary' );
	const baseColor = showEmptyState
		? token( 'bg-skeleton' )
		: withAlpha( primaryColor, 0.15 );

	const getColor = ( value ) => {
		if ( ! value || ! maxValue ) {
			return baseColor;
		}
		const t = Math.min( value / maxValue, 1 );
		return withAlpha( primaryColor, 0.15 + t * 0.85 );
	};

	const fmtValue = ( v ) => {
		if ( metricConfig?.formatDisplayValue ) {
			return metricConfig.formatDisplayValue( v );
		}
		if ( formatDisplayValue ) {
			return formatDisplayValue( v );
		}
		return v;
	};

	return (
		<div
			className={ className }
			style={ {
				position: 'relative',
				overflow: 'hidden',
				...style,
			} }
		>
			<ComposableMap
				width={ MAP_W }
				height={ viewBoxH }
				projection={ mapProjection }
				projectionConfig={ { scale, center } }
				preserveAspectRatio={ preserveAspectRatio }
				style={ { display: 'block', width: '100%', height: '100%' } }
			>
				<Geographies geography={ topology }>
					{ ( { geographies } ) =>
						geographies.map( ( geo ) => {
							const numId = parseInt( geo.id );
							// Skip the merged land polygon (no id) — double-opacity makes countries uneven.
							if ( ! geo.id || numId === 10 ) {
								return null;
							}
							const name = ISO_TO_NAME[ numId ];
							const value = name ? dataMap[ name ] ?? 0 : 0;
							return (
								<Geography
									key={ geo.rsmKey }
									geography={ geo }
									// react-simple-maps makes every country a Tab
									// stop whose focus only repeats the hover fill:
									// the tooltip follows the pointer, and the
									// figures are in the list beside the map.
									tabIndex={ -1 }
									fill={ getColor( value ) }
									stroke={
										showEmptyState
											? token( 'border-neutral-med' )
											: getThemeColor( 'white' )
									}
									strokeWidth={ 0.5 }
									style={ {
										default: { outline: 'none' },
										// Brand hover highlight, pinned for every
										// map regardless of the caller's color.
										hover: showEmptyState
											? { outline: 'none' }
											: {
													fill: CHART_HIGHLIGHT,
													outline: 'none',
											  },
										pressed: { outline: 'none' },
									} }
									onMouseEnter={ ( e ) => {
										if ( name && ! showEmptyState ) {
											setTooltip( {
												name,
												value,
												x: e.clientX,
												y: e.clientY,
											} );
										}
									} }
									onMouseMove={ ( e ) => {
										setTooltip( ( t ) =>
											t
												? {
														...t,
														x: e.clientX,
														y: e.clientY,
												  }
												: null
										);
									} }
									onMouseLeave={ () => setTooltip( null ) }
								/>
							);
						} )
					}
				</Geographies>

				{ ! showEmptyState &&
					markers.map( ( marker, i ) => {
						const r = Math.max(
							4,
							Math.min( 20, ( marker.value / maxValue ) * 24 )
						);
						return (
							<Marker
								key={ i }
								coordinates={ [
									marker.longitude,
									marker.latitude,
								] }
							>
								<circle
									r={ r }
									fill={ withAlpha(
										getThemeColor( 'primary' ),
										0.7
									) }
									stroke={ getThemeColor( 'white' ) }
									strokeWidth={ 1 }
									onMouseEnter={ ( e ) =>
										setTooltip( {
											name: marker.name,
											value: marker.value,
											x: e.clientX,
											y: e.clientY,
										} )
									}
									onMouseMove={ ( e ) =>
										setTooltip( ( t ) =>
											t
												? {
														...t,
														x: e.clientX,
														y: e.clientY,
												  }
												: null
										)
									}
									onMouseLeave={ () => setTooltip( null ) }
									style={ { cursor: 'default' } }
								/>
							</Marker>
						);
					} ) }
			</ComposableMap>

			{ showEmptyState &&
				( unavailable ? (
					/* Same swap as `NoData` and the chart placeholders: after a
					   failed read "The map will populate when your site receives
					   traffic" is a promise about data nobody could fetch, so the
					   card's own copy goes rather than being decorated. */
					<div className={ styles.emptyState }>
						<DataUnavailable size={ 24 } text={ unavailableText } />
					</div>
				) : (
					<div className={ styles.emptyState }>
						<MapIcon size={ 24 } />
						<span className={ styles.emptyTitle }>
							{ emptyTitle ?? __( 'No traffic map yet' ) }
						</span>
						<span className={ styles.emptyDescription }>
							{ emptyDescription ??
								__(
									'The map will populate when your site receives traffic'
								) }
						</span>
					</div>
				) ) }

			{ tooltip && (
				<div
					ref={ tooltipRef }
					style={ {
						position: 'fixed',
						left: tooltipLeft ?? tooltip.x + TOOLTIP_GAP,
						top: tooltip.y - TOOLTIP_RISE,
						pointerEvents: 'none',
						zIndex: 1000,
						background: token( 'bg-card' ),
						borderRadius: 8,
						padding: 8,
						boxShadow: 'var( --tmc-shadow-popover )',
						fontSize: 15,
						lineHeight: '20px',
						color: token( 'text-primary' ),
						whiteSpace: 'nowrap',
					} }
				>
					{ `${ tooltip.name }: ${ fmtValue( tooltip.value ) }` }
				</div>
			) }
		</div>
	);
};
