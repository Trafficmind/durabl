import { __ } from 'lib/i18n';
import { isMultisite } from 'lib/networkScope';
import { joinSentences } from 'lib/sentences';
import { HeaderPolicyCard } from '../components/HeaderPolicyCard';
import { LearningModeRow } from '../components/LearningModeRow';
import { HeaderPolicies } from '../headerKinds';
import { CORS_FIELDS } from '../policies/cors';
import { CROSS_ORIGIN_FIELDS } from '../policies/crossOrigin';
import { CSP_GROUPS } from '../policies/csp';
import { ESSENTIAL_FIELDS } from '../policies/essential';
import { hstsFields } from '../policies/hsts';
import { PERMISSIONS_FIELDS } from '../policies/permissions';
import { useSettingsHeaders } from './hooks/useSettingsHeaders';

const ESSENTIAL_GROUPS = [ { key: 'essential', fields: ESSENTIAL_FIELDS } ];
const PERMISSIONS_GROUPS = [
	{ key: 'permissions', fields: PERMISSIONS_FIELDS },
];
const CROSS_ORIGIN_GROUPS = [
	{ key: 'cross_origin', fields: CROSS_ORIGIN_FIELDS },
];
const CORS_GROUPS = [ { key: 'cors', fields: CORS_FIELDS } ];

/**
 * Settings → Security headers (Settings design, Security headers board): the
 * essential headers, HSTS, Permissions Policy, Content Security Policy,
 * cross-origin policy and CORS, a card each, each holding its own form; an
 * edit is saved from the page's "Unsaved changes" bar.
 *
 * @param {Object}  props
 * @param {boolean} [props.active]  whether this tab is the open one (a visited
 *                                  tab stays mounted, hidden)
 * @param {?Object} [props.landing] a request to land on a section (`useSettingsTabs`)
 */
export const SettingsHeaders = ( { active = false, landing: request } ) => {
	const { essentialLanding } = useSettingsHeaders( { landing: request } );
	// What a card says it covers: public pages, never the admin or sign-in
	// pages.
	const excluded = __( 'WordPress admin and sign-in pages are excluded' );

	return (
		<>
			<HeaderPolicyCard
				policy={ HeaderPolicies.ESSENTIAL }
				title={ __( 'Essential security headers' ) }
				description={ joinSentences(
					__(
						'Configure essential security headers for public pages'
					),
					excluded
				) }
				groups={ ESSENTIAL_GROUPS }
				landing={ essentialLanding }
			/>
			<HeaderPolicyCard
				policy={ HeaderPolicies.HSTS }
				title={ __( 'HTTP Strict Transport Security (HSTS)' ) }
				description={ joinSentences(
					__( 'Enforce HTTPS for the configured duration' ),
					__( 'Sent only over HTTPS' )
				) }
				groups={ [
					{ key: 'hsts', fields: hstsFields( isMultisite() ) },
				] }
				footerNote={ __(
					'Disabling this setting does not immediately remove previously stored HSTS policies'
				) }
			/>
			<HeaderPolicyCard
				policy={ HeaderPolicies.PERMISSIONS }
				title={ __( 'Permissions Policy' ) }
				description={ joinSentences(
					__(
						'Control which origins may use browser features on public pages'
					),
					excluded
				) }
				groups={ PERMISSIONS_GROUPS }
			/>
			<HeaderPolicyCard
				policy={ HeaderPolicies.CSP }
				title={ __( 'Content Security Policy (CSP)' ) }
				description={ joinSentences(
					__( 'Configure CSP directives for public pages' ),
					excluded
				) }
				groups={ CSP_GROUPS }
				lead={ <LearningModeRow active={ active } /> }
			/>
			<HeaderPolicyCard
				policy={ HeaderPolicies.CROSS_ORIGIN }
				title={ __( 'Cross-origin policy' ) }
				description={ joinSentences(
					__(
						'Configure cross-origin isolation headers for public pages'
					),
					excluded
				) }
				groups={ CROSS_ORIGIN_GROUPS }
			/>
			<HeaderPolicyCard
				policy={ HeaderPolicies.CORS }
				title={ __( 'Cross-origin resource sharing (CORS)' ) }
				description={ joinSentences(
					__(
						'Set CORS headers for public pages and REST API responses'
					),
					__( 'Static assets require server or edge configuration' )
				) }
				groups={ CORS_GROUPS }
			/>
		</>
	);
};
