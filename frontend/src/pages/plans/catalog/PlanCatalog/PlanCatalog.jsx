import classNames from 'classnames';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { DataUnavailable } from 'components/DataUnavailable';
import { Note } from 'components/Note';
import { ChevronDownIcon, ChevronRightIcon } from 'assets/icons';
import { __ } from 'lib/i18n';
import { FEATURE_ICONS } from '../../lib/featureIcons';
import { ComparePlans } from '../components/ComparePlans';
import { DowngradeDialog } from '../components/DowngradeDialog';
import { Downgrade } from '../../lib/pricing';
import { useDowngrade } from './hooks/useDowngrade';
import { usePlanCatalog } from './hooks/usePlanCatalog';
import styles from './styles.module.css';

const settingsUrl =
	window.durabl?.adminUrls?.settings || 'admin.php?page=durabl-settings';

// The design's 1.3px line on a 20px icon, in lucide's 24px grid.
const ICON_STROKE = 1.56;

/**
 * The plan list (Plans design, Figma 12056:345733): a card per plan — headline over
 * the name, the price at the interval the page header's Yearly/Monthly switch
 * chose, the button over a rule, the features — and "Compare plans", at the
 * right, folding and unfolding the comparison table, which the page opens with.
 *
 * @param {Object}   props
 * @param {string}   props.interval an `Interval`
 * @param {Function} props.onSelect `( plan, { replace } ) => void` — a plan's button; `replace` when its checkout replaces the site's plans ("Switch to …"), not when it adds to them
 */
export const PlanCatalog = ( { interval, onSelect } ) => {
	const downgrade = useDowngrade();
	const {
		plans,
		ready,
		reconnect,
		reconnectHref,
		empty,
		isError,
		comparing,
		toggleCompare,
	} = usePlanCatalog( interval, {
		canDowngrade: downgrade.available,
		heldInterval: downgrade.interval,
	} );
	// "Switch to …" replaces the site's plans; "Get …" buys, "Add …" adds.
	const select = ( key ) => {
		const plan = plans.find( ( p ) => p.key === key );
		onSelect( key, { replace: Boolean( plan?.switches ) } );
	};

	return (
		<div className={ styles.catalog }>
			{ reconnect && (
				<Note fill>
					<span>
						{ __(
							"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
						) }{ ' ' }
						<a className={ styles.link } href={ reconnectHref }>
							{ __( 'Reconnect account' ) }
						</a>
					</span>
				</Note>
			) }
			{ downgrade.elsewhere && (
				<Note fill>
					{ __(
						'This site’s plan belongs to another Trafficmind account. Change it from that account.'
					) }
				</Note>
			) }
			{ downgrade.overdue && (
				<Note fill>
					<span>
						{ __(
							'Your last payment failed, so your plan cannot be changed.'
						) }{ ' ' }
						<a className={ styles.link } href={ settingsUrl }>
							{ __( 'Update your card in Settings' ) }
						</a>
					</span>
				</Note>
			) }
			{ downgrade.switching && (
				<Note fill>
					<span>
						{ downgrade.switchNote }{ ' ' }
						<Button
							variant="link"
							onClick={ downgrade.keepYearly }
							loading={ downgrade.keepingYearly }
						>
							{ __( 'Keep yearly billing' ) }
						</Button>
					</span>
				</Note>
			) }
			{ ( isError || downgrade.accountFailed ) && (
				<div className={ styles.unavailable }>
					<DataUnavailable />
				</div>
			) }
			{ empty && ! isError && (
				<Note
					description={ __(
						'Contact Trafficmind support to subscribe this site.'
					) }
					fill
				>
					{ __( 'No plans are sold in your account’s currency yet' ) }
				</Note>
			) }

			<div className={ styles.planTrack }>
				{ plans.map( ( plan ) => (
					<section
						key={ plan.key }
						id={ plan.anchor ?? undefined }
						ref={ plan.landingRef }
						className={ classNames(
							styles.plan,
							styles.planTarget,
							plan.featured && styles.featured,
							plan.landed && styles.planLanded
						) }
						aria-label={ plan.name }
					>
						<div className={ styles.planHead }>
							<div className={ styles.tagline }>
								{ plan.headline }
							</div>
							<div className={ styles.planTitle }>
								<div className={ styles.planName }>
									{ plan.name }
									{ plan.badge && (
										<Badge tone={ BadgeTones.ACCENT }>
											{ plan.badge }
										</Badge>
									) }
								</div>
								<div className={ styles.description }>
									{ plan.description }
								</div>
							</div>
						</div>
						<div className={ styles.pricing }>
							<div className={ styles.price }>
								<b>{ plan.price }</b>
								{ plan.was && (
									<s className={ styles.was }>{ plan.was }</s>
								) }
								<span>{ __( '/ month' ) }</span>
							</div>
							{ plan.note && (
								<p className={ styles.priceNote }>
									{ plan.note }
								</p>
							) }
						</div>
						<div className={ styles.ctaRow }>
							{ ! plan.addable && (
								<Button
									size="lg"
									tone={ plan.ctaTone }
									look={ plan.ctaLook }
									className={ styles.cta }
									disabled={
										! ready || plan.held || downgrade.locked
									}
									onClick={ () => select( plan.key ) }
								>
									{ plan.cta }
								</Button>
							) }
							{ plan.addable && (
								<Button
									size="lg"
									tone="accent"
									look="main"
									className={ styles.cta }
									disabled={ ! ready || downgrade.locked }
									onClick={ () =>
										onSelect( plan.key, {
											replace: false,
										} )
									}
								>
									{ plan.addCta }
								</Button>
							) }
							{ Downgrade.REMOVE === plan.downgrade?.kind && (
								<button
									type="button"
									className={ styles.removeLink }
									disabled={ ! ready }
									onClick={ () => downgrade.open( plan ) }
								>
									{ __( 'Remove' ) }
								</button>
							) }
						</div>
						<ul className={ styles.features }>
							{ plan.features.map( ( feature ) => {
								const Icon = FEATURE_ICONS[ feature.icon ];
								return (
									<li
										key={ feature.text }
										className={ styles.feature }
									>
										<Icon
											size={ 20 }
											strokeWidth={ ICON_STROKE }
											className={ styles.featureIcon }
											aria-hidden="true"
										/>
										<span>{ feature.text }</span>
									</li>
								);
							} ) }
						</ul>
					</section>
				) ) }
			</div>

			{ /* A catalog selling nothing has no plans to compare: the table's
			     columns would be empty and its labels fall out of place. */ }
			{ ! empty && ! reconnect && (
				<button
					type="button"
					className={ styles.compareLink }
					aria-expanded={ comparing }
					aria-controls="durabl-compare-plans"
					onClick={ toggleCompare }
				>
					{ __( 'Compare plans' ) }
					{ /* Design: "›" while folded, "⌄" while open. */ }
					{ comparing ? (
						<ChevronDownIcon
							size={ 20 }
							strokeWidth={ ICON_STROKE }
							aria-hidden="true"
						/>
					) : (
						<ChevronRightIcon
							size={ 20 }
							strokeWidth={ ICON_STROKE }
							aria-hidden="true"
						/>
					) }
				</button>
			) }

			{ comparing && ! empty && ! reconnect && (
				<ComparePlans
					id="durabl-compare-plans"
					plans={ plans }
					interval={ interval }
					ready={ ready && ! downgrade.locked }
					onSelect={ select }
				/>
			) }
			<DowngradeDialog downgrade={ downgrade } />
		</div>
	);
};
