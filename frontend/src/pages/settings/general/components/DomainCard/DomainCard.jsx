import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { FeatureKeys } from 'lib/featureKeys';
import { useAddonFor } from 'hooks/useAddonCatalog';
import { GlobeIcon, LinkIcon, RefreshCcwIcon, UnlinkIcon } from 'assets/icons';
import { Badge } from 'components/Badge';
import { NoData } from 'components/NoData';
import { Button } from 'components/Button';
import { CopyButton } from 'components/CopyButton';
import { ConfirmModal } from 'components/ConfirmModal';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { PageModal } from 'components/PageModal';
import { TextInput } from 'components/TextInput';
import { DIALOG_CLASS, DialogClose } from '../../../components/DialogClose';
import { CardMenu } from '../CardMenu';
import { TONE_CLASS } from '../SubscriptionCard/SubscriptionList';
import { useDomainCard } from './hooks/useDomainCard';
import styles from './styles.module.css';

// Where the activation banner's "Finish domain setup" lands.
export const DOMAIN_CARD_ID = 'tm-settings-domain';

const LINK_LABEL = {
	idle: __( 'Link domain' ),
	pending: __( 'Linking…' ),
};

const UNLINK_LABEL = {
	idle: __( 'Unlink domain' ),
	pending: __( 'Unlinking…' ),
};

const state = ( pending ) => ( pending ? 'pending' : 'idle' );

const LOADING = __( 'Loading…' );

const TITLE = {
	link: __( 'Domain' ),
	linked: __( 'Subscription' ),
};

const Header = ( { title, subtitle, children } ) => (
	<div className={ classNames( styles.header, styles.headerDivided ) }>
		<div className={ styles.heading }>
			<h2 className={ styles.title }>{ title }</h2>
			<p className={ styles.subtitle }>{ subtitle }</p>
		</div>
		{ children }
	</div>
);

// Inert until a link would be accepted: before the account is connected, and on
// a plan without the edge capability. The activation banner above names the
// step left in both cases, so the card offers no call to action of its own.
const LinkForm = ( { card } ) => (
	<>
		<Header
			title={ TITLE.link }
			subtitle={ __(
				'Route site traffic through the Trafficmind edge network'
			) }
		/>
		<DisabledFieldset disabled={ card.locked }>
			<form
				ref={ card.linking.formRef }
				className={ styles.form }
				onSubmit={ card.submitLink }
			>
				<TextInput
					value={ card.linking.domain }
					onChange={ card.linking.setDomain }
					placeholder="example.com"
					ariaLabel={ __( 'Domain' ) }
					invalid={ card.linking.domainInvalid }
					disabled={ card.linking.linking }
				/>
				<Button
					type="submit"
					className={ styles.linkButton }
					icon={ <LinkIcon size={ 16 } /> }
					disabled={ card.linkDisabled }
					loading={ card.linking.linking }
				>
					{ LINK_LABEL[ state( card.linking.linking ) ] }
				</Button>
			</form>
		</DisabledFieldset>
	</>
);

const Linked = ( { card } ) => (
	<>
		<Header title={ TITLE.linked } subtitle={ card.subtitle }>
			<span className={ styles.actions }>
				{ card.dnsUrl && (
					<Button variant="secondary" href={ card.dnsUrl }>
						{ __( 'DNS records' ) }
					</Button>
				) }
				{ card.sslUrl && (
					<Button variant="secondary" href={ card.sslUrl }>
						{ __( 'SSL/TLS' ) }
					</Button>
				) }
				<CardMenu
					label={ __( 'Domain actions' ) }
					disabled={ card.menuDisabled }
					items={ [
						{
							key: 'recheck',
							label: __( 'Recheck nameservers' ),
							Icon: RefreshCcwIcon,
							strokeWidth: 1.3,
							onClick: card.recheck,
						},
						card.canUnlink && {
							key: 'unlink',
							label: __( 'Unlink domain' ),
							Icon: UnlinkIcon,
							onClick: card.openUnlink,
							danger: true,
						},
					].filter( Boolean ) }
				/>
			</span>
		</Header>
		{ card.read ? (
			<div className={ styles.row }>
				<span
					className={ classNames(
						styles.tile,
						'on' !== card.statusTone && styles.tileOff
					) }
					aria-hidden="true"
				>
					<GlobeIcon size={ 20 } strokeWidth={ 1.56 } />
				</span>
				<div className={ styles.text }>
					<span className={ styles.name }>
						<span className={ styles.host }>{ card.host }</span>
						{ 'on' !== card.statusTone && (
							<Badge
								className={ classNames(
									styles.badge,
									TONE_CLASS[ card.statusTone ]
								) }
							>
								{ card.statusLabel }
							</Badge>
						) }
					</span>
					{ ( card.nameservers || card.linkedOn ) && (
						<span className={ styles.meta }>
							{ [ card.nameservers, card.linkedOn ]
								.filter( Boolean )
								.join( ' · ' ) }
						</span>
					) }
				</div>
			</div>
		) : (
			<div className={ styles.row }>
				<NoData
					isLoading={ card.loading }
					unavailable={ card.unavailable }
					label={ card.loading ? LOADING : undefined }
				/>
			</div>
		) }
		{ card.delegateTo.length > 0 && (
			<div className={ styles.setup }>
				<p className={ styles.setupText }>
					{ sprintf(
						/* translators: %s: the linked zone, e.g. "example.com" */
						__(
							'At your domain registrar, replace the nameservers of %s with these. The change can take up to 48 hours; then choose Recheck nameservers.'
						),
						card.zone
					) }
				</p>
				<ul className={ styles.nameservers }>
					{ card.delegateTo.map( ( name ) => (
						<li key={ name } className={ styles.nameserver }>
							<span className={ styles.nameserverName }>
								{ name }
							</span>
							<CopyButton
								text={ name }
								label={ sprintf(
									/* translators: %s: a nameserver, e.g. "ns1.example.net" */
									__( 'Copy %s' ),
									name
								) }
							/>
						</li>
					) ) }
				</ul>
			</div>
		) }
		{ card.unchecked && (
			<div className={ styles.setup }>
				<p className={ styles.setupText }>
					{ __(
						'The domain setup has not been checked yet. Choose Recheck nameservers to run the check.'
					) }
				</p>
			</div>
		) }
		{ card.proxyRecordLeft && (
			<div className={ styles.setup }>
				<p className={ styles.setupText }>
					{ sprintf(
						/* translators: %s: the linked host, e.g. "example.com" */
						__(
							'Add a DNS record for %s with Proxy status on, then choose Recheck nameservers.'
						),
						card.host
					) }{ ' ' }
					{ card.dnsUrl && (
						<a className={ styles.dialogLink } href={ card.dnsUrl }>
							{ __( 'Open DNS records' ) }
						</a>
					) }
				</p>
			</div>
		) }
	</>
);

