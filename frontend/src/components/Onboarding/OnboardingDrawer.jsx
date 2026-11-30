import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';

import {
	CheckmarkIcon,
	ChevronRightIcon,
	StarIcon,
	UserRoundIcon,
	XIcon,
} from 'assets/icons';
import { Drawer } from 'components/Drawer';
import { IconButton } from 'components/IconButton';
import { NoData } from 'components/NoData';
import { ProgressBar } from 'components/ProgressBar';
import { useOnboardingDrawer } from './hooks/useOnboardingDrawer';
import { OnboardingStepKeys } from './onboardingSteps';

import styles from './drawer.module.css';

// The drawer's own short copy, per step and state. Every string translated up
// front and chosen by key — see onboardingSteps.js. A key missing here falls
// back to the step's own copy (`onboardingSteps.js`).
const ROW_COPY = {
	[ OnboardingStepKeys.OWASP ]: {
		pending: {
			title: __( 'Enable OWASP firewall rules' ),
			description: __( 'Set the firewall to Blocking mode' ),
		},
		done: {
			title: __( 'Enable OWASP firewall rules' ),
			description: __( 'Firewall is active in Blocking mode' ),
		},
	},
	[ OnboardingStepKeys.IP_DETECTION ]: {
		pending: {
			title: __( 'Verify visitor IP detection' ),
			description: __(
				'Confirm that visitor IP addresses are identified correctly'
			),
		},
	},
	[ OnboardingStepKeys.FIRST_SCAN ]: {
		pending: {
			title: __( 'Run a security scan' ),
			description: __(
				'Check for malware, vulnerabilities and configuration issues'
			),
		},
	},
	[ OnboardingStepKeys.PRIVACY ]: {
		pending: {
			title: __( 'Review privacy and data settings' ),
			description: __( 'Control what data Durabl collects and shares' ),
		},
	},
	[ OnboardingStepKeys.CONNECT ]: {
		pending: {
			title: __( 'Connect your Trafficmind account' ),
			description: __(
				'Enable account-based features and synchronization'
			),
		},
	},
};

const rowCopy = ( step ) => {
	const copy = ROW_COPY[ step.key ];
	return (
		( step.done && copy?.done ) ||
		copy?.pending || {
			title: step.title,
			description: step.description,
		}
	);
};

const StepRow = ( { row } ) => (
	<a className={ styles.row } href={ row.href }>
		<span className={ styles.rowMain }>
			<span className={ styles.status } aria-hidden="true">
				{ row.done ? (
					<span className={ styles.statusDone }>
						<CheckmarkIcon size={ 12 } />
					</span>
				) : (
					<span className={ styles.statusPending } />
				) }
			</span>
			<span className={ styles.rowText }>
				<span className={ styles.rowTitle }>
					{ rowCopy( row ).title }
				</span>
				<span className={ styles.rowDesc }>
					{ rowCopy( row ).description }
				</span>
			</span>
		</span>
		<ChevronRightIcon size={ 20 } className={ styles.chevron } />
	</a>
);

const RecommendedRow = ( {
	href,
	tileClassName,
	icon,
	title,
	description,
} ) => (
	<a className={ styles.row } href={ href }>
		<span className={ styles.rowMainCentered }>
			<span className={ tileClassName } aria-hidden="true">
				{ icon }
			</span>
			<span className={ styles.rowText }>
				<span className={ styles.rowTitle }>{ title }</span>
				<span className={ styles.rowDesc }>{ description }</span>
			</span>
		</span>
		<ChevronRightIcon size={ 20 } className={ styles.chevron } />
	</a>
);

/**
 * @param {Object}   props
 * @param {boolean}  props.open    Whether the drawer is shown.
 * @param {Function} props.onClose Closes it (close button, Esc, outside click).
 */
export const OnboardingDrawer = ( { open, onClose } ) => {
	const { isLoading, isError, progress, rows, connect, planHref } =
		useOnboardingDrawer();

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			label={ __( 'Set up Durabl' ) }
			minWidth={ 520 }
			maxWidth={ 520 }
			className={ styles.panel }
			scrim
		>
			<header className={ styles.header }>
				<div className={ styles.headerMain }>
					<div className={ styles.heading }>
						<h2 className={ styles.title }>
							{ __( 'Set up Durabl' ) }
						</h2>
						<p className={ styles.subtitle }>
							{ __(
								'Complete the essential setup steps and explore additional protection'
							) }
						</p>
					</div>
					<div className={ styles.progress }>
						<span className={ styles.progressText }>
							{ sprintf(
								/* translators: 1: steps done, 2: steps in total */
								__( '%1$d of %2$d done' ),
								progress.done,
								progress.total
							) }
						</span>
						<ProgressBar
							className={ styles.track }
							fillClassName={ styles.fill }
							value={ progress.done }
							max={ progress.total }
						/>
					</div>
				</div>
				<IconButton label={ __( 'Close' ) } onClick={ onClose }>
					<XIcon size={ 20 } className={ styles.closeIcon } />
				</IconButton>
			</header>

			{ isLoading || isError ? (
				<NoData
					label={ __( 'Loading…' ) }
					isLoading={ isLoading }
					unavailable={ isError }
				/>
			) : (
				<>
					<section className={ styles.card }>
						<div className={ styles.list }>
							{ rows.map( ( row ) => (
								<StepRow key={ row.key } row={ row } />
							) ) }
						</div>
					</section>

					{ ( connect || planHref ) && (
						<section className={ styles.recommended }>
							<h3 className={ styles.recommendedTitle }>
								{ __( 'Additional protection' ) }
							</h3>
							<div
								className={ classNames(
									styles.card,
									styles.list
								) }
							>
								{ connect && (
									<RecommendedRow
										href={ connect.href }
										tileClassName={ styles.tileAccent }
										icon={ <UserRoundIcon size={ 20 } /> }
										title={ rowCopy( connect ).title }
										description={
											rowCopy( connect ).description
										}
									/>
								) }
								{ planHref && (
									<RecommendedRow
										href={ planHref }
										tileClassName={ styles.tileCaution }
										icon={ <StarIcon size={ 20 } /> }
										title={ __( 'Select a plan' ) }
										description={ __(
											'Explore additional protection features'
										) }
									/>
								) }
							</div>
						</section>
					) }
				</>
			) }
		</Drawer>
	);
};
