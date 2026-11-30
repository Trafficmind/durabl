import { __ } from 'lib/i18n';

// The sections of an exported settings file (SettingsTransfer::GROUPS), as the screens name them.
const GROUP_LABEL = {
	login_limit: __( 'Brute force protection' ),
	login_methods: __( 'Sign-in methods' ),
	passkeys: __( 'Passkeys' ),
	two_factor: __( 'Two-factor authentication' ),
	login_general: __( 'Login security' ),
	login_integrations: __( 'WooCommerce & custom pages' ),
	recaptcha: __( 'reCAPTCHA' ),
	live_traffic: __( 'Live Traffic' ),
	scan_settings: __( 'Scan settings' ),
	upload_validation: __( 'Upload check' ),
	notifications: __( 'Email delivery' ),
	subsite_access: __( 'Subsite access' ),
	owasp: __( 'OWASP rules' ),
	challenge: __( 'Under Attack Mode' ),
	custom_rules: __( 'Custom rules' ),
	rate_limits: __( 'Rate limits' ),
	access_rules: __( 'Access rules' ),
	blocked_crawlers: __( 'Blocked AI crawlers' ),
};

export const groupLabel = ( group ) => GROUP_LABEL[ group ] ?? group;