/**
 * General's Domain card (Settings design): the domain to link (inert until a
 * plan with the edge capability is active), or the linked domain with its menu
 * and the Unlink dialog.
 */
export const DomainCard = () => {
	const card = useDomainCard();
	// The add-on granting `edge`, named in the lapsed unlink warning.
	const edgeAddon = useAddonFor( card.lapsed ? FeatureKeys.EDGE : null );

	return (
		<section
			id={ DOMAIN_CARD_ID }
			tabIndex={ -1 }
			className={ styles.card }
			aria-label={ __( 'Domain' ) }
		>
			{ card.linked ? (
				<Linked card={ card } />
			) : (
				<LinkForm card={ card } />
			) }

			<PageModal
				open={ card.unlinkOpen }
				onClose={ card.closeUnlink }
				width="min(532px, 92vw)"
				className={ DIALOG_CLASS }
				title={ sprintf(
					/* translators: %s: the linked domain, e.g. "example.com" */
					__( 'Unlink %s?' ),
					card.host
				) }
				submitLabel={ UNLINK_LABEL[ state( card.unlinking ) ] }
				submitVariant="danger"
				buttonSize="lg"
				onSubmit={ card.unlink }
				busy={ card.unlinking }
			>
				<DialogClose
					onClose={ card.closeUnlink }
					disabled={ card.unlinking }
				/>
				<p className={ styles.dialogText }>
					{ sprintf(
						/* translators: %s: the linked domain, e.g. "example.com" */
						__(
							'The Trafficmind edge network stops serving %s and visitors reach your server directly'
						),
						card.host
					) }
				</p>
				{ /* A zone held without the edge capability: a successful unlink
				     clears the zone id, after which the records can no longer be
				     read or exported and linking again needs that capability. */ }
				{ card.lapsed && (
					<p className={ styles.dialogText }>
						{ edgeAddon
							? sprintf(
									/* translators: %s: add-on name, e.g. "Edge Protection". */
									__(
										'Without the %s add-on, unlinking ends your access to this zone’s DNS records: after that they can no longer be viewed or exported, and linking the domain again needs that add-on. Export the DNS records first if you still need them.'
									),
									edgeAddon.name
							  )
							: __(
									'Without a plan that includes the edge network, unlinking ends your access to this zone’s DNS records: after that they can no longer be viewed or exported, and linking the domain again needs a plan that includes it. Export the DNS records first if you still need them.'
							  ) }{ ' ' }
						{ card.dnsUrl && (
							<a
								className={ styles.dialogLink }
								href={ card.dnsUrl }
							>
								{ __( 'Open DNS records' ) }
							</a>
						) }
					</p>
				) }
			</PageModal>

			<ConfirmModal
				open={ card.linking.confirming }
				title={ __( 'Add the domain anyway?' ) }
				confirmLabel={ __( 'Add anyway' ) }
				busy={ card.linking.linking }
				onConfirm={ card.linking.force }
				onCancel={ card.linking.cancelForce }
			>
				{ card.linking.unverifiedReason ||
					__(
						'Durabl could not confirm that this domain points to this site'
					) }
			</ConfirmModal>
		</section>
	);
};
