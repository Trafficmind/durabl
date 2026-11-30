import { createInterpolateElement } from '@wordpress/element';

import { __, sprintf } from 'lib/i18n';
import {
	CopyLucideIcon,
	GiftIcon,
	SwissFlagIcon,
	TicketIcon,
} from 'assets/icons';

import { SAMPLE_CODE } from '../../content';

import styles from './styles.module.css';

// The location the third screen shows as connected (sample).
const SAMPLE_IP = '85.124.132.127';

/*
 * The ApexGuard app as the how-to draws it: decorative, so the caller hides
 * them from assistive technology, and painted in ApexGuard's palette
 * (`--tmc-color-apexguard-*`) rather than ours.
 */

/** Step 1: the bottom of a phone showing a free month and its code. */
export const ChooseScreen = () => (
	<div className={ styles.phone }>
		<span className={ styles.giftDisc }>
			<GiftIcon size={ 20 } strokeWidth={ 2 } />
		</span>
		<span className={ styles.freeMonth }>
			{ createInterpolateElement( __( '1 month <free>free</free>' ), {
				free: <span className={ styles.free } />,
			} ) }
		</span>
		<span className={ styles.codeLine }>
			{ __( 'Promo code' ) }
			<span className={ styles.mono }>{ SAMPLE_CODE }</span>
		</span>
		<span className={ styles.copyButton }>
			<CopyLucideIcon size={ 14 } strokeWidth={ 2 } />
			{ __( 'Copy code' ) }
		</span>
	</div>
);

/** Step 2: the top of a tablet with the redeem form filled in. */
export const RedeemScreen = () => (
	<div className={ styles.tablet }>
		<span className={ styles.redeemHead }>
			<span className={ styles.ticketTile }>
				<TicketIcon size={ 14 } strokeWidth={ 1.8 } />
			</span>
			<span className={ styles.redeemTitle }>
				{ createInterpolateElement(
					__( 'Redeem <accent>promo code</accent>' ),
					{ accent: <span className={ styles.accent } /> }
				) }
			</span>
		</span>
		<span className={ styles.redeemHint }>
			{ __( 'Enter your code to activate one month of VPN access' ) }
		</span>
		<span className={ styles.redeemField }>
			<span className={ styles.redeemCode }>{ SAMPLE_CODE }</span>
			<span className={ styles.redeemButton }>{ __( 'Redeem' ) }</span>
		</span>
	</div>
);

/** Step 3: the app connected to a Swiss server. */
export const ConnectScreen = () => (
	<div className={ styles.bezel }>
		<div className={ styles.panel }>
			<span className={ styles.location }>
				<SwissFlagIcon size={ 32 } />
				<span className={ styles.locationText }>
					<span className={ styles.country }>
						{ __( 'Switzerland' ) }
					</span>
					<span className={ styles.address }>
						{ sprintf(
							/* translators: %s: an IP address. */
							__( 'IP: %s' ),
							SAMPLE_IP
						) }
					</span>
				</span>
			</span>
			<span className={ styles.connect }>{ __( 'Connect' ) }</span>
		</div>
	</div>
);
