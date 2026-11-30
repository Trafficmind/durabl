import { createInterpolateElement } from '@wordpress/element';
import classNames from 'classnames';
import { __, _n, sprintf } from 'lib/i18n';
import {
	ArrowRightIcon,
	EyeOffIcon,
	GiftClassicIcon,
	GlobeLockIcon,
	InfinityIcon,
	XIcon,
} from 'assets/icons';

import { Button } from 'components/Button';

import { useVpnPromoBanner } from './hooks/useVpnPromoBanner';
import styles from './styles.module.css';

/**
 * Names the `complementary` landmark. A constant is enough: one banner mounts
 * per root, and one root per page.
 */
const TITLE_ID = 'tm-vpn-promo-banner-title';

/**
 * The ApexGuard VPN promo banner every admin page opens with (Figma
 * 12389:432309): a card floating in the screen's bottom-right corner over the
 * page, with no backdrop. Its artwork is a painted sky under three image layers
 * — the hills, the "VPN" lettering and the ApexGuard logo; the close button, the
 * three features, the coupon line and the call to action are live markup over
 * and under it. The whole card follows the call to action (the stylesheet
 * stretches its link over the card); only the close button sits above it.
 *
 * Icon strokes are Figma's, converted to the 24px grid the lucide icons draw on
 * (Figma's width × 24 ÷ its icon size).
 */
export const VpnPromoBanner = () => {
	const { open, layers, ctaUrl, coupons, handleClose, handleTry } =
		useVpnPromoBanner();

	const couponsTitle = createInterpolateElement(
		sprintf(
			/* translators: %d: free ApexGuard VPN coupons the plan includes, one month each. */
			_n(
				'<strong>%d free</strong> VPN coupon',
				'<strong>%d free</strong> VPN coupons',
				coupons
			),
			coupons
		),
		{ strong: <strong className={ styles.strong } /> }
	);

	const noLogs = createInterpolateElement(
		__( 'Strict <strong>no-logs</strong>' ),
		{
			strong: <strong className={ styles.strong } />,
		}
	);

	return (
		// Hidden rather than unmounted once dismissed: the call to action must stay
		// in the document for the navigation its click started.
		<aside
			className={ styles.banner }
			aria-labelledby={ TITLE_ID }
			hidden={ ! open }
		>
			<div className={ styles.hero }>
				{ layers.map( ( layer ) => (
					<img
						key={ layer.key }
						className={ classNames(
							styles.layer,
							styles[ layer.key ]
						) }
						src={ layer.url }
						alt=""
						width={ layer.width }
						height={ layer.height }
						draggable={ false }
					/>
				) ) }
				<h2 className={ styles.srOnly } id={ TITLE_ID }>
					{ __( 'ApexGuard VPN' ) }
				</h2>
				<button
					type="button"
					className={ styles.close }
					aria-label={ __( 'Close' ) }
					onClick={ handleClose }
				>
					<XIcon
						size={ 20 }
						strokeWidth={ 1.92 }
						aria-hidden="true"
					/>
				</button>
				<ul className={ styles.features }>
					<li className={ styles.feature }>
						<span
							className={ classNames(
								styles.featureIcon,
								styles.privacy
							) }
						>
							<EyeOffIcon
								size={ 22 }
								strokeWidth={ 1.745 }
								aria-hidden="true"
							/>
						</span>
						<span>{ noLogs }</span>
					</li>
					<li className={ styles.feature }>
						<span
							className={ classNames(
								styles.featureIcon,
								styles.devices
							) }
						>
							<InfinityIcon size={ 28 } aria-hidden="true" />
						</span>
						<span>{ __( 'Unlimited devices' ) }</span>
					</li>
					<li className={ styles.feature }>
						<span
							className={ classNames(
								styles.featureIcon,
								styles.certified
							) }
						>
							<GlobeLockIcon
								size={ 22 }
								strokeWidth={ 1.418 }
								aria-hidden="true"
							/>
						</span>
						<span>{ __( 'ISO 27001 certified' ) }</span>
					</li>
				</ul>
			</div>
			<div className={ styles.footer }>
				<div className={ styles.coupon }>
					<span className={ styles.gift } aria-hidden="true">
						<GiftClassicIcon size={ 32 } />
					</span>
					<div className={ styles.couponText }>
						<p className={ styles.couponTitle }>{ couponsTitle }</p>
						<p className={ styles.couponLead }>
							{ __( 'Enterprise-grade VPN service' ) }
						</p>
					</div>
				</div>
				<Button
					tone="neutral"
					href={ ctaUrl }
					onClick={ handleTry }
					className={ styles.cta }
					trailingIcon={
						<ArrowRightIcon
							width={ 22 }
							height={ 22 }
							strokeWidth={ 2.18 }
							aria-hidden="true"
						/>
					}
				>
					{ __( 'Try ApexGuard free' ) }
				</Button>
			</div>
		</aside>
	);
};
