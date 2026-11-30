import { __, sprintf } from 'lib/i18n';

import { PageCard } from 'components/PageCard';
import { Toggle } from 'components/Toggle';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { DataUnavailable } from 'components/DataUnavailable';
import { IconTile } from 'components/IconTile';
import {
	Clock4Icon,
	NetworkIcon,
	RotateCcwIcon,
	ServerIcon,
} from 'assets/icons';
import { Stepper } from '../Instructions';
import { useOriginProtection } from './hooks/useOriginProtection';
import { OriginLock } from './OriginLock';
import { OriginMessage } from './OriginMessage';
import {
	ACTION_INSTALL,
	ACTION_ROLLBACK,
	ProxyNotices,
	SERVER_APACHE,
	SERVER_NGINX,
} from './originProtectionConfig';
import { originProtectionSteps } from './originProtectionSteps';

import styles from './styles.module.css';

// Product names, not sentences — nothing to translate.
const SERVER_TABS = [
	{ key: SERVER_NGINX, label: 'nginx' },
	{ key: SERVER_APACHE, label: 'Apache' },
];

const ACTION_TABS = [
	{ key: ACTION_INSTALL, label: __( 'Install' ) },
	{ key: ACTION_ROLLBACK, label: __( 'Roll back' ) },
];

// What the card says about the proxy, per `proxyNotice()`. Only the two "not
// served" notices are warnings; the network one is shown when the main host is
// proxied but other hosts of the network are not: the rules would close those
// sites too.
const PROXY_NOTICE = {
	[ ProxyNotices.HOSTS_NOT_SERVED ]: ( hosts ) => (
		<OriginMessage>
			{ sprintf(
				/* translators: %s: host names of the network's sites */
				__(
					'Some sites of this network are not served through Trafficmind: %s. The rules apply to every site on this server, so these sites would stop opening. Do not install this protection until every site is proxied.'
				),
				hosts
			) }
		</OriginMessage>
	),
	[ ProxyNotices.SERVED ]: () => (
		<p className={ styles.status }>
			{ __(
				'This domain is served through Trafficmind. After you complete the steps, only Trafficmind can reach your server over HTTP and HTTPS.'
			) }
		</p>
	),
	[ ProxyNotices.UNKNOWN ]: () => (
		<p className={ styles.status }>
			{ __(
				'The Trafficmind connection status is not known yet. Install this protection only once the domain is served through Trafficmind.'
			) }
		</p>
	),
	[ ProxyNotices.NOT_SERVED ]: () => (
		<OriginMessage>
			{ __(
				'This domain is not currently routed through Trafficmind. Do not enable origin protection. If it is already installed, roll back the changes to restore access.'
			) }
		</OriginMessage>
	),
};

// One precaution before the steps: its icon and its text.
const Precaution = ( { Icon, children } ) => (
	<li className={ styles.precaution }>
		<IconTile size="sm" scaleIcon={ false }>
			<Icon size={ 20 } strokeWidth={ 1.5 } />
		</IconTile>
		<span className={ styles.precautionText }>{ children }</span>
	</li>
);

// A manual, not a switch: the plugin never touches the webserver. The operator
// picks their server and runs the steps, and the rollback half is always one
// tab away — an allowlist left in place once the edge stops forwarding takes
// the site offline. Its tab sits behind no subscription gate for that reason:
// a lapsed plan must not disable the way back. The one switch, in the card's
// header, is the plugin's own PHP-level lock (Figma 11292:96830).
export const OriginProtection = ( { proxyState, host } ) => {
	const {
		lock,
		notice,
		bypassingList,
		multipleHosts,
		server,
		setServer,
		action,
		setAction,
		showRangesError,
		showRangesMissing,
		showSteps,
		showNotes,
		cfg,
	} = useOriginProtection( { proxyState, host } );

	return (
		<PageCard
			title={ __( 'Restrict direct access to your origin server' ) }
			subtitle={ __(
				'Prevent requests from bypassing Trafficmind protection by connecting directly to your origin server’s IP address.'
			) }
			subtitleClassName={ styles.subtitle }
			persistentActions={
				<Toggle
					active={ lock.enabled }
					unknown={ lock.unknown }
					disabled={ lock.unknown || lock.pending }
					onClick={ lock.toggle }
					label={ __( 'Block direct requests in WordPress' ) }
				/>
			}
		>
			<div className={ styles.body }>
				<OriginLock lock={ lock } />

				{ PROXY_NOTICE[ notice ]( bypassingList ) }

				<div className={ styles.controls }>
					<HeaderSwitcher
						tabs={ SERVER_TABS }
						activeKey={ server }
						onSelect={ setServer }
						label={ __( 'Web server' ) }
					/>
					<HeaderSwitcher
						tabs={ ACTION_TABS }
						activeKey={ action }
						onSelect={ setAction }
						label={ __( 'Install or roll back' ) }
					/>
				</div>

				{ /* The read's failure is the page banner's to explain. */ }
				{ showRangesError && (
					<p className={ styles.status }>
						<DataUnavailable />
					</p>
				) }
				{ showRangesMissing && (
					<OriginMessage>
						{ __(
							'The list of Trafficmind IP addresses has not been received yet. Try again later.'
						) }
					</OriginMessage>
				) }

				{ showNotes && (
					<div className={ styles.precautions }>
						<p className={ styles.precautionsTitle }>
							{ __( 'Before you start' ) }
						</p>
						<ul className={ styles.precautionList }>
							<Precaution Icon={ Clock4Icon }>
								{ __(
									'Allow sufficient time for DNS changes to propagate before enabling origin protection. Visitors still using the previous route may otherwise be blocked. Confirm you have SSH or hosting access for rollback.'
								) }
							</Precaution>
							<Precaution Icon={ ServerIcon }>
								{ __(
									'If your hosting provider uses a reverse proxy or load balancer, origin requests may all arrive from its IP address. These rules could block legitimate traffic. Coordinate access restrictions with your hosting provider.'
								) }
							</Precaution>
							{ multipleHosts && (
								<Precaution Icon={ NetworkIcon }>
									{ __(
										'This network runs on several host names. The .htaccess file and usually the nginx server blocks are shared by all of its sites, so the rules close every site at once. Install them only while every site of the network is served through Trafficmind.'
									) }
								</Precaution>
							) }
							<Precaution Icon={ RotateCcwIcon }>
								{ __(
									'WordPress may make internal requests for scheduled tasks and Site Health. Localhost is already allowed. If PHP or internal requests originate from another host or container, add the corresponding trusted address to avoid interrupting these functions.'
								) }
							</Precaution>
						</ul>
					</div>
				) }

				{ showSteps && (
					<Stepper
						steps={ originProtectionSteps( server, action, cfg ) }
					/>
				) }
			</div>
		</PageCard>
	);
};
