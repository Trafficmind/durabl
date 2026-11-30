import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { Toggle } from 'components/Toggle';
import {
	CodeXmlIcon,
	PanelLeftIcon,
	PuzzleIcon,
	Rows2Icon,
} from 'assets/icons';

import { SettingRows } from 'components/SettingRows';
import { useWooCommerceSettingsCard } from './hooks/useWooCommerceSettingsCard';

const icon = ( Icon ) => <Icon size={ 24 } strokeWidth={ 1.3 } />;

/**
 * WooCommerce & custom pages: where Login Security reaches beyond wp-login.php —
 * WooCommerce's forms and My Account, and pages of the site's own. Every switch
 * edits the tab's draft; Save changes stores it.
 */
export const WooCommerceSettingsCard = () => {
	const card = useWooCommerceSettingsCard();

	// `waiting`: the setting waits on another one, so the row is greyed out.
	const toggleRow = ( key, Icon, title, description, field, waiting ) => ( {
		key,
		icon: icon( Icon ),
		title,
		description,
		align: 'end',
		disabled: waiting,
		onClick: card.disabled || waiting ? undefined : card.toggle( field ),
		control: (
			<Toggle
				active={ card.value( field ) }
				unknown={ card.unknown }
				disabled={ card.disabled || waiting }
				onClick={ card.toggle( field ) }
				label={ title }
			/>
		),
	} );

	return (
		<PageCard
			basis="100%"
			flush
			title={ __( 'WooCommerce & custom pages' ) }
			subtitle={ __(
				'Add login security controls to customer account pages'
			) }
		>
			<SettingRows
				variant="boxed"
				rows={ [
					toggleRow(
						'integration',
						PuzzleIcon,
						__( 'WooCommerce integration' ),
						__(
							'Enable 2FA prompts and reCAPTCHA on WooCommerce forms'
						),
						'integration'
					),
					toggleRow(
						'security-menus',
						PanelLeftIcon,
						__( 'Show security menus' ),
						__(
							'Allow customers to manage passkeys and 2FA from My Account'
						),
						'securityMenus',
						card.menusWaiting
					),
					toggleRow(
						'single-column',
						Rows2Icon,
						__( 'Single-column layout' ),
						__(
							'Display security settings vertically on account and custom pages'
						),
						'singleColumn'
					),
					toggleRow(
						'shortcodes',
						CodeXmlIcon,
						__( 'Enable shortcodes' ),
						__( 'Add passkey and 2FA settings to custom pages' ),
						'shortcodes'
					),
				] }
			/>
		</PageCard>
	);
};
