import { useSettingsDraft } from '../../../SettingsDraft';

export const useWooCommerceSettingsCard = () => {
	const { ready, draft, isSaving, updateMethod } = useSettingsDraft();

	const settings = draft?.woocommerce;
	const disabled = ! ready || isSaving;
	const toggle = ( field ) => () =>
		ready &&
		updateMethod( 'woocommerce', { [ field ]: ! settings[ field ] } );

	return {
		unknown: ! ready,
		disabled,
		value: ( field ) => Boolean( settings?.[ field ] ),
		toggle,
		// The menus live on WooCommerce's My Account, so they wait for the integration.
		menusWaiting: ready && ! settings.integration,
	};
};
