import { __, sprintf } from 'lib/i18n';

import { OriginMessage } from './OriginMessage';

import styles from './styles.module.css';

// Translated up front: the other wording is a `sprintf()`, and the two are
// chosen by whether a reason is left to add.
const PAUSED_ALONE = __( 'Switched on, but not blocking anything right now' );

/**
 * What the origin lock has to say, under the card's header that holds its
 * switch: the hosts it checks, a refused switch, plain HTTP to the edge, and a
 * lock switched on but not in force. The switch the plugin enforces itself, in
 * PHP; unlike the manual below it changes nothing on the server.
 *
 * @param {Object} props
 * @param {Object} props.lock `useOriginLock()`'s state
 */
export const OriginLock = ( { lock } ) => {
	const { refusal, paused, pausedReason, plainHttp, hostsText } = lock;

	return (
		<>
			{ hostsText && <p className={ styles.status }>{ hostsText }</p> }
			{ refusal && <OriginMessage>{ refusal }</OriginMessage> }
			{ plainHttp && (
				<OriginMessage>
					{ __(
						'Trafficmind reaches this server over plain HTTP (SSL mode Flexible), so the signatures that prove a request came through Trafficmind travel unencrypted and can be captured and reused. Switch the SSL mode to Full (strict).'
					) }
				</OriginMessage>
			) }
			{ ! refusal && paused && (
				<OriginMessage>
					{ pausedReason
						? sprintf(
								/* translators: %s: why the lock is not in force */
								__(
									'Switched on, but not blocking anything right now. %s'
								),
								pausedReason
						  )
						: PAUSED_ALONE }
				</OriginMessage>
			) }
		</>
	);
};
