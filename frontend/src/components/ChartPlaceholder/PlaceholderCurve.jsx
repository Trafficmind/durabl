import { token } from 'lib/colors';

import styles from './styles.module.css';

// Decorative skeleton curves: a faint filled area under a hairline stroke,
// stretched to fill the container. Each keeps its own gradient id so the
// vertical fade spans the correct height per viewBox.
//
// `wave` (Figma, viewBox 497×298) is the shared curve for full-size area
// placeholders; `saved` (Figma 173:10124, viewBox 243×101) is the Bandwidth
// Saved mini chart's single slope. The `kpi*` shapes (viewBox 240×60) give each
// KPI sparkline card a distinct decorative curve.
const KPI_VIEWBOX = '0 0 240 60';
const KPI_Y2 = 60;

// area = <line> closed down the right edge and back along the bottom.
const kpiCurve = ( gradientId, line ) => ( {
	viewBox: KPI_VIEWBOX,
	gradientId,
	gradientY2: KPI_Y2,
	line,
	area: `${ line } L240 60 L0 60 Z`,
} );

const CURVES = {
	wave: {
		viewBox: '0 0 497 298',
		gradientId: 'tmPlaceholderCurveWave',
		gradientY2: 298,
		area: 'M17.033 289.512L0.500122 297.5H496.5V18.0965L479.965 46.1926C463.432 74.2923 430.367 130.488 397.299 122.225C364.233 113.959 331.165 41.2351 298.1 13.6418C265.034 -13.948 231.966 3.59667 198.901 50.4399C165.833 97.2832 132.767 173.429 99.6993 219.488C66.6347 265.545 33.5681 281.522 17.0347 289.511L17.033 289.512Z',
		line: 'M0.500122 297.5L17.033 289.512C33.5658 281.523 66.6336 265.547 99.6993 219.488C132.767 173.429 165.833 97.2832 198.901 50.4399C231.966 3.59667 265.034 -13.948 298.1 13.6418C331.165 41.2351 364.233 113.959 397.299 122.225C430.367 130.488 463.432 74.2923 479.965 46.1926L496.5 18.0965',
	},
	saved: {
		viewBox: '0 0 243 101',
		gradientId: 'tmPlaceholderCurveSaved',
		gradientY2: 101,
		area: 'M242.5 15.4281L233.537 12.3822C224.574 9.33623 206.649 3.24657 188.721 1.22854C170.796 -0.789477 152.87 1.26414 134.944 8.90459C117.018 16.5428 99.0926 29.7679 81.1668 45.496C63.241 61.2241 45.3152 79.4552 27.3895 90.0504C18.4261 95.349 9.46301 98.7387 0.500122 100.5H242.5V15.4281Z',
		line: 'M242.5 15.4281L233.537 12.3822C224.574 9.33623 206.649 3.24657 188.721 1.22854C170.796 -0.789477 152.87 1.26414 134.944 8.90459C117.018 16.5428 99.0926 29.7679 81.1668 45.496C63.241 61.2241 45.3152 79.4552 27.3895 90.0504C18.4261 95.349 9.46301 98.7387 0.500122 100.5',
	},
	// Ascending slope.
	rise: kpiCurve( 'tmPlaceholderCurveRise', 'M0 50C80 48 130 18 240 10' ),
	// Centered bell.
	hump: kpiCurve(
		'tmPlaceholderCurveHump',
		'M0 50C66 49 82 13 120 13C158 13 174 49 240 50'
	),
	// Double ripple.
	ripple: kpiCurve(
		'tmPlaceholderCurveRipple',
		'M0 36C44 14 92 14 120 30C150 48 196 50 240 20'
	),
	// Valley.
	valley: kpiCurve(
		'tmPlaceholderCurveValley',
		'M0 14C66 15 82 49 120 49C158 49 174 15 240 14'
	),
	// Late spike.
	spike: kpiCurve(
		'tmPlaceholderCurveSpike',
		'M0 46C120 46 150 42 190 26C214 16 230 11 240 9'
	),
};

/**
 * Faint decorative chart curve for empty states. Shared by
 * `AreaChartPlaceholder` (wave) and bare mini-chart empty states such as the
 * Bandwidth Saved card (saved).
 *
 * @param {Object}                                                 root0
 * @param {'wave'|'saved'|'rise'|'hump'|'ripple'|'valley'|'spike'} [root0.variant]
 *                                                                                 curve shape (default `wave`).
 */
export const PlaceholderCurve = ( { variant = 'wave' } = {} ) => {
	const curve = CURVES[ variant ] ?? CURVES.wave;
	return (
		<svg
			className={ styles.curveSvg }
			viewBox={ curve.viewBox }
			preserveAspectRatio="none"
			fill="none"
			xmlns="http://www.w3.org/2000/svg"
		>
			<path
				d={ curve.area }
				fill={ `url(#${ curve.gradientId })` }
				fillOpacity="0.04"
			/>
			<path
				d={ curve.line }
				stroke={ token( 'icon-primary' ) }
				strokeOpacity="0.08"
				strokeLinecap="round"
				vectorEffect="non-scaling-stroke"
			/>
			<defs>
				<linearGradient
					id={ curve.gradientId }
					x1="0"
					y1="0.5"
					x2="0"
					y2={ curve.gradientY2 }
					gradientUnits="userSpaceOnUse"
				>
					<stop stopColor={ token( 'icon-silver' ) } />
					<stop
						offset="1"
						stopColor={ token( 'bg-card' ) }
						stopOpacity="0"
					/>
				</linearGradient>
			</defs>
		</svg>
	);
};
