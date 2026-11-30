import { __ } from 'lib/i18n';

import { redeemSteps } from '../../content';
import { SectionCard } from '../SectionCard';
import { ChooseScreen, ConnectScreen, RedeemScreen } from './AppScreens';

import styles from './styles.module.css';

const SCREENS = {
	choose: ChooseScreen,
	redeem: RedeemScreen,
	connect: ConnectScreen,
};

/**
 * "How to redeem your free month" — three steps, each over the ApexGuard screen
 * it happens on.
 */
export const RedeemGuide = () => (
	<SectionCard
		title={ __( 'How to redeem your free month' ) }
		divided
		subtitle={ __(
			'Redeem a coupon and connect using a supported device'
		) }
		bodyClassName={ styles.grid }
	>
		{ redeemSteps().map( ( step, index ) => {
			const Screen = SCREENS[ step.key ];
			return (
				<div key={ step.key } className={ styles.step }>
					<div className={ styles.caption }>
						<span className={ styles.heading }>
							<span
								className={ styles.number }
								aria-hidden="true"
							>
								{ index + 1 }
							</span>
							<h3 className={ styles.title }>{ step.title }</h3>
						</span>
						<p className={ styles.text }>{ step.text }</p>
					</div>
					<div className={ styles.window } aria-hidden="true">
						<Screen />
					</div>
				</div>
			);
		} ) }
	</SectionCard>
);
