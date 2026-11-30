import classNames from 'classnames';
import { __, _n, sprintf } from 'lib/i18n';
import { SyncKeys } from 'lib/statusStrip';
import {
	ArrowRightLeftIcon,
	BanIcon,
	CreditCardIcon,
	KeyIcon,
	ShieldBanIcon,
	ShieldCheckIcon,
} from 'assets/icons';
import { Badge } from 'components/Badge';
import { Button } from 'components/Button';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { NoData } from 'components/NoData';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { CardMenu } from '../CardMenu';
import { SubscriptionList, TONE_CLASS } from './SubscriptionList';
import { SubscriptionDialogsView } from './SubscriptionDialogs';
import { UpdateCardDialog } from './UpdateCardDialog';
import { useSubscriptionCard } from './hooks/useSubscriptionCard';
import styles from './styles.module.css';

const LOADING = __( 'Loading…' );

// Keeps the empty and loading states clear of the footer.
const EMPTY_HEIGHT = 72;

// The empty plan list: the account has no plans, no account is connected yet
// to read them from, or the connection cannot be used until it is repaired
// (`emptyKey`).
const EMPTY_TEXT = {
	empty: __( 'There are no subscriptions in your account yet' ),
	notConnected: __( 'Connect your account to view available subscriptions' ),
	unusable: __(
		'Your subscriptions show here once the account connection works again'
	),
};

// "Activate protection →" on the activation banner moves focus here and
// highlights the card.
export const SUBSCRIPTION_CARD_ID = 'tm-settings-subscription';

const RowMenu = ( { card, row } ) => {
	const actions = card.rowActions( row );
	const items = [
		actions.canCancel && {
			key: 'cancel',
			label: __( 'Cancel subscription' ),
			icon: <BanIcon size={ 16 } />,
			onClick: () => card.openCancel( row.id ),
			danger: true,
		},
		actions.canResume && {
			key: 'resume',
			label: __( 'Resume subscription' ),
			icon: <ArrowRightLeftIcon size={ 16 } />,
			onClick: () => card.resume( row.id ),
		},
		actions.canActivate && {
			key: 'activate',
			label: __( 'Activate on this site' ),
			icon: <ShieldCheckIcon size={ 16 } />,
			onClick: () => card.assign( row.id ),
		},
	].filter( Boolean );

	if ( ! items.length ) {
		return null;
	}

	return (
		<RowActionsMenu
			label={ __( 'More actions' ) }
			items={ items }
			disabled={ card.busy }
		/>
	);
};

// When the installation last synced with Trafficmind, one whole sentence per
// bucket (`syncNote()`), looked up rather than chosen by a ternary.
const SYNC_STATE_TEXT = {
	[ SyncKeys.PENDING ]: __( 'Waiting for the first sync with Trafficmind' ),
	[ SyncKeys.NEVER_STALE ]: __( 'No sync with Trafficmind since connecting' ),
};

const SYNC_AGE_TEXT = {
	now: () => __( 'Last sync: just now' ),
	minute: ( count ) =>
		sprintf(
			/* translators: %d: minutes since the last sync with Trafficmind */
			_n(
				'Last sync: %d minute ago',
				'Last sync: %d minutes ago',
				count
			),
			count
		),
	hour: ( count ) =>
		sprintf(
			/* translators: %d: hours since the last sync with Trafficmind */
			_n( 'Last sync: %d hour ago', 'Last sync: %d hours ago', count ),
			count
		),
	yesterday: () => __( 'Last sync: yesterday' ),
	day: ( count ) =>
		sprintf(
			/* translators: %d: days since the last sync with Trafficmind */
			_n( 'Last sync: %d day ago', 'Last sync: %d days ago', count ),
			count
		),
};

const syncText = ( sync ) =>
	SYNC_STATE_TEXT[ sync.key ] ??
	( SYNC_AGE_TEXT[ sync.unit ] ?? SYNC_AGE_TEXT.day )( sync.count );

const Header = ( { subtitle, sync, divided = false, children } ) => (
	<div
		className={ classNames(
			styles.header,
			divided && styles.headerDivided
		) }
	>
		<div className={ styles.heading }>
			<h2 className={ styles.title }>{ __( 'Subscription' ) }</h2>
			{ subtitle && <p className={ styles.subtitle }>{ subtitle }</p> }
		</div>
		{ ( sync || children ) && (
			<div className={ styles.headerAside }>
				{ sync && (
					<span
						className={ classNames(
							styles.sync,
							sync.warn && styles.syncWarn
						) }
					>
						{ syncText( sync ) }
					</span>
				) }
				{ children }
			</div>
		) }
	</div>
);

