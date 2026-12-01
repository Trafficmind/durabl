import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { Button } from 'components/Button';
import { ArrowRightIcon } from 'assets/icons';
import { MethodOptions } from '../MethodOptions';
import head from '../../cardHead.module.css';
import styles from './styles.module.css';
import { TWO_FACTOR_SETUP_ANCHOR } from './anchor';

/**
 * What the tab shows while 2FA is off (Figma 8750:79980): the method choice, its
 * Continue at the header's right starting the chosen method's setup.
 *
 * @param {Object}   props
 * @param {string}   props.method     the selected method
 * @param {Function} props.onSelect
 * @param {boolean}  props.busy       the setup request is in flight
 * @param {boolean}  [props.disabled] the installation offers no 2FA, so a setup
 *                                    would only be refused
 * @param {Function} props.onContinue
 * @param {Object}   [props.landing]  `useScrollToHash`'s answer for the card
 */
export const MethodCard = ( {
	method,
	onSelect,
	busy,
	disabled = false,
	onContinue,
	landing,
} ) => (
	<PageCard
		id={ TWO_FACTOR_SETUP_ANCHOR }
		ref={ landing?.ref }
		className={ classNames(
			styles.landingTarget,
			landing?.landed && styles.landed
		) }
		basis="100%"
		rounded
		title={ __( 'Set up two-factor authentication' ) }
		titleClassName={ head.title }
		subtitle={ __( 'Choose how you want to receive your sign-in code' ) }
		subtitleClassName={ head.subtitle }
		actions={
			<Button
				size="lg"
				loading={ busy }
				disabled={ disabled }
				trailingIcon={ <ArrowRightIcon /> }
				onClick={ onContinue }
			>
				{ __( 'Continue' ) }
			</Button>
		}
	>
		<MethodOptions
			setup
			value={ method }
			onChange={ onSelect }
			disabled={ busy || disabled }
		/>
	</PageCard>
);
