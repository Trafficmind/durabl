import { __, sprintf } from 'lib/i18n';
import { parseOwaspGroups } from 'components/OwaspMatches';
import { actionKeyOf } from 'lib/securityEventAction';
import { loginLockoutReasonLabel } from 'lib/loginLockoutReasons';
import { crawlerName } from '../../../lib/crawlerCatalogue';
import { humanizeKey } from '../../../lib/humanizeKey';
import {
	SERVICE_LABELS_BY_SYSTEM_TYPE,
	systemTypeLabel,
} from '../../../lib/securityEventLabels';

const PROXY = 'proxy';
const OWASP_SYSTEM_TYPE = 'coraza_waf';

const ACCESS_RULE_TYPES = [
	'block_by_ip',
	'block_by_country',
	'challenge_by_ip',
	'challenge_by_country',
];

const NAMED_RULE_TYPES = [
	'block_by_custom_rule',
	'challenge_by_custom_rule',
	'block_by_rate_limit',
	'challenge_by_rate_limit',
];

const objectOf = ( value ) =>
	value && 'object' === typeof value && ! Array.isArray( value ) ? value : {};

const textOf = ( value ) =>
	null === value || undefined === value ? '' : String( value );

/**
 * "IP 203.0.113.10" / "Country DE" for an access rule's stored fields.
 *
 * @param {Object} rule `{ config_type, value }`.
 * @return {string} The label.
 */
const accessRuleTarget = ( rule ) => {
	const value = textOf( rule.value );
	const labels = {
		/* translators: %s: an IP address or range. */
		ips: sprintf( __( 'IP %s' ), value ),
		/* translators: %s: a two-letter country code. */
		countries: sprintf( __( 'Country %s' ), value ),
	};

	return labels[ rule.config_type ] ?? value;
};

/**
 * The AI crawler an AI-crawler verdict blocked: its catalogue name
 * (`crawler_name`, resolved on the server from
 * `UserAgentParser::known_crawlers()`; the reserved Unknown Bots row
 * translated), or the code in its readable form when the catalogue does not
 * list it. A grouped crawler is named itself, not by the group Crawl Control
 * lists it under (`UserAgentParser::listed_crawlers()`).
 *
 * @param {Object} details The row's `details`.
 * @param {Object} row     The decorated row (`crawler_name`).
 * @return {string} The crawler's name.
 */
const blockedCrawler = ( details, row ) => {
	const code = textOf( details.crawler_code );
	return (
		crawlerName( { code, name: textOf( row.crawler_name ) } ) ||
		humanizeKey( code )
	);
};

/**
 * The matched-rule label of a verdict row, by the layer that decided it.
 *
 * @param {string} type    The row's system type.
 * @param {Object} details The row's `details`.
 * @param {Object} row     The decorated row (`rule_name`).
 * @return {string} The label, `''` for an OWASP verdict (its rules are listed).
 */
const verdictRule = ( type, details, row ) => {
	if ( NAMED_RULE_TYPES.includes( type ) ) {
		return textOf( row.rule_name ) || textOf( details.rule_id );
	}
	if ( ACCESS_RULE_TYPES.includes( type ) ) {
		const labels = {
			blacklist: __( 'IP reputation list' ),
			rule: accessRuleTarget( details ),
		};
		return labels[
			'ip_blacklist' === details.source ? 'blacklist' : 'rule'
		];
	}

	const loginLimit = objectOf( details.login_limit );
	const recaptcha = objectOf( details.recaptcha );
	const labels = {
		challenge: __( 'Under Attack Mode' ),
		block_by_missing_headers: __( 'Missing request headers' ),
		block_by_ai_crawler: sprintf(
			/* translators: %s: the AI crawler's name, e.g. GPTBot. */
			__( 'AI crawler %s' ),
			blockedCrawler( details, row )
		),
		block_by_login_limit: sprintf(
			/* translators: 1: the sign-in form, 2: why it was refused. */
			__( 'Form %1$s, reason %2$s' ),
			textOf( loginLimit.form ),
			loginLockoutReasonLabel( loginLimit.reason ) ?? ''
		),
		block_by_recaptcha: sprintf(
			/* translators: 1: the reCAPTCHA outcome, 2: its score. */
			__( 'reCAPTCHA %1$s, score %2$s' ),
			textOf( recaptcha.outcome ),
			textOf( recaptcha.score )
		),
	};

	return labels[ type ] ?? '';
};

/**
 * What an allow rule names: the custom rule's name, or the access rule's type
 * and value.
 *
 * @param {Object} allow `details.allow`.
 * @param {Object} row   The decorated row (`allow_rule_name`).
 * @return {string} The label.
 */
const allowRule = ( allow, row ) => {
	const labels = {
		custom_rule: textOf( row.allow_rule_name ) || textOf( allow.rule_id ),
		access_rule: sprintf(
			/* translators: %s: what the access rule matches, e.g. "IP 203.0.113.10". */
			__( 'Access rule %s' ),
			accessRuleTarget( allow )
		),
	};

	return labels[ allow.layer ] ?? '';
};

/**
 * The firewall's decision about one Live Traffic row, or `null` when no layer
 * decided anything (ordinary traffic with no score and no allow rule).
 *
 * An allow is not a verdict: the row keeps the ordinary type, so a `proxy` row
 * with `details.allow` reads as Allow; one an OWASP log match scored reads as
 * Log. A later layer can still block a request a custom rule allowed — that
 * row shows the block, and the allow as an extra line.
 *
 * @param {Object} row A decorated `GET /request-logs` row.
 * @return {?{service: string, action: string, rule: string, allowedBy: string, score: ?number, groups: Array}} The decision.
 */
export const firewallDecision = ( row ) => {
	const type = textOf( row?.system_type ) || PROXY;
	const details = objectOf( row?.details );
	const allow = objectOf( details.allow );
	const hasAllow = '' !== textOf( allow.layer );
	const score = Number( row?.anomaly_score ) || 0;

	if ( PROXY === type && ! hasAllow && score <= 0 ) {
		return null;
	}

	const owasp = Object.keys( objectOf( details.owasp ) ).length > 0;
	const decision = {
		score: owasp ? score : null,
		groups: owasp ? parseOwaspGroups( row.coraza_details ) : [],
		allowedBy: '',
	};

	if ( PROXY === type ) {
		// The feature that decided, named as the verdict rows of the same layer
		// name it (`Access Rules: Block by IP`), in Title Case.
		const services = {
			access_rule: __( 'Access Rules' ),
			custom_rule: __( 'Custom Rules' ),
			owasp: SERVICE_LABELS_BY_SYSTEM_TYPE[ OWASP_SYSTEM_TYPE ],
		};

		return {
			...decision,
			service: services[ hasAllow ? allow.layer : 'owasp' ] ?? '',
			action: hasAllow ? 'allow' : 'log',
			rule: hasAllow ? allowRule( allow, row ) : '',
		};
	}

	return {
		...decision,
		service: systemTypeLabel( type ),
		// The verdict alone decides: an OWASP log match before a later block is
		// shown beside it, so the row's Coraza ids must not turn it into a Log.
		action: actionKeyOf( { system_type: type } ),
		rule: verdictRule( type, details, row ),
		allowedBy:
			'custom_rule' === allow.layer
				? sprintf(
						/* translators: %s: a custom rule's name. */
						__( 'Allowed by custom rule %s' ),
						allowRule( allow, row )
				  )
				: '',
	};
};
