import { __ } from 'lib/i18n';
import classNames from 'classnames';

import {
	WordpressIcon,
	DatabaseIcon,
	ImageIcon,
	MapPinSolidIcon,
	CdnFanOutArrowIcon,
	CdnFlowArrowIcon,
	XIcon,
	ZapRoundedIcon,
	UserRoundIcon,
	ShieldCheckIcon,
	GlobeIcon,
} from 'assets/icons';
import durablLogo from 'assets/brand/Durabl.svg';
import trafficmindLogo from 'assets/brand/Trafficmind.svg';
import trafficmindCloud from 'assets/brand/TrafficmindCloud.svg';

import styles from './styles.module.css';

const STEPS = [
	{ key: 'website', title: __( 'Your website' ) },
	{ key: 'upload', title: __( 'File upload' ) },
	{ key: 'storage', title: __( 'Edge storage' ) },
	{ key: 'delivery', title: __( 'Fast delivery' ) },
];

const FILE_CHIPS = [
	{ key: 'images', tone: styles.chipImages, Icon: ImageIcon },
	{ key: 'css', tone: styles.chipCss, glyph: 'CSS' },
	{ key: 'js', tone: styles.chipJs, glyph: 'JS' },
	{ key: 'fonts', tone: styles.chipFonts, glyph: 'Aa' },
];

const EDGE_NODES = [ 1, 2, 3, 4, 5, 6 ];

const VISITOR_CITIES = [
	{ key: 'toronto', label: __( 'Toronto' ), tone: styles.pinCritical },
	{ key: 'frankfurt', label: __( 'Frankfurt' ), tone: styles.pinCaution },
	{ key: 'new-york', label: __( 'New York' ), tone: styles.pinSuccess },
];

const BENEFITS = [
	{
		key: 'speed',
		Icon: ZapRoundedIcon,
		strokeWidth: 1.3,
		tone: styles.benefitSuccess,
		title: __( 'Faster asset delivery' ),
		text: __( 'Delivered from a nearby edge location' ),
	},
	{
		key: 'experience',
		Icon: UserRoundIcon,
		strokeWidth: 1.56,
		tone: styles.benefitAccent,
		title: __( 'Lower network latency' ),
		text: __( 'Reduced delivery latency worldwide' ),
	},
	{
		key: 'load',
		Icon: ShieldCheckIcon,
		strokeWidth: 1.17,
		tone: styles.benefitPink,
		title: __( 'Reduced load' ),
		text: __( 'Static assets served from the CDN edge' ),
	},
	{
		key: 'reliability',
		Icon: GlobeIcon,
		strokeWidth: 1.17,
		tone: styles.benefitTeal,
		title: __( 'Distributed content delivery' ),
		text: __( 'Global distribution with redundant edge locations' ),
	},
];

const WindowDots = ( { small = false } ) => (
	<span
		className={ classNames( styles.dots, small && styles.dotsSmall ) }
		aria-hidden="true"
	>
		<span className={ styles.dotCritical } />
		<span className={ styles.dotCaution } />
		<span className={ styles.dotSuccess } />
	</span>
);

