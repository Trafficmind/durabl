import { __ } from 'lib/i18n';
import classNames from 'classnames';

import {
	UserRoundIcon,
	CheckmarkIcon,
	RefreshCcwIcon,
	ZapRoundedIcon,
	ServerIcon,
	CircleGaugeIcon,
	ShieldCheckIcon,
	XIcon,
} from 'assets/icons';
import durablLogo from 'assets/brand/Durabl.svg';
import trafficmindLogo from 'assets/brand/Trafficmind.svg';
import trafficmindCloud from 'assets/brand/TrafficmindCloud.svg';

import styles from './styles.module.css';

const STEPS = [
	{
		key: 'requested',
		title: __( 'Page requested' ),
		text: __( 'A visitor requests a page from your site' ),
	},
	{
		key: 'rules',
		title: __( 'Rules checked' ),
		text: __( 'Dynamic requests bypass the cache' ),
	},
	{
		key: 'hit',
		title: __( 'Cache hit' ),
		text: __( 'A valid cached response is served from the edge' ),
	},
	{
		key: 'refreshed',
		title: __( 'Cache refreshed' ),
		text: __( 'Updated pages are refreshed in the cache' ),
	},
];

const RULES = [
	{ key: 'page', label: __( 'Page rules' ) },
	{ key: 'query', label: __( 'Query strings' ) },
	{ key: 'cookies', label: __( 'Cookies' ) },
	{ key: 'paths', label: __( 'URL paths' ) },
];

const EDGE_NODES = [ 1, 2, 3, 4, 5, 6 ];

// Figma 10696:257885 draws each icon at 1.3px; `strokeWidth` is that width in
// the icon's own viewBox units (20, 24 or the shield's 18 at 20px).
const BENEFITS = [
	{
		key: 'faster',
		Icon: ZapRoundedIcon,
		strokeWidth: 1.3,
		tone: styles.benefitSuccess,
		title: __( 'Faster pages' ),
		text: __( 'Reduces repeated PHP and database processing' ),
	},
	{
		key: 'origin',
		Icon: ServerIcon,
		strokeWidth: 1.56,
		tone: styles.benefitAccent,
		title: __( 'Fewer requests to your origin server' ),
		text: __( 'Reduced server processing load' ),
	},
	{
		key: 'vitals',
		Icon: CircleGaugeIcon,
		strokeWidth: 1.56,
		tone: styles.benefitPink,
		title: __( 'Improved Core Web Vitals' ),
		text: __( 'Faster response times for eligible cached pages' ),
	},
	{
		key: 'bypass',
		Icon: ShieldCheckIcon,
		strokeWidth: 1.17,
		tone: styles.benefitCritical,
		title: __( 'Safe bypass' ),
		text: __( 'Checkout and sign-in pages bypass caching' ),
	},
];

const Arrow = () => (
	<span className={ styles.arrow } aria-hidden="true">
		<span className={ styles.arrowLine } />
		<span className={ styles.arrowHead } />
	</span>
);

export const CachingHowItWorks = () => (
	<section className={ styles.card } aria-label={ __( 'How caching works' ) }>
		<div className={ styles.head }>
			<div className={ styles.brands }>
				<img
					src={ durablLogo }
					alt={ __( 'Durabl' ) }
					className={ styles.logo }
				/>
				<span className={ styles.separator } aria-hidden="true">
					<XIcon size={ 16 } strokeWidth={ 1.8 } />
				</span>
				<img
					src={ trafficmindLogo }
					alt={ __( 'Trafficmind' ) }
					className={ styles.logo }
				/>
			</div>

			<div className={ styles.intro }>
				<h2 className={ styles.title }>
					{ __( 'How automatic caching works' ) }
				</h2>
				<p className={ styles.text }>
					{ __(
						'Trafficmind serves eligible cached content from the edge while bypassing dynamic pages, checkout flows and signed-in sessions'
					) }
				</p>
			</div>
		</div>

		<ol className={ styles.steps }>
			{ STEPS.map( ( { key, title, text }, index ) => (
				<li key={ key } className={ styles.step }>
					<span className={ styles.stepNumber }>{ index + 1 }</span>
					<span className={ styles.stepBody }>
						<span className={ styles.stepTitle }>{ title }</span>
						<span className={ styles.stepText }>{ text }</span>
					</span>
				</li>
			) ) }
		</ol>

		<div className={ styles.flow }>
			<div className={ classNames( styles.cell, styles.cellBrowser ) }>
				<div className={ styles.browser }>
					<span className={ styles.dots } aria-hidden="true">
						<span className={ styles.dotCritical } />
						<span className={ styles.dotCaution } />
						<span className={ styles.dotSuccess } />
					</span>
					<span className={ styles.visitor }>
						<span className={ styles.avatar }>
							<UserRoundIcon size={ 17 } strokeWidth={ 2.16 } />
						</span>
						<span className={ styles.lines }>
							<span className={ styles.line } />
							<span
								className={ classNames(
									styles.line,
									styles.lineShort
								) }
							/>
						</span>
					</span>
					<span
						className={ classNames( styles.line, styles.lineWide ) }
					/>
				</div>
			</div>

			<Arrow />

			<div className={ classNames( styles.cell, styles.cellRules ) }>
				<div className={ styles.rules }>
					<ShieldCheckIcon
						size={ 20 }
						strokeWidth={ 1.17 }
						className={ styles.shield }
					/>
					<ul className={ styles.ruleList }>
						{ RULES.map( ( { key, label } ) => (
							<li key={ key } className={ styles.rule }>
								<span className={ styles.ruleCheck }>
									<CheckmarkIcon
										size={ 9 }
										strokeWidth={ 3.4 }
									/>
								</span>
								{ label }
							</li>
						) ) }
					</ul>
				</div>
			</div>

			<Arrow />

			<div className={ styles.cell }>
				<div className={ styles.edge }>
					<img
						src={ trafficmindCloud }
						alt=""
						className={ styles.cloud }
					/>
					<span className={ styles.nodes } aria-hidden="true">
						{ EDGE_NODES.map( ( node ) => (
							<span key={ node } className={ styles.node }>
								<span className={ styles.nodeLed } />
								<span className={ styles.nodeBar } />
							</span>
						) ) }
					</span>
					<span className={ styles.cachedPage }>
						{ __( 'Cached page' ) }
					</span>
				</div>
			</div>

			<Arrow />

			<div className={ styles.cell }>
				<div className={ styles.refresh }>
					<span className={ styles.refreshLines } aria-hidden="true">
						<span className={ styles.refreshLine } />
						<span
							className={ classNames(
								styles.refreshLine,
								styles.refreshLineMid
							) }
						/>
						<span className={ styles.refreshLine } />
						<span
							className={ classNames(
								styles.refreshLine,
								styles.refreshLineShort
							) }
						/>
					</span>
					<span className={ styles.refreshBadge }>
						<span className={ styles.refreshIcon }>
							<RefreshCcwIcon size={ 18 } />
						</span>
					</span>
					<span className={ styles.refreshLabel }>
						{ __( 'Automatic refresh' ) }
					</span>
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
