import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { MailIcon, SmartphoneIcon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { RadioCard } from 'components/RadioCard';
import { METHOD } from '../../../twoFactorMethods';
import styles from './styles.module.css';

const EMAIL = {
	value: METHOD.EMAIL,
	icon: <MailIcon size={ 24 } strokeWidth={ 1.3 } />,
	title: __( 'Email' ),
	description: __( 'Receive verification codes by email' ),
};

const TOTP = {
	value: METHOD.TOTP,
	icon: <SmartphoneIcon size={ 24 } strokeWidth={ 1.3 } />,
	title: __( 'Authenticator app' ),
	description: __( 'Generate codes with an authenticator app' ),
};

// The change-method dialog: Email, then the authenticator app.
const OPTIONS = [ EMAIL, TOTP ];

// The setup card (Figma 8750:79980): the authenticator app first, flagged as the
// recommended one. The name keeps an element of its own beside the flag.
const SETUP_OPTIONS = [
	{
		...TOTP,
		title: (
			<span className={ styles.titleRow }>
				<span>{ TOTP.title }</span>
				<Badge size="sm" tone={ BadgeTones.SUCCESS_SURFACE }>
					{ __( 'Recommended' ) }
				</Badge>
			</span>
		),
	},
	EMAIL,
];

/**
 * The two methods as radio cards: side by side on the page, stacked in a dialog.
 *
 * @param {Object}   props
 * @param {?string}  props.value
 * @param {Function} props.onChange      receives the method
 * @param {boolean}  [props.stacked]
 * @param {boolean}  [props.setup]       the setup card's order and flag
 * @param {boolean}  [props.disabled]
 * @param {string}   [props.unavailable] a method that cannot be picked — the one already active
 */
export const MethodOptions = ( {
	value,
	onChange,
	stacked = false,
	setup = false,
	disabled = false,
	unavailable = null,
} ) => (
	<div
		className={ classNames( styles.options, {
			[ styles.stacked ]: stacked,
		} ) }
		role="radiogroup"
		aria-label={ __( 'Verification method' ) }
	>
		{ ( setup ? SETUP_OPTIONS : OPTIONS ).map( ( option ) => (
			<RadioCard
				key={ option.value }
				name="durabl-2fa-method"
				value={ option.value }
				checked={ value === option.value }
				onChange={ onChange }
				disabled={ disabled || unavailable === option.value }
				icon={ option.icon }
				descriptionTone="primary"
				// Figma 8750:79980 and 11639:104469: 40px tiles, 20px icons.
				size="lg"
				iconSize="sm"
				title={ option.title }
				description={ option.description }
			/>
		) ) }
	</div>
);