export const CdnHowItWorks = () => (
	<section className={ styles.card } aria-label={ __( 'How CDN works' ) }>
		<div className={ styles.head }>
			<div className={ styles.brands }>
				<img
					src={ durablLogo }
					alt={ __( 'Durabl' ) }
					className={ styles.durablLogo }
				/>
				<XIcon
					size={ 16 }
					strokeWidth={ 1.8 }
					className={ styles.times }
					aria-hidden="true"
				/>
				<img
					src={ trafficmindLogo }
					alt={ __( 'Trafficmind' ) }
					className={ styles.trafficmindLogo }
				/>
			</div>

			<div className={ styles.intro }>
				<h2 className={ styles.title }>
					{ __( 'How the Trafficmind CDN works' ) }
				</h2>
				<p className={ styles.text }>
					{ __(
						'Trafficmind CDN serves eligible images, stylesheets, scripts and fonts from edge locations near your visitors'
					) }
				</p>
			</div>
		</div>

		<div className={ styles.flow }>
			<ol className={ styles.steps }>
				{ STEPS.map( ( { key, title }, index ) => (
					<li key={ key } className={ styles.step }>
						<span className={ styles.stepNumber }>
							{ index + 1 }
						</span>
						<span className={ styles.stepTitle }>{ title }</span>
					</li>
				) ) }
			</ol>

			<div className={ styles.diagram }>
				<div className={ styles.stage }>
					<div className={ styles.origin }>
						<WindowDots />
						<div className={ styles.originBody }>
							<WordpressIcon
								width={ 50 }
								height={ 50 }
								aria-hidden="true"
							/>
							<DatabaseIcon
								size={ 32.5 }
								strokeWidth={ 1.44 }
								aria-hidden="true"
							/>
						</div>
					</div>
					<span
						className={ classNames(
							styles.caption,
							styles.captionNeutral
						) }
					>
						<span className={ styles.captionLine }>
							{ __( 'Dynamic pages' ) }
						</span>
						<span className={ styles.captionLine }>
							{ __( 'served from origin' ) }
						</span>
					</span>
				</div>

				<span className={ styles.arrow } aria-hidden="true">
					<CdnFlowArrowIcon />
				</span>

				<span
					className={ styles.chips }
					role="img"
					aria-label={ __(
						'Images, stylesheets, scripts and fonts'
					) }
				>
					{ FILE_CHIPS.map( ( { key, tone, Icon, glyph } ) => (
						<span
							key={ key }
							className={ classNames( styles.chip, tone ) }
						>
							{ Icon ? (
								<Icon size={ 20.53 } strokeWidth={ 2.4 } />
							) : (
								glyph
							) }
						</span>
					) ) }
				</span>

				<span className={ styles.arrow } aria-hidden="true">
					<CdnFlowArrowIcon />
				</span>

				<div className={ styles.stage }>
					<div className={ styles.edge }>
						<img
							src={ trafficmindCloud }
							alt=""
							className={ styles.cloud }
						/>
						<div className={ styles.nodes } aria-hidden="true">
							{ EDGE_NODES.map( ( node ) => (
								<span key={ node } className={ styles.node }>
									<span className={ styles.nodeLed } />
									<span className={ styles.nodeBar } />
								</span>
							) ) }
						</div>
					</div>
					<span
						className={ classNames(
							styles.caption,
							styles.captionAccent
						) }
					>
						<span className={ styles.captionLine }>
							{ __( 'Static files cached' ) }
						</span>
						<span className={ styles.captionLine }>
							{ __( 'at edge locations' ) }
						</span>
					</span>
				</div>

				<span className={ styles.fanOut }>
					<CdnFanOutArrowIcon
						preserveAspectRatio="none"
						role="img"
						aria-label={ __(
							'Delivered from the nearest edge server'
						) }
					/>
				</span>

				<span
					className={ classNames(
						styles.arrow,
						styles.arrowStacked
					) }
					aria-hidden="true"
				>
					<CdnFlowArrowIcon />
				</span>

				<div className={ styles.visitors }>
					{ VISITOR_CITIES.map( ( { key, label, tone } ) => (
						<div key={ key } className={ styles.visitor }>
							<span className={ styles.visitorBack } />
							<MapPinSolidIcon
								className={ classNames( styles.pin, tone ) }
								aria-hidden="true"
							/>
							<span className={ styles.browser }>
								<span className={ styles.browserBar }>
									<WindowDots small />
								</span>
								<span className={ styles.city }>{ label }</span>
								<span className={ styles.browserLine } />
							</span>
						</div>
					) ) }
				</div>
			</div>
		</div>

		<ul className={ styles.benefits }>
			{ BENEFITS.map(
				( { key, Icon, strokeWidth, tone, title, text } ) => (
					<li key={ key } className={ styles.benefit }>
						<span
							className={ classNames( styles.benefitIcon, tone ) }
							aria-hidden="true"
						>
							<Icon size={ 20 } strokeWidth={ strokeWidth } />
						</span>
						<span className={ styles.benefitBody }>
							<span className={ styles.benefitTitle }>
								{ title }
							</span>
							<span className={ styles.benefitText }>
								{ text }
							</span>
						</span>
					</li>
				)
			) }
		</ul>
	</section>
);