const Picker = ( { card } ) => (
	<>
		<Header
			subtitle={ __(
				'Select a subscription to activate protection for this site'
			) }
			sync={ card.sync }
		/>
		<DisabledFieldset disabled={ card.locked }>
			<div className={ styles.body }>
				{ card.subscriptions.length ? (
					<SubscriptionList
						name="tm-settings-subscription"
						rows={ card.subscriptions }
						selectedId={ card.selectedId }
						onSelect={ card.select }
						disabled={ card.busy }
						renderMenu={ ( row ) => (
							<RowMenu card={ card } row={ row } />
						) }
					/>
				) : (
					<NoData
						height={ EMPTY_HEIGHT }
						isLoading={ card.isLoading }
						unavailable={ card.isError }
						label={ EMPTY_TEXT[ card.emptyKey ] }
					/>
				) }
			</div>
			<div className={ styles.footer }>
				<button
					type="button"
					className={ styles.keyLink }
					onClick={ card.openLicenseKey }
				>
					<KeyIcon size={ 20 } />
					{ __( 'Have a license key?' ) }
				</button>
				<span className={ styles.footerActions }>
					<Button variant="subtle" onClick={ card.buy }>
						{ __( 'Select a plan' ) }
					</Button>
					<Button
						onClick={ card.activateSelected }
						disabled={ ! card.canActivateSelected || card.busy }
						loading={ card.assigning }
					>
						{ __( 'Activate on this site' ) }
					</Button>
				</span>
			</div>
		</DisabledFieldset>
	</>
);

const Active = ( { card } ) => {
	const menu = card.stale
		? []
		: [
				card.canManagePlan && {
					key: 'manage',
					label: __( 'Manage' ),
					Icon: CreditCardIcon,
					onClick: card.manage,
				},
				card.canUpdateCard && {
					key: 'card',
					label: __( 'Update card' ),
					Icon: CreditCardIcon,
					onClick: () => card.openUpdateCard(),
				},
				card.canCancelSwitch && {
					key: 'keep-yearly',
					label: __( 'Cancel switch to monthly' ),
					Icon: ArrowRightLeftIcon,
					onClick: card.cancelSwitch,
				},
				card.ownsConnection && {
					key: 'switch',
					label: __( 'Switch subscription' ),
					Icon: ArrowRightLeftIcon,
					onClick: card.openSwitch,
				},
				card.canResumePlan && {
					key: 'resume',
					label: __( 'Resume subscription' ),
					Icon: ArrowRightLeftIcon,
					onClick: card.resumePlan,
				},
				card.canCancelPlan && {
					key: 'cancel',
					label: __( 'Cancel subscription' ),
					Icon: BanIcon,
					onClick: card.cancelPlan,
					danger: true,
				},
				card.ownsConnection && {
					key: 'deactivate',
					label: __( 'Deactivate on this site' ),
					Icon: ShieldBanIcon,
					onClick: card.openDeactivate,
					danger: true,
				},
		  ].filter( Boolean );

	return (
		<>
			<Header
				subtitle={ __( 'The plan protecting this site' ) }
				sync={ card.sync }
				divided
			>
				{ menu.length > 0 && (
					<CardMenu
						label={ __( 'Subscription actions' ) }
						disabled={ card.busy }
						items={ menu }
					/>
				) }
			</Header>
			<div className={ styles.planRow }>
				<span
					className={ classNames(
						styles.planTile,
						! card.binding.isLive && styles.planTileOff
					) }
					aria-hidden="true"
				>
					<ShieldCheckIcon size={ 20 } strokeWidth={ 1.56 } />
				</span>
				<div className={ styles.planText }>
					<span className={ styles.planName }>
						<span className={ styles.planLabel }>
							{ card.binding.plan ?? __( 'Subscription' ) }
						</span>
						{ card.binding.statusLabel && (
							<Badge
								className={ classNames(
									styles.badge,
									TONE_CLASS[ card.binding.statusTone ] ??
										styles.toneNeutral
								) }
							>
								{ card.binding.statusLabel }
							</Badge>
						) }
					</span>
					{ card.meta && (
						<span className={ styles.planMeta }>{ card.meta }</span>
					) }
				</div>
			</div>
		</>
	);
};

/**
 * General's Subscription card (Settings design): the account's plans to choose
 * one for this site, or the plan protecting it with its menu, and the switch,
 * deactivation and licence key dialogs. Before the account is connected (or
 * while the connection needs a reconnect) the picker shows with its actions
 * inert, under the activation banner.
 *
 * @param {Object}  props
 * @param {boolean} [props.landed] the activation banner just sent focus here — highlight it
 */
export const SubscriptionCard = ( { landed = false } ) => {
	const card = useSubscriptionCard();

	return (
		<section
			id={ SUBSCRIPTION_CARD_ID }
			tabIndex={ -1 }
			className={ classNames(
				styles.card,
				styles.landingTarget,
				landed && styles.landed
			) }
			aria-label={ __( 'Subscription' ) }
		>
			{ /* Until the account answers, which view applies is not known:
			     a plan list here would offer a site that has a plan to buy one. */ }
			{ card.binding && <Active card={ card } /> }
			{ ! card.binding && card.isLoading && (
				<>
					<Header />
					<div className={ styles.body }>
						<NoData
							height={ EMPTY_HEIGHT }
							isLoading
							label={ LOADING }
						/>
					</div>
				</>
			) }
			{ ! card.binding && ! card.isLoading && <Picker card={ card } /> }
			<SubscriptionDialogsView card={ card } />
			<UpdateCardDialog update={ card.updateCard } />
		</section>
	);
};
