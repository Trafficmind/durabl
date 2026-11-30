import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { Toggle } from 'components/Toggle';
import {
	LockLucideIcon,
	MonitorCheckIcon,
	ShieldCheckIcon,
} from 'assets/icons';

import { MethodSettingsCard } from '../MethodSettingsCard';
import { XmlrpcOverrideNote } from '../XmlrpcOverrideNote';
import { useTwoFactorSettingsCard } from './hooks/useTwoFactorSettingsCard';
import { TWO_FACTOR_SETTINGS_ANCHOR } from './anchor';
import styles from './styles.module.css';

// Names the XML-RPC select by its row's title.
const XMLRPC_TITLE_ID = 'tm-ls-two-factor-xmlrpc';

/**
 * Two-factor authentication: whether users may add a second step at sign-in and
 * how the second step behaves. The policy per role is in the Sign-in overview.
 * A link to `#two-factor` lands on it.
 */
export const TwoFactorSettingsCard = () => {
	const card = useTwoFactorSettingsCard();

	const settingsRows = [
		{
			key: 'remember-device',
			icon: <MonitorCheckIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Remember devices' ),
			description: __(
				'Remember trusted devices for 30 days without repeated 2FA prompts'
			),
			align: 'end',
			onClick: card.disabled ? undefined : card.toggleRememberDevice,
			control: (
				<Toggle
					active={ card.rememberDevice }
					disabled={ card.disabled }
					onClick={ card.toggleRememberDevice }
					label={ __( 'Remember devices' ) }
				/>
			),
		},
		{
			key: 'xmlrpc',
			// Figma's plain `lock`, not the keyhole one.
			icon: <LockLucideIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( '2FA for XML-RPC' ),
			description: __( 'Require a code for XML-RPC sign-in requests' ),
			note: card.xmlrpcOverride.superseded && (
				<XmlrpcOverrideNote href={ card.xmlrpcOverride.href } />
			),
			titleId: XMLRPC_TITLE_ID,
			control: (
				<Select
					options={ card.xmlrpcOptions }
					value={ card.xmlrpc }
					disabled={ card.disabled }
					ariaLabelledBy={ XMLRPC_TITLE_ID }
					onChange={ card.setXmlrpc }
				/>
			),
		},
	];

	return (
		<MethodSettingsCard
			ref={ card.landingRef }
			id={ TWO_FACTOR_SETTINGS_ANCHOR }
			className={ classNames(
				styles.target,
				card.landed && styles.landed
			) }
			title={ __( 'Two-factor authentication settings' ) }
			subtitle={ __(
				'Require a one-time verification code after password sign-in'
			) }
			enable={ {
				icon: <ShieldCheckIcon size={ 24 } strokeWidth={ 1.3 } />,
				title: __( 'Enable two-factor authentication' ),
				description: __(
					'Allow users to add a verification step when signing in'
				),
			} }
			enabled={ card.enabled }
			switchUnknown={ card.switchUnknown }
			switchDisabled={ card.switchDisabled }
			onToggle={ card.toggleEnabled }
			offConfirm={ {
				...card.offConfirm,
				title: __( 'Disable 2FA for all users?' ),
				body: __(
					'Users won’t be asked for a verification code at sign-in. Existing 2FA setups and role policies will be saved'
				),
				confirmLabel: __( 'Disable 2FA' ),
			} }
			showPolicies={ card.showPolicies }
			offNote={ __(
				'Enable two-factor authentication to change its settings'
			) }
			settingsRows={ settingsRows }
		/>
	);
};
