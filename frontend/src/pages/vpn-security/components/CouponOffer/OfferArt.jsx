import { __, sprintf } from 'lib/i18n';
import { ApexGuardMarkIcon, TagsIcon } from 'assets/icons';
import offerGlobe from 'assets/illustrations/vpn-security/offer-globe.svg';
import { Flag } from 'components/Flag';

import styles from './styles.module.css';

// The server the illustration's phone is connected to (sample).
const SAMPLE_LATENCY_MS = 18;

/**
 * The offer's illustration (Figma 10595:69666): a phone running ApexGuard
 * against a faint globe, the server it reached, and the count of coupons left
 * (Figma 10595:69696). Decorative but for the count, which is the one fact in
 * it and stays readable.
 *
 * @param {Object}  props
 * @param {?string} props.left  "3 of 5 left", null until the panel has answered
 * @param {string}  props.terms "5 coupons · 1 month each"
 */
export const OfferArt = ( { left, terms } ) => (
	<div className={ styles.art }>
		<div className={ styles.scene } aria-hidden="true">
			<img
				src={ offerGlobe }
				alt=""
				width="171"
				height="171"
				className={ styles.globe }
			/>
			<div className={ styles.phone }>
				<span className={ styles.server }>
					<span className={ styles.serverPing }>
						{ sprintf(
							/* translators: %d: a server's latency in milliseconds. */
							__( '%d ms' ),
							SAMPLE_LATENCY_MS
						) }
					</span>
					<span className={ styles.serverPlace }>
						<Flag code="DE" size={ 14 } />
						{ __( 'Munich, Germany' ) }
					</span>
				</span>
				<span className={ styles.app }>
					<ApexGuardMarkIcon size={ 34 } />
					<span className={ styles.appName }>
						{ __( 'ApexGuard VPN' ) }
					</span>
					<span className={ styles.appSwitch }>
						<span className={ styles.appKnob } />
					</span>
				</span>
			</div>
		</div>
		<div className={ styles.count }>
			{ left && (
				<span className={ styles.countHead }>
					<span className={ styles.countPill }>
						<TagsIcon
							size={ 20 }
							strokeWidth={ 1.44 }
							className={ styles.tags }
						/>
						{ left }
					</span>
				</span>
			) }
			<span className={ styles.countTerms }>{ terms }</span>
		</div>
	</div>
);
