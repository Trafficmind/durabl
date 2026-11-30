import classNames from 'classnames';

import { useAppContext } from 'providers/AppProvider';
import { MapChart } from 'components/MapChart/MapChart';
import { geoMiller } from 'components/MapChart/geoMiller';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

/**
 * Shared "world map by country" card — title/subtitle over a MapChart coloured
 * by per-country volume. Reused by every analytics country section (Real-time
 * HTTP, Visitor Analytics, AI Bot Detection); callers supply the shaped data
 * and the value formatter, the presentation lives here once.
 *
 * @param {Object}   props
 * @param {string}   props.title
 * @param {string}   props.subtitle
 * @param {Array}    props.chartData          `[{ name, value }]` (name = display country name)
 * @param {number}   props.maxValue           max value, for colour normalisation
 * @param {Function} props.formatValue        `(value) => string` for the hover tooltip
 * @param {boolean}  [props.isEmpty]          forces the no-traffic map placeholder.
 * @param {string}   [props.emptyTitle]       replaces the placeholder's own copy, e.g.
 *                                            while the Country detection consent is off
 * @param {string}   [props.emptyDescription]
 * @param {boolean}  [props.hasData]          the query still holds an answer (even an
 *                                            empty slice of it) — keeps `actions`
 *                                            while the read fails; see PageCard
 * @param {string}   [props.color]            base country fill (defaults to the theme primary)
 * @param {string}   [props.hoverColor]       hover highlight (defaults to the theme warning)
 * @param {Node}     [props.actions]          right-aligned header controls — for a section
 *                                            whose map and list are two views of the same
 *                                            numbers, so the selector driving both belongs
 *                                            to the map header rather than to either body
 * @param {string}   [props.className]        custom classname
 * @param            props.unavailable
 */
export const CountryTrafficMapCard = ( {
	title,
	subtitle,
	chartData,
	maxValue,
	formatValue,
	isEmpty,
	emptyTitle,
	emptyDescription,
	unavailable,
	hasData = false,
	color,
	hoverColor,
	actions,
	className,
} ) => {
	const { getThemeColor } = useAppContext();
	// Whether MapChart draws its centred message (empty or unavailable) rather
	// than the countries — the same test MapChart makes.
	const showsMessage =
		unavailable ||
		( isEmpty ??
			! ( chartData || [] ).some(
				( { value } ) => Number( value ) > 0
			) );

	return (
		<PageCard
			unavailable={ unavailable }
			hasData={ hasData }
			className={ classNames( styles.card, className ) }
			contentClassName={ styles.body }
			title={ title }
			subtitle={ subtitle }
			actions={ actions }
		>
			<MapChart
				unavailable={ unavailable }
				chartData={ chartData }
				maxValue={ maxValue }
				getThemeColor={ getThemeColor }
				color={ color }
				hoverColor={ hoverColor }
				formatDisplayValue={ formatValue }
				className={ classNames(
					styles.map,
					showsMessage && styles.mapMessage
				) }
				// The world without Antarctica, latitudes −56…84, edge to edge
				// in a 900 × 440 viewBox (see the stylesheet's `.map`).
				projection={ geoMiller }
				scale={ 143 }
				viewBoxH={ 440 }
				center={ [ 0, 25.2 ] }
				preserveAspectRatio="xMidYMid meet"
				isEmpty={ isEmpty }
				emptyTitle={ emptyTitle }
				emptyDescription={ emptyDescription }
			/>
		</PageCard>
	);
};
