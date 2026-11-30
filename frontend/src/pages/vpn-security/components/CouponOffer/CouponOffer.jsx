import { __ } from 'lib/i18n';
import { XIcon } from 'assets/icons';
import durablLogo from 'assets/brand/Durabl.svg';
import apexGuardLogo from 'assets/brand/ApexGuard.svg';

import { Button } from 'components/Button';
import { NoData } from 'components/NoData';
import { Note } from 'components/Note';

import { COUPONS_ID, offerTitle } from '../../content';
import { CodeField } from '../CodeField';
import { OfferArt } from './OfferArt';
import { useCouponOffer } from './hooks/useCouponOffer';

import styles from './styles.module.css';

// The coupon's button (Figma 10595:69706 and its row): the button set's m
// across the card — accent for Redeem, success for Get VPN, the set's disabled
// state for a redeemed coupon.
const CouponAction = ( { card, revealing, busy, onReveal } ) => {
	const label = {
		getVpn: __( 'Get VPN' ),
		redeemed: __( 'Redeemed' ),
		redeem: __( 'Redeem' ),
		revealing: __( 'Getting code…' ),
	};

	if ( 'getVpn' === card.action ) {
		return (
			<Button
				tone="success"
				size="lg"
				className={ styles.action }
				href={ card.redeemUrl }
				target="_blank"
				disabled={ ! card.redeemUrl }
			>
				{ label.getVpn }
			</Button>
		);
	}
	if ( 'redeemed' === card.action ) {
		return (
			<Button size="lg" className={ styles.action } disabled>
				{ label.redeemed }
			</Button>
		);
	}
	return (
		<Button
			size="lg"
			className={ styles.action }
			disabled={ busy }
			onClick={ () => onReveal( card.id ) }
		>
			{ label[ revealing ? 'revealing' : 'redeem' ] }
		</Button>
	);
};

/**
 * What the offer says until the site's key can read the codes: one line naming
 * the state, under the offer's lead while pending and alone once refused.
 *
 * @param {Object} props
 * @param {string} props.view `pending` or `rejected`
 */
const AccessNotice = ( { view } ) => {
	const text = {
		pending: __(
			'Your promo codes are being prepared. They will appear here automatically.'
		),
		rejected: __(
			"Trafficmind refused this site's key, so the promo codes cannot be shown"
		),
	};

	// Pending is a note as wide as its text under the lead, so the
	// illustration still sits on the placeholder cards; a refused key has no
	// coupons to show and keeps the block.
	if ( 'pending' === view ) {
		return (
			<div aria-live="polite">
				<Note>{ text.pending }</Note>
			</div>
		);
	}

	return (
		<div className={ styles.connect } aria-live="polite">
			<p className={ styles.connectText }>{ text[ view ] }</p>
		</div>
	);
};

/**
 * The offer: Durabl × ApexGuard, the free months the plan includes and one
 * card per coupon of the installation.
 */
export const CouponOffer = () => {
	const {
		view,
		total,
		leftLabel,
		termsLabel,
		showCards,
		cards,
		isLoading,
		unavailable,
		revealingId,
		revealBusy,
		handleReveal,
	} = useCouponOffer();

	return (
		<section
			id={ COUPONS_ID }
			className={ styles.offer }
			aria-label={ __( 'Free ApexGuard coupons' ) }
		>
			<header className={ styles.head }>
				<div className={ styles.copy }>
					<div className={ styles.brands }>
						<img
							src={ durablLogo }
							alt="Durabl"
							width="86"
							height="24"
						/>
						<XIcon
							size={ 16 }
							strokeWidth={ 1.8 }
							className={ styles.times }
							aria-hidden="true"
						/>
						<img
							src={ apexGuardLogo }
							alt="ApexGuard"
							width="104"
							height="38"
						/>
					</div>
					<div className={ styles.titles }>
						<h2 className={ styles.title }>
							{ offerTitle( total ) }
						</h2>
						<p className={ styles.lead }>
							{ __(
								'Each coupon provides one month of ApexGuard VPN access for one account. Use it to encrypt connections and protect traffic on public Wi-Fi.'
							) }
						</p>
						{ 'pending' === view && (
							<AccessNotice view="pending" />
						) }
					</div>
				</div>
				<OfferArt left={ leftLabel } terms={ termsLabel } />
			</header>
			{ 'rejected' === view && <AccessNotice view="rejected" /> }
			{ showCards && (
				<div className={ styles.grid }>
					{ cards.map( ( card ) => (
						<article key={ card.key } className={ styles.coupon }>
							<h3 className={ styles.label }>{ card.label }</h3>
							<div className={ styles.controls }>
								<CodeField
									variant={ card.field }
									text={ card.text }
								/>
								<CouponAction
									card={ card }
									revealing={ revealingId === card.id }
									busy={ revealBusy }
									onReveal={ handleReveal }
								/>
							</div>
						</article>
					) ) }
				</div>
			) }
			{ ( 'empty' === view || 'unavailable' === view ) && (
				<NoData
					height={ 154 }
					isLoading={ isLoading }
					unavailable={ unavailable }
				/>
			) }
		</section>
	);
};
