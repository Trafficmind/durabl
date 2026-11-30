import { __ } from 'lib/i18n';
import { SetupBanner } from 'components/SetupBanner';
import { CONNECTION_SECTION_ID } from '../../../sections';
import { StepStates } from '../../activationSteps';
import { ActivationDialogs } from './ActivationDialogs';
import { useActivationBanner } from './hooks/useActivationBanner';
import styles from './styles.module.css';

/**
 * General's activation banner (Settings design): connect the account, activate
 * protection, add the domain, finish its setup — the current step's action on
 * its own step — and nothing once all four are done.
 *
 * @param {Object}   props
 * @param {Function} props.onActivate     brings the Subscription card into view
 * @param {Function} props.onConnect      opens the Connect account dialog
 * @param {Function} props.onDisconnect   opens the Disconnect confirmation, the
 *                                        connect step's action in a domain
 *                                        conflict
 * @param {Function} props.onFinishDomain brings the Domain card into view
 */
export const ActivationBanner = ( {
	onActivate,
	onConnect,
	onDisconnect,
	onFinishDomain,
} ) => {
	const banner = useActivationBanner( {
		onActivate,
		onConnect,
		onDisconnect,
		onFinishDomain,
	} );

	if ( banner.isLoading || banner.complete ) {
		return null;
	}

	// The steps stack by the card's width, so the section is a size container:
	// the dialogs are rendered beside it, never inside.
	return (
		<>
			<SetupBanner
				id={ CONNECTION_SECTION_ID }
				ref={ banner.landingRef }
				className={ styles.banner }
				accentDoneRules
				stackBy="wideCard"
				title={ __( 'Activate Trafficmind edge protection' ) }
				description={ __(
					'Configure DDoS mitigation, edge WAF, bot protection, CDN delivery and eligible SSL certificates'
				) }
				details={
					<>
						{ banner.attention && (
							<span className={ styles.attention }>
								{ banner.attention }
							</span>
						) }
						{ banner.recoveryUrl && (
							<a
								href={ banner.recoveryUrl }
								className={ styles.attention }
							>
								{ __( 'Review connection address' ) }
							</a>
						) }
					</>
				}
				steps={ banner.steps.map( ( step ) => ( {
					key: step.key,
					label: step.label,
					done: StepStates.DONE === step.state,
					current: StepStates.CURRENT === step.state,
					onClick:
						StepStates.CURRENT === step.state
							? () => banner.openStep( step.key )
							: undefined,
				} ) ) }
			/>
			<ActivationDialogs banner={ banner } />
		</>
	);
};
