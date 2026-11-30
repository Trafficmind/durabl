import { __ } from 'lib/i18n';
import { ArrowRightIcon, GiftIcon } from 'assets/icons';

import { Button } from 'components/Button';

import { COUPONS_ID } from '../../content';
import { useClaimBanner } from './hooks/useClaimBanner';

import styles from './styles.module.css';

/**
 * The closing call to action: what the plan includes, and where to claim it.
 */
export const ClaimBanner = () => {
	const { summary, handleClaim } = useClaimBanner();

	return (
		<section
			className={ styles.banner }
			aria-label={ __( 'Claim your free month' ) }
		>
			<span className={ styles.disc } aria-hidden="true">
				<GiftIcon size={ 44 } strokeWidth={ 1.3 } />
			</span>
			<div className={ styles.copy }>
				<span className={ styles.eyebrow }>
					{ __( 'Included with your Durabl plan' ) }
				</span>
				<span className={ styles.offer }>
					<span className={ styles.summary }>{ summary }</span>
					<span className={ styles.lead }>
						{ __(
							'Add an encrypted connection for your team with ApexGuard VPN'
						) }
					</span>
				</span>
			</div>
			{ /* Figma 10595:70157: the button set's m in accent with a trailing
			     arrow, 231px wide, lifted by a soft accent shadow. */ }
			<Button
				size="lg"
				className={ styles.cta }
				href={ `#${ COUPONS_ID }` }
				onClick={ handleClaim }
				trailingIcon={
					<ArrowRightIcon
						width={ 20 }
						height={ 20 }
						strokeWidth="1.56"
					/>
				}
			>
				{ __( 'Claim your free month' ) }
			</Button>
		</section>
	);
};
